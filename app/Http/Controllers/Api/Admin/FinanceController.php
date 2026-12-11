<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentRound;
use App\Models\PaymentSchedule;
use App\Models\ScholarshipProgramme;
use App\Services\FinanceService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Payment rounds, amounts, schedules for the bank, and payment status. */
class FinanceController extends Controller
{
    public function __construct(private FinanceService $finance) {}

    public function rounds(Request $r)
    {
        $level = $r->query('level', 'tertiary');

        return PaymentRound::with('creator:id,name', 'programme:id,name,level')->whereHas('programme', fn ($q) => $q->where('level', $level))->latest()->get()->map(fn (PaymentRound $r) => $r->toArray() + $this->totals($r));
    }

    private function totals(PaymentRound $r): array
    {
        $by = $r->payments()->selectRaw('status, count(*) c, sum(amount) t')->groupBy('status')->get()->keyBy('status');

        return [
            'counts' => $by->map(fn ($x) => (int) $x->c),
            'amounts' => $by->map(fn ($x) => (float) $x->t),
            'students' => (int) $by->sum('c'),
            'total' => (float) $by->sum('t'),
        ];
    }

    private function roundRules(): array
    {
        return [
            'name' => 'required|string|max:150',
            'amount_mode' => 'required|in:flat,by_category,per_student',
            'flat_amount' => 'required_if:amount_mode,flat|nullable|numeric|min:0',
            'category_amounts' => 'required_if:amount_mode,by_category|nullable|array',
            'category_amounts.university' => 'nullable|numeric|min:0',
            'category_amounts.polytechnic' => 'nullable|numeric|min:0',
            'category_amounts.college_of_education' => 'nullable|numeric|min:0',
            'category_amounts.junior' => 'nullable|numeric|min:0',
            'category_amounts.senior' => 'nullable|numeric|min:0',
            'allowance_amount' => 'nullable|numeric|min:0',
            'pay_to' => 'nullable|in:school,guardian,student,per_student',
        ];
    }

    public function createRound(Request $r)
    {
        $data = $r->validate($this->roundRules() + ['level' => 'nullable|in:'.(\App\Support\Modules::secondary() ? 'tertiary,secondary' : 'tertiary')]);
        $level = $data['level'] ?? 'tertiary';
        unset($data['level']);
        if (empty($data['pay_to'])) {
            unset($data['pay_to']); // Tertiary rounds: students are always paid into their own account.
        }
        $p = ScholarshipProgramme::active($level) ?? abort(422, 'There is no active '.$level.' programme. Turn one on in Settings → Programme and rules.');
        $round = PaymentRound::create($data + ['scholarship_programme_id' => $p->id, 'created_by' => $r->user()->id]);
        Audit::log('finance.round_created', $round, $data);
        $added = $this->finance->addAwardedStudents($round);

        return response()->json(['round' => $round, 'added' => $added, 'past_final_session' => $this->finance->lastStopped, 'stopped_by_officer' => $this->finance->lastStoppedByOfficer] + $this->finance->lastHeldForResult, 201);
    }

    public function updateRound(Request $r, PaymentRound $round)
    {
        abort_if($round->status === 'closed', 422, 'This round is closed.');
        $data = $r->validate($this->roundRules());
        if (empty($data['pay_to'])) {
            unset($data['pay_to']); // Not used by tertiary rounds; keep what is stored.
        }
        $round->update($data);
        $this->finance->reprice($round);
        Audit::log('finance.round_updated', $round, $data);

        return $this->round($r, $round);
    }

