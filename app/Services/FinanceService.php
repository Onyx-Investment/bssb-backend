<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Payment;
use App\Models\PaymentRound;
use App\Models\PaymentSchedule;
use App\Models\Student;
use App\Models\StudentBankAccount;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Payment rounds for awarded students. Money moves only through a bank schedule that one officer prepares
 * and a different officer approves; the schedule file is uploaded to the bank or Remita outside this system.
 */
class FinanceService
{
    /** Adds every awarded student not yet in the round, priced by the round's amount mode. */
    public function addAwardedStudents(PaymentRound $round): int
    {
        $existing = $round->payments()->pluck('student_id')->all();
        $apps = Application::where('scholarship_programme_id', $round->scholarship_programme_id)->where('status', 'awarded')
            ->whereNotIn('student_id', $existing)
            ->with('student.scholarshipAdmission.institution:id,category')->get();
        DB::transaction(function () use ($apps, $round) {
            foreach ($apps as $a) {
                Payment::create([
                    'payment_round_id' => $round->id,
                    'student_id' => $a->student_id,
                    'application_id' => $a->id,
                    'amount' => $round->amountFor($a->student->scholarshipAdmission?->institution?->category),
                ]);
            }
        });
        Audit::log('finance.students_added', $round, ['count' => $apps->count()]);

        return $apps->count();
    }

    /** Applies a changed flat or per-type amount to payments not yet scheduled. */
    public function reprice(PaymentRound $round): void
    {
        if ($round->amount_mode === 'per_student') {
            return;
        }
        $round->payments()->whereIn('status', ['pending', 'verified', 'held'])->with('student.scholarshipAdmission.institution:id,category')->get()
            ->each(fn (Payment $p) => $p->update(['amount' => $round->amountFor($p->student->scholarshipAdmission?->institution?->category)]));
    }

    public function saveBankAccount(Student $student, array $data, User $by): StudentBankAccount
    {
        $number = preg_replace('/\D/', '', $data['account_number']);
        if (strlen($number) !== 10) {
            throw ValidationException::withMessages(['account_number' => 'A NUBAN account number has 10 digits.']);
        }
        $hash = StudentBankAccount::hashNumber($number);
        $other = StudentBankAccount::where('account_number_hash', $hash)->where('student_id', '!=', $student->id)->first();
        if ($other) {
            throw ValidationException::withMessages(['account_number' => "This account is already used by another student (#{$other->student_id}). One account per student."]);
        }
        $banks = config('banks');
        $acc = StudentBankAccount::updateOrCreate(['student_id' => $student->id], [
            'bank_code' => $data['bank_code'],
            'bank_name' => $banks[$data['bank_code']] ?? $data['bank_code'],
            'account_number' => $number,
            'account_last4' => substr($number, -4),
            'account_number_hash' => $hash,
            'account_name' => mb_strtoupper(trim($data['account_name'])),
            'captured_by' => $by->id,
        ]);
        Audit::log('finance.bank_account_saved', $student, ['bank' => $acc->bank_name, 'last4' => $acc->account_last4]);

        return $acc;
    }

    /**
     * Confirms at the desk that the student collecting is the awarded student.
     * method = fingerprint (a 1:1 match was made) or manual (no fingerprints on file, or a supervisor's decision; note required).
     */
    public function verify(Payment $payment, string $method, ?string $note, User $by): Payment
    {
        if (! in_array($payment->status, ['pending', 'failed'], true)) {
            throw ValidationException::withMessages(['payment' => 'This payment is already '.$payment->status.'.']);
        }
        if (! $payment->student->bankAccount) {
            throw ValidationException::withMessages(['bank' => 'Capture the student\'s bank account first.']);
        }
        if ($payment->amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Set the amount for this student before verifying.']);
        }
        $payment->update(['status' => 'verified', 'verification_method' => $method, 'verification_note' => $note, 'verified_by' => $by->id, 'verified_at' => now()]);
        Audit::log('finance.payment_verified', $payment, ['method' => $method]);

        return $payment;
    }

