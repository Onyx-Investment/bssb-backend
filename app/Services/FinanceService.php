<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Payment;
use App\Models\PaymentRound;
use App\Models\PaymentSchedule;
use App\Models\SecondaryPupil;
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
    /** Adds every awarded student (tertiary) or approved pupil (secondary) not yet in the round. */
    /** Students left out of the last add because their final session is over. */
    public int $lastStopped = 0;

    /** Students left out of the last round because an officer stopped their payments. */
    public int $lastStoppedByOfficer = 0;

    /** Continuing scholars left out of the last "add students" because their result is missing, unchecked or below the minimum. */
    public array $lastHeldForResult = ['awaiting_result' => 0, 'below_minimum' => 0];

    /** Programmes of the same scheme up to the round's session: students awarded in earlier sessions are paid until they finish. */
    private function programmeIdsUpTo(PaymentRound $round): array
    {
        $start = GraduationService::start($round->programme->session) ?? PHP_INT_MAX;

        return \App\Models\ScholarshipProgramme::where('level', $round->programme->level)->get(['id', 'session', 'year'])
            ->filter(fn ($p) => (GraduationService::start($p->session) ?? $p->year - 1) <= $start)->pluck('id')->all();
    }

    public function addAwardedStudents(PaymentRound $round): int
    {
        $round->loadMissing('programme');
        $this->lastStopped = 0;
        $this->lastStoppedByOfficer = 0;
        if ($round->programme->level === 'secondary') {
            return $this->addApprovedPupils($round);
        }
        $existing = $round->payments()->pluck('student_id')->all();
        $apps = Application::whereIn('scholarship_programme_id', $this->programmeIdsUpTo($round))->where('status', 'awarded')
            ->whereNotIn('student_id', $existing)
            ->with(['student.scholarshipAdmission.institution:id,category', 'student.scholarshipAdmission.course:id,name,duration_years', 'programme:id,session'])
            ->orderByDesc('id')->get()
            ->unique('student_id'); // the latest award of each student
        $this->lastStoppedByOfficer = $apps->filter(fn (Application $a) => $a->student?->payment_stopped_at)->count();
        $apps = $apps->reject(fn (Application $a) => $a->student?->payment_stopped_at);
        [$apps, $stopped] = $apps->partition(fn (Application $a) => GraduationService::payableIn(GraduationService::forApplication($a)['final_start'], $round->programme->session));
        $this->lastStopped = $stopped->count();
        [$apps, $this->lastHeldForResult] = $this->withAcceptableResults($apps, $round->programme->session);
        DB::transaction(function () use ($apps, $round) {
            foreach ($apps as $a) {
                Payment::create([
                    'payment_round_id' => $round->id,
                    'payee' => 'student',
                    'student_id' => $a->student_id,
                    'application_id' => $a->id,
                    'amount' => $round->amountFor($a->student->scholarshipAdmission?->institution?->category),
                ]);
            }
        });
        Audit::log('finance.students_added', $round, ['count' => $apps->count(), 'past_final_session' => $this->lastStopped, 'stopped_by_officer' => $this->lastStoppedByOfficer] + $this->lastHeldForResult);

        return $apps->count();
    }

    /**
     * Continuing scholars (existing students, or awarded in an earlier session) are paid in a session only with a
     * checked result for it that meets the minimum CGPA, or a supervisor's decision to let them continue.
     * Students in their first session of award need no result. Switched off in Settings → CGPA to continue.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array{awaiting_result: int, below_minimum: int}}
     */
    public function withAcceptableResults(\Illuminate\Support\Collection $apps, string $session): array
    {
        $held = ['awaiting_result' => 0, 'below_minimum' => 0];
        if (! \App\Support\AcademicStanding::required() || $apps->isEmpty()) {
            return [$apps, $held];
        }
        $results = \App\Models\AcademicResult::whereIn('student_id', $apps->pluck('student_id'))->where('for_session', $session)->get()->keyBy('student_id');
        $keep = $apps->filter(function (Application $a) use ($session, $results, &$held) {
            $continuing = $a->applicant_type === 'existing' || $a->programme?->session !== $session;
            if (! $continuing) {
                return true;
            }
            $r = $results->get($a->student_id);
            if ($r?->allowsPayment()) {
                return true;
            }
            $in = $r && in_array($r->standing(), ['below_minimum', 'discontinued'], true) ? 'below_minimum' : 'awaiting_result';
            $held[$in]++;

            return false;
        });

        return [$keep->values(), $held];
    }

    /** Payment round "pay to" choices for secondary students. */
    public const ROUND_PAY_TO = [
        'school' => 'The school',
        'guardian' => 'Parent or guardian',
        'student' => "The student's own account (parent or guardian if the student has none)",
        'per_student' => "Each student's own setting (the school if none is set)",
    ];

    /**
     * Who a secondary student's payment goes to: the student's own setting, else the round's default.
     * Returns [award payee, allowance payee]: school | guardian | self (the student's own account).
     * The allowance never goes to the school: it follows the award to the guardian or the student, or goes to the guardian.
     */
    public function secondaryPayees(SecondaryPupil $pupil, PaymentRound $round): array
    {
        $rule = $pupil->pay_to ?? ($round->pay_to === 'per_student' ? 'school' : ($round->pay_to ?: 'school'));
        $award = match ($rule) {
            'guardian' => 'guardian',
            'student' => $pupil->ownAccount?->hasBankAccount() ? 'self' : 'guardian',
            default => 'school',
        };

        return [$award, $award === 'school' ? 'guardian' : $award];
    }

    /** Secondary: for each approved student, the award and, if the round has one, the allowance. */
    private function addApprovedPupils(PaymentRound $round): int
    {
        $existing = $round->payments()->whereNotNull('secondary_pupil_id')->pluck('secondary_pupil_id')->unique()->all();
        $pupils = SecondaryPupil::whereIn('scholarship_programme_id', $this->programmeIdsUpTo($round))->where('status', 'approved')
            ->whereNotIn('id', $existing)->with(['ownAccount', 'programme:id,session'])->get();
        $this->lastStoppedByOfficer = $pupils->whereNotNull('payment_stopped_at')->count();
        $pupils = $pupils->whereNull('payment_stopped_at');
        [$pupils, $stopped] = $pupils->partition(fn (SecondaryPupil $p) => GraduationService::payableIn(GraduationService::forPupil($p)['final_start'], $round->programme->session));
        $this->lastStopped = $stopped->count();
        DB::transaction(function () use ($pupils, $round) {
            foreach ($pupils as $p) {
                [$award, $allowance] = $this->secondaryPayees($p, $round);
                Payment::create([
                    'payment_round_id' => $round->id, 'payee' => $award, 'purpose' => 'award', 'secondary_pupil_id' => $p->id,
                    'secondary_school_id' => $award === 'school' ? $p->secondary_school_id : null,
                    'amount' => $round->amountFor($p->level_group, $p->annual_fee),
                ]);
                if ($round->allowance_amount > 0) {
                    Payment::create(['payment_round_id' => $round->id, 'payee' => $allowance, 'purpose' => 'allowance', 'secondary_pupil_id' => $p->id, 'amount' => $round->allowance_amount]);
                }
            }
        });
        Audit::log('finance.secondary_students_added', $round, ['count' => $pupils->count(), 'past_final_session' => $this->lastStopped, 'stopped_by_officer' => $this->lastStoppedByOfficer]);

        return $pupils->count();
    }

    /** Re-points a secondary payment not yet scheduled at the right recipient (after a setting or an account changes). */
    public function refreshSecondaryPayee(Payment $payment): void
    {
        if (! $payment->secondary_pupil_id || ! in_array($payment->status, ['pending', 'failed', 'held', 'verified'], true)) {
            return;
        }
        $pupil = $payment->pupil()->with('ownAccount')->first();
        [$award, $allowance] = $this->secondaryPayees($pupil, $payment->round);
        $payee = $payment->purpose === 'allowance' ? $allowance : $award;
        if ($payee !== $payment->payee) {
            // A verified payment was checked against a different recipient, so it must be checked again.
            $payment->update(['payee' => $payee, 'secondary_school_id' => $payee === 'school' ? $pupil->secondary_school_id : null]
                + ($payment->status === 'verified' ? ['status' => 'pending', 'verified_at' => null, 'verified_by' => null, 'verification_method' => null] : []));
        }
    }

    public function refreshSecondaryPayees(SecondaryPupil $pupil): void
    {
        $pupil->payments()->with('round')->get()->each(fn (Payment $p) => $this->refreshSecondaryPayee($p));
    }

    /** Applies changed round amounts (and recipient default) to payments not yet scheduled. */
    public function reprice(PaymentRound $round): void
    {
        $open = fn () => $round->payments()->whereIn('status', ['pending', 'verified', 'held']);
        if ($round->programme->level === 'secondary') {
            $open()->where('purpose', 'award')->with('pupil')->get()
                ->each(fn (Payment $p) => $p->update(['amount' => $round->amountFor($p->pupil->level_group, $p->pupil->annual_fee)]));
            $open()->where('purpose', 'allowance')->update(['amount' => (float) $round->allowance_amount]);
            $round->payments()->with('round')->get()->each(fn (Payment $p) => $this->refreshSecondaryPayee($p));

            return;
        }
        if ($round->amount_mode === 'per_student') {
            return;
        }
        $open()->with('student.scholarshipAdmission.institution:id,category')->get()
            ->each(fn (Payment $p) => $p->update(['amount' => $round->amountFor($p->student->scholarshipAdmission?->institution?->category)]));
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
        PaymentStopService::guard($payment);
        $this->refreshSecondaryPayee($payment);
        $payment->refresh();
        if (! $payment->account()) {
            throw ValidationException::withMessages(['bank' => match ($payment->payee) {
                'school' => 'Add the school\'s bank account first (Secondary → Schools).',
                'guardian' => 'Add the parent or guardian\'s bank account first, on the student\'s page.',
                'self' => 'Add the student\'s own bank account first, on the student\'s page.',
                default => 'Capture the student\'s bank account first.',
            }]);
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
        // Belt and braces: a stopped student never goes into a bank schedule.
        $payments = $round->payments()->where('status', 'verified')
            ->whereDoesntHave('student', fn ($q) => $q->whereNotNull('payment_stopped_at'))
            ->whereDoesntHave('pupil', fn ($q) => $q->whereNotNull('payment_stopped_at'))->get();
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
        $own = $s->prepared_by === $by->id;
        if ($own && ! $by->canApproveOwn()) {
            throw ValidationException::withMessages(['schedule' => 'You prepared this schedule, so another officer must approve it.']);
        }
        $s->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now()]);
        Audit::log('finance.schedule_approved', $s, $own ? ['self_approved' => true] : []);

        return $s;
    }

    public function cancelSchedule(PaymentSchedule $s): void
    {
        if (! in_array($s->status, ['prepared', 'approved'], true)) {
            throw ValidationException::withMessages(['schedule' => $s->status === 'paying' ? 'This schedule is being paid through Paystack and cannot be cancelled.' : 'A paid schedule cannot be cancelled.']);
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

    /** What the beneficiary's bank statement says. */
    public function narration(Payment $p, PaymentSchedule $s): string
    {
        $abbr = \App\Support\Branding::get('abbreviation');

        return mb_substr(match ($p->payee) {
            'school' => $abbr.' school fees: '.$p->pupil->full_name.' ('.$p->pupil->class_level.')',
            'guardian', 'self' => $abbr.' '.($p->purpose === 'allowance' ? 'allowance' : 'scholarship').' for '.$p->pupil->full_name,
            default => $abbr.' '.$s->round->name,
        }, 0, 100);
    }

    /** CSV rows for the bank / Remita bulk upload: one line per payment. */
    public function scheduleCsv(PaymentSchedule $s): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['S/N', 'Beneficiary name', 'Account number', 'Bank code', 'Bank name', 'Amount (NGN)', 'Narration', 'Reference', 'For', 'LGA']);
        $i = 0;
        $abbr = \App\Support\Branding::get('abbreviation');
        $s->payments()->with(['student.bankAccount', 'student.lga:id,name', 'application:id,reference', 'pupil.lga:id,name', 'pupil.ownAccount', 'school'])->orderBy('id')
            ->each(function (Payment $p) use ($out, &$i, $s, $abbr) {
                $acc = $p->account();
                [$for, $lga] = $p->pupil ? [$p->pupil->reference, $p->pupil->lga?->name] : [$p->application?->reference, $p->student->lga?->name];
                $narration = $this->narration($p, $s);
                fputcsv($out, [++$i, $acc['account_name'], $acc['account_number'], $acc['bank_code'], $acc['bank_name'], number_format($p->amount, 2, '.', ''),
                    mb_substr($narration, 0, 100), $s->reference.'-'.$p->id, $for, $lga]);
            });
        rewind($out);

        return stream_get_contents($out);
    }
}