    public function round(Request $r, PaymentRound $round)
    {
        $payments = $round->payments()
            ->with(['student:id,surname,first_name,other_names,lga_id,payment_stopped_at,payment_stop_reason,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by', 'student.lga:id,name', 'student.bankAccount', 'student.scholarshipAdmission.institution:id,name,acronym,category', 'application:id,reference', 'verifier:id,name', 'schedule:id,reference,status',
                'pupil:id,reference,surname,first_name,other_names,class_level,lga_id,payment_stopped_at,payment_stop_reason,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by,guardian_name,secondary_school_id,bank_code,bank_name,account_last4,account_name,resolved_name,name_check,account_checked_at', 'pupil.lga:id,name', 'pupil.school:id,name', 'pupil.ownAccount', 'school'])
            ->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->when($r->payee, fn ($q) => $q->where('payee', $r->payee))
            ->when($r->schedule_id, fn ($q) => $q->where('payment_schedule_id', $r->schedule_id))
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->whereHas('student', fn ($s) => $s->search($r->q))->orWhereHas('pupil', fn ($s) => $s->search($r->q))
                ->orWhereHas('school', fn ($s) => $s->where('name', 'like', '%'.$r->q.'%'))))
            ->orderBy('secondary_pupil_id')->orderBy('id')->paginate(50);
        $payments->getCollection()->transform(fn (Payment $p) => [
            'id' => $p->id,
            'payee' => $p->payee,
            'purpose' => $p->purpose,
            'student_id' => $p->student_id,
            'pupil_id' => $p->secondary_pupil_id,
            'full_name' => $p->student?->full_name ?? $p->pupil?->full_name,
            'payee_name' => $p->payeeName(),
            'payment_stop' => \App\Services\PaymentStopService::of($p->pupil ?? $p->student),
            'lga' => $p->student?->lga?->name ?? $p->pupil?->lga?->name,
            'reference' => $p->application?->reference ?? $p->pupil?->reference,
            'institution' => $p->pupil ? $p->pupil->school?->name : ($p->student->scholarshipAdmission?->institution?->acronym ?? $p->student->scholarshipAdmission?->institution?->name),
            'category' => $p->pupil ? $p->pupil->class_level : $p->student->scholarshipAdmission?->institution?->category,
            'amount' => $p->amount,
            'status' => $p->status,
            'bank' => $p->account()['summary'] ?? null,
            'verification_method' => $p->verification_method,
            'verified_by' => $p->verifier?->name,
            'verified_at' => $p->verified_at,
            'schedule' => $p->schedule?->only(['id', 'reference', 'status']),
            'note' => $p->note,
            'transfer_status' => $p->transfer_status,
            'transfer_message' => $p->transfer_message,
        ]);

        return [
            'round' => $round->load('creator:id,name', 'programme:id,name,level')->toArray() + $this->totals($round),
            'schedules' => $round->schedules()->with(['preparer:id,name', 'approver:id,name', 'transferStarter:id,name'])->latest()->get()->each(function ($s) {
                $s->sending = $s->payments()->where('status', 'sending')->count();
                $s->waiting = $s->payments()->where('status', 'scheduled')->count();
            }),
            'paystack_transfers' => \App\Support\Integrations::transfersEnabled() && app(\App\Services\Banking\Paystack::class)->configured(),
            'require_presence' => \App\Support\DisbursementSettings::requirePresence(),
            'payments' => $payments,
        ];
    }

    public function addStudents(PaymentRound $round)
    {
        $added = $this->finance->addAwardedStudents($round);

        return ['added' => $added, 'past_final_session' => $this->finance->lastStopped, 'stopped_by_officer' => $this->finance->lastStoppedByOfficer] + $this->finance->lastHeldForResult;
    }

    public function setAmount(Request $r, Payment $payment)
    {
        $data = $r->validate(['amount' => 'required|numeric|min:0|max:100000000']);
        if (! in_array($payment->status, ['pending', 'verified', 'held', 'failed'], true)) {
            throw ValidationException::withMessages(['amount' => 'A scheduled or paid amount cannot be changed.']);
        }
        $old = $payment->amount;
        $payment->update($data);
        Audit::log('finance.amount_changed', $payment, ['from' => $old, 'to' => $data['amount']]);

        return $payment;
    }

    public function hold(Request $r, Payment $payment)
    {
        $data = $r->validate(['hold' => 'required|boolean', 'note' => 'required_if:hold,true|nullable|string|max:500']);
        if (! in_array($payment->status, ['pending', 'verified', 'held'], true)) {
            throw ValidationException::withMessages(['payment' => 'Only a payment not yet scheduled can be held.']);
        }
        if (! $data['hold']) {
            \App\Services\PaymentStopService::guard($payment);
        }
        $payment->update($data['hold'] ? ['status' => 'held', 'note' => $data['note']] : ['status' => $payment->verified_at ? 'verified' : 'pending', 'note' => null]);
        Audit::log($data['hold'] ? 'finance.payment_held' : 'finance.payment_released', $payment, ['note' => $data['note'] ?? null]);

        return $payment;
    }

    /**
     * Payments confirmed on the round page: secondary payments to schools and guardians (with a note on how they
     * were checked) and, when in-person verification is switched off, any payment.
     */
    public function verifyMany(Request $r, PaymentRound $round)
    {
        $presence = \App\Support\DisbursementSettings::requirePresence();
        $data = $r->validate(['payment_ids' => 'required|array|min:1', 'payment_ids.*' => 'integer', 'note' => ($presence ? 'required' : 'nullable').'|string|max:500']);
        $done = 0;
        $errors = [];
        $payments = $round->payments()->whereIn('id', $data['payment_ids'])->when($presence, fn ($q) => $q->whereIn('payee', ['school', 'guardian']))->get();
        foreach ($payments as $p) {
            try {
                $deskOnly = in_array($p->payee, ['student', 'self'], true);
                $this->finance->verify($p, $deskOnly ? 'not_required' : 'manual', $data['note'] ?? ($deskOnly ? null : 'Checked on the round page'), $r->user());
                $done++;
            } catch (ValidationException $e) {
                $errors[] = $p->payeeName().': '.collect($e->errors())->flatten()->first();
            }
        }

        return ['verified' => $done, 'errors' => array_slice($errors, 0, 20)];
    }

    /**
     * In-person verification switched off: verifies every payment in the round that is ready (bank account and
     * amount in place). Payments on hold, stopped or already in a schedule are left alone.
     */
    public function verifyAllReady(Request $r, PaymentRound $round)
    {
        if (\App\Support\DisbursementSettings::requirePresence()) {
            throw ValidationException::withMessages(['round' => 'In-person verification is switched on: students are verified at the Disbursement desk.']);
        }
        $done = 0;
        $errors = [];
        foreach ($round->payments()->whereIn('status', ['pending', 'failed'])->orderBy('id')->cursor() as $p) {
            try {
                $deskOnly = in_array($p->payee, ['student', 'self'], true);
                $this->finance->verify($p, $deskOnly ? 'not_required' : 'manual', $deskOnly ? null : 'Checked on the round page', $r->user());
                $done++;
            } catch (ValidationException $e) {
                $errors[] = $p->payeeName().': '.collect($e->errors())->flatten()->first();
            }
        }
        Audit::log('finance.verified_all_ready', $round, ['verified' => $done, 'not_ready' => count($errors)]);

        return ['verified' => $done, 'not_ready' => count($errors), 'errors' => array_slice($errors, 0, 20)];
    }

    public function prepareSchedule(Request $r, PaymentRound $round)
    {
        return $this->finance->prepareSchedule($round, $r->user());
    }

    public function approveSchedule(Request $r, PaymentSchedule $schedule)
    {
        return $this->finance->approveSchedule($schedule, $r->user());
    }

    public function cancelSchedule(PaymentSchedule $schedule)
    {
        $this->finance->cancelSchedule($schedule);

        return ['ok' => true];
    }

    public function markPaid(Request $r, PaymentSchedule $schedule)
    {
        $data = $r->validate(['bank_reference' => 'required|string|max:120', 'failed_ids' => 'nullable|array', 'failed_ids.*' => 'integer']);
        $this->finance->markPaid($schedule, $data['bank_reference'], $data['failed_ids'] ?? [], $r->user());

        return $schedule->fresh();
    }

    public function download(PaymentSchedule $schedule)
    {
        abort_unless(in_array($schedule->status, ['approved', 'paid'], true), 422, 'The schedule must be approved before it can be downloaded.');
        Audit::log('finance.schedule_downloaded', $schedule);

        return response($this->finance->scheduleCsv($schedule), 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$schedule->reference.'.csv"',
        ]);
    }

    /**
     * A printable payment schedule: either the verified payments of a round that are not yet in a bank schedule
     * (for review and sign-off), or the payments of one bank schedule. Account numbers are shown in full, so each print is audited.
     */
    public function print(Request $r, PaymentRound $round)
    {
        $data = $r->validate(['schedule_id' => 'nullable|integer', 'sort' => 'nullable|in:name,lga,bank,institution', 'payee' => 'nullable|in:student,school,guardian,self']);
        $schedule = isset($data['schedule_id']) ? $round->schedules()->with(['preparer:id,name', 'approver:id,name'])->findOrFail($data['schedule_id']) : null;

        $query = $round->payments()->with(['student:id,surname,first_name,other_names,lga_id', 'student.lga:id,name', 'student.bankAccount', 'student.scholarshipAdmission.institution:id,name,acronym',
            'application:id,reference', 'verifier:id,name', 'pupil.lga:id,name', 'pupil.school:id,name', 'pupil.ownAccount', 'school']);
        $schedule ? $query->where('payment_schedule_id', $schedule->id) : $query->where('status', 'verified')->whereNull('payment_schedule_id');
        $query->when($data['payee'] ?? null, fn ($q, $v) => $q->where('payee', $v));

        $rows = $query->get()->map(function (Payment $p) {
            $acc = $p->account();
            $pupil = $p->pupil;

            return [
                'id' => $p->id,
                'name' => $p->student?->full_name ?? $pupil?->full_name,
                'reference' => $p->application?->reference ?? $pupil?->reference,
                'lga' => $p->student?->lga?->name ?? $pupil?->lga?->name,
                'institution' => $pupil ? trim(($pupil->school?->name ?? '').' · '.$pupil->class_level, ' ·') : ($p->student?->scholarshipAdmission?->institution?->acronym ?: $p->student?->scholarshipAdmission?->institution?->name),
                'payee' => $p->payee,
                'purpose' => $p->purpose,
                'payee_name' => $p->payeeName(),
                'account_name' => $acc['account_name'] ?? null,
                'bank_name' => $acc['bank_name'] ?? null,
                'account_number' => $acc['account_number'] ?? null,
                'amount' => (float) $p->amount,
                'status' => $p->status,
                'verified_by' => $p->verifier?->name,
                'verification_method' => $p->verification_method,
            ];
        });
        $sortKey = ['name' => 'name', 'lga' => 'lga', 'bank' => 'bank_name', 'institution' => 'institution'][$data['sort'] ?? 'name'];
        $rows = $rows->sortBy(fn ($x) => mb_strtolower(($x[$sortKey] ?? '').' '.$x['name']))->values();

        Audit::log('finance.schedule_printed', $schedule ?? $round, ['scope' => $schedule ? 'schedule' : 'verified', 'count' => $rows->count(), 'total' => $rows->sum('amount')]);

        return [
            'round' => $round->load('programme:id,name,level,session')->only(['id', 'name', 'programme']),
            'schedule' => $schedule?->only(['id', 'reference', 'status', 'created_at', 'approved_at', 'paid_at', 'bank_reference', 'preparer', 'approver']),
            'scope' => $schedule ? 'schedule' : 'verified',
            'rows' => $rows,
            'count' => $rows->count(),
            'total' => round($rows->sum('amount'), 2),
            'missing_accounts' => $rows->whereNull('account_number')->count(),
            'printed_by' => $r->user()->name,
            'printed_at' => now(),
        ];
    }

    /** Pay an approved schedule into each beneficiary's account through Paystack Transfers. */
    public function payWithPaystack(Request $r, PaymentSchedule $schedule, \App\Services\Banking\PaystackTransferService $transfers)
    {
        $r->validate(['confirm_reference' => 'required|string'], ['confirm_reference.required' => 'Type the schedule reference to confirm.']);
        if (strcasecmp(trim($r->confirm_reference), $schedule->reference) !== 0) {
            throw \Illuminate\Validation\ValidationException::withMessages(['confirm_reference' => 'That is not this schedule\'s reference.']);
        }

        return $transfers->start($schedule, $r->user());
    }

    /** Ask Paystack how the transfers still being sent ended. */
    public function checkPaystack(PaymentSchedule $schedule, \App\Services\Banking\PaystackTransferService $transfers)
    {
        abort_unless($schedule->method === 'paystack', 422, 'This schedule is not paid through Paystack.');

        return $transfers->check($schedule);
    }

    public function payToOptions()
    {
        return ['round' => FinanceService::ROUND_PAY_TO, 'student' => \App\Models\SecondaryPupil::PAY_TO];
    }

    public function banks(\App\Services\Banking\BankDirectory $banks)
    {
        return $banks->options();
    }
}