    /** Collects every verified payment in the round into one schedule for approval. */
    public function prepareSchedule(PaymentRound $round, User $by): PaymentSchedule
    {
        $payments = $round->payments()->where('status', 'verified')->get();
        if ($payments->isEmpty()) {
            throw ValidationException::withMessages(['schedule' => 'No verified payments to schedule.']);
        }

        return DB::transaction(function () use ($round, $payments, $by) {
            $s = PaymentSchedule::create([
                'payment_round_id' => $round->id,
                'reference' => 'BSGUSS-'.now()->format('Ymd').'-'.Str::upper(Str::random(5)),
                'count' => $payments->count(),
                'total' => $payments->sum('amount'),
                'prepared_by' => $by->id,
            ]);
            Payment::whereIn('id', $payments->pluck('id'))->update(['status' => 'scheduled', 'payment_schedule_id' => $s->id]);
            Audit::log('finance.schedule_prepared', $s, ['count' => $s->count, 'total' => $s->total]);

            return $s;
        });
    }

    public function approveSchedule(PaymentSchedule $s, User $by): PaymentSchedule
    {
        if ($s->status !== 'prepared') {
            throw ValidationException::withMessages(['schedule' => 'Only a prepared schedule can be approved.']);
        }
        if ($s->prepared_by === $by->id) {
            throw ValidationException::withMessages(['schedule' => 'You prepared this schedule, so another officer must approve it.']);
        }
        $s->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::log('finance.schedule_approved', $s);

        return $s;
    }

    public function cancelSchedule(PaymentSchedule $s): void
    {
        if (! in_array($s->status, ['prepared', 'approved'], true)) {
            throw ValidationException::withMessages(['schedule' => 'A paid schedule cannot be cancelled.']);
        }
        DB::transaction(function () use ($s) {
            $s->payments()->update(['status' => 'verified', 'payment_schedule_id' => null]);
            $s->update(['status' => 'cancelled']);
        });
        Audit::log('finance.schedule_cancelled', $s);
    }

    /** After the bank confirms: every payment in the schedule is paid except those listed as failed. */
    public function markPaid(PaymentSchedule $s, string $bankReference, array $failedIds, User $by): void
    {
        if ($s->status !== 'approved') {
            throw ValidationException::withMessages(['schedule' => 'Only an approved schedule can be marked paid.']);
        }
        DB::transaction(function () use ($s, $bankReference, $failedIds) {
            $s->payments()->whereIn('id', $failedIds)->update(['status' => 'failed', 'note' => 'Bank returned this payment', 'payment_schedule_id' => null]);
            $s->payments()->whereNotIn('id', $failedIds)->update(['status' => 'paid', 'paid_at' => now()]);
            $paid = $s->payments()->where('status', 'paid');
            $s->update(['status' => 'paid', 'bank_reference' => $bankReference, 'paid_at' => now(), 'count' => $paid->count(), 'total' => $paid->sum('amount')]);
        });
        Audit::log('finance.schedule_paid', $s, ['bank_reference' => $bankReference, 'failed' => count($failedIds), 'by' => $by->id]);
    }

    /** CSV rows for the bank / Remita bulk upload. */
    public function scheduleCsv(PaymentSchedule $s): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['S/N', 'Beneficiary name', 'Account number', 'Bank code', 'Bank name', 'Amount (NGN)', 'Narration', 'Reference', 'Application', 'LGA']);
        $i = 0;
        $s->payments()->with(['student.bankAccount', 'student.lga:id,name', 'application:id,reference'])->orderBy('id')->each(function (Payment $p) use ($out, &$i, $s) {
            $acc = $p->student->bankAccount;
            fputcsv($out, [++$i, $acc->account_name, $acc->account_number, $acc->bank_code, $acc->bank_name, number_format($p->amount, 2, '.', ''),
                'BSGUSS '.$s->round->name, $s->reference.'-'.$p->id, $p->application?->reference, $p->student->lga?->name]);
        });
        rewind($out);

        return stream_get_contents($out);
    }
}
