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

    public function rounds()
    {
        return PaymentRound::with('creator:id,name')->latest()->get()->map(fn (PaymentRound $r) => $r->toArray() + $this->totals($r));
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
        ];
    }

    public function createRound(Request $r)
    {
        $data = $r->validate($this->roundRules());
        $p = ScholarshipProgramme::active() ?? abort(404, 'There is no active scholarship programme.');
        $round = PaymentRound::create($data + ['scholarship_programme_id' => $p->id, 'created_by' => $r->user()->id]);
        Audit::log('finance.round_created', $round, $data);
        $added = $this->finance->addAwardedStudents($round);

        return response()->json(['round' => $round, 'added' => $added], 201);
    }

    public function updateRound(Request $r, PaymentRound $round)
    {
        abort_if($round->status === 'closed', 422, 'This round is closed.');
        $data = $r->validate($this->roundRules());
        $round->update($data);
        $this->finance->reprice($round);
        Audit::log('finance.round_updated', $round, $data);

        return $this->round($r, $round);
    }

    public function round(Request $r, PaymentRound $round)
    {
        $payments = $round->payments()
            ->with(['student:id,surname,first_name,other_names,lga_id', 'student.lga:id,name', 'student.bankAccount', 'student.scholarshipAdmission.institution:id,name,acronym,category', 'application:id,reference', 'verifier:id,name', 'schedule:id,reference,status'])
            ->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->when($r->schedule_id, fn ($q) => $q->where('payment_schedule_id', $r->schedule_id))
            ->when($r->q, fn ($q) => $q->whereHas('student', fn ($s) => $s->search($r->q)))
            ->orderBy('id')->paginate(50);
        $payments->getCollection()->transform(fn (Payment $p) => [
            'id' => $p->id,
            'student_id' => $p->student_id,
            'full_name' => $p->student->full_name,
            'lga' => $p->student->lga?->name,
            'reference' => $p->application?->reference,
            'institution' => $p->student->scholarshipAdmission?->institution?->acronym ?? $p->student->scholarshipAdmission?->institution?->name,
            'category' => $p->student->scholarshipAdmission?->institution?->category,
            'amount' => $p->amount,
            'status' => $p->status,
            'bank' => $p->student->bankAccount?->summary(),
            'verification_method' => $p->verification_method,
            'verified_by' => $p->verifier?->name,
            'verified_at' => $p->verified_at,
            'schedule' => $p->schedule?->only(['id', 'reference', 'status']),
            'note' => $p->note,
        ]);

        return [
            'round' => $round->load('creator:id,name')->toArray() + $this->totals($round),
            'schedules' => $round->schedules()->with(['preparer:id,name', 'approver:id,name'])->latest()->get(),
            'payments' => $payments,
        ];
    }

    public function addStudents(PaymentRound $round)
    {
        return ['added' => $this->finance->addAwardedStudents($round)];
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
        $payment->update($data['hold'] ? ['status' => 'held', 'note' => $data['note']] : ['status' => $payment->verified_at ? 'verified' : 'pending', 'note' => null]);
        Audit::log($data['hold'] ? 'finance.payment_held' : 'finance.payment_released', $payment, ['note' => $data['note'] ?? null]);

        return $payment;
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

    public function banks()
    {
        return collect(config('banks'))->map(fn ($name, $code) => ['code' => (string) $code, 'name' => $name])->sortBy('name')->values();
    }
}
