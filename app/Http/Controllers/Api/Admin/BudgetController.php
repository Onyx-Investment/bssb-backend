<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BudgetTopup;
use App\Models\Payment;
use App\Models\PaymentRound;
use App\Models\ScholarshipProgramme;
use App\Services\BudgetService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Budget against money planned, committed and paid out, for one programme (the current one of a scheme by default). */
class BudgetController extends Controller
{
    public function show(Request $r)
    {
        $level = $r->query('level', 'tertiary');
        $programme = $r->programme_id ? ScholarshipProgramme::findOrFail($r->programme_id) : ScholarshipProgramme::active($level);
        $programmes = ScholarshipProgramme::where('level', $level)->latest('year')->get(['id', 'name', 'session', 'budget', 'is_active']);
        if (! $programme) {
            return ['programme' => null, 'programmes' => $programmes];
        }

        $payments = fn () => Payment::query()->whereHas('round', fn ($q) => $q->where('scholarship_programme_id', $programme->id));
        $byStatus = $payments()->selectRaw('status, count(*) c, coalesce(sum(amount),0) t')->groupBy('status')->get()->keyBy('status');
        $sum = fn (array $st) => (float) collect($st)->sum(fn ($s) => (float) ($byStatus[$s]->t ?? 0));
        $paid = $sum(['paid']);
        $committed = $sum(['verified', 'scheduled']);
        $planned = $sum(['pending', 'verified', 'scheduled', 'paid', 'failed']);
        $budget = (float) $programme->budget;

        $lgaExpr = 'coalesce(s.lga_id, sp.lga_id)';
        $byLga = $payments()->from('payments')->where('payments.status', 'paid')
            ->leftJoin('students as s', 's.id', '=', 'payments.student_id')
            ->leftJoin('secondary_pupils as sp', 'sp.id', '=', 'payments.secondary_pupil_id')
            ->join('lgas', 'lgas.id', '=', DB::raw($lgaExpr))
            ->selectRaw('lgas.name lga, count(*) c, sum(payments.amount) t')->groupBy('lgas.name')->orderByDesc('t')->get()
            ->map(fn ($x) => ['lga' => $x->lga, 'payments' => (int) $x->c, 'amount' => (float) $x->t]);

        $monthExpr = DB::connection()->getDriverName() === 'sqlite' ? "strftime('%Y-%m', paid_at)" : "date_format(paid_at, '%Y-%m')";
        $byMonth = $payments()->where('status', 'paid')->whereNotNull('paid_at')->where('paid_at', '>=', now()->subMonths(11)->startOfMonth())
            ->selectRaw("$monthExpr m, sum(amount) t")->groupBy('m')->pluck('t', 'm');
        $months = collect(range(11, 0))->map(fn ($i) => now()->subMonths($i)->format('Y-m'))
            ->map(fn ($m) => ['month' => $m, 'label' => \Carbon\Carbon::createFromFormat('Y-m', $m)->format('M Y'), 'amount' => (float) ($byMonth[$m] ?? 0)]);

        $rounds = PaymentRound::where('scholarship_programme_id', $programme->id)->latest()->get()->map(function (PaymentRound $round) {
            $t = $round->payments()->selectRaw('status, sum(amount) t')->groupBy('status')->pluck('t', 'status');

            return ['id' => $round->id, 'name' => $round->name, 'status' => $round->status,
                'planned' => (float) $t->except(['held'])->sum(), 'paid' => (float) ($t['paid'] ?? 0), 'committed' => (float) (($t['verified'] ?? 0) + ($t['scheduled'] ?? 0))];
        });

        $byPayee = $payments()->where('status', 'paid')->selectRaw('payee, sum(amount) t')->groupBy('payee')->pluck('t', 'payee')->map(fn ($v) => (float) $v);

        return [
            'programme' => $programme->only(['id', 'name', 'session', 'level', 'budget']),
            'topups' => $this->topups($programme, $r),
            'pending_topups' => (float) $programme->budgetTopups()->where('status', 'pending')->sum('amount'),
            'can_request_topup' => $r->user()->hasAnyRole(['finance_officer', 'supervisor', 'super_admin']),
            'programmes' => $programmes,
            'budget' => $budget,
            'disbursed' => $paid,
            'committed' => $committed,
            'planned' => $planned,
            'remaining' => $budget ? $budget - $paid : null,
            'uncommitted' => $budget ? $budget - $paid - $committed : null,
            'over_planned' => $budget && $planned > $budget,
            'counts' => $byStatus->map(fn ($x) => (int) $x->c),
            'amounts' => $byStatus->map(fn ($x) => (float) $x->t),
            'beneficiaries_paid' => $payments()->where('status', 'paid')->selectRaw('count(distinct coalesce(student_id, -secondary_pupil_id)) c')->value('c'),
            'by_lga' => $byLga,
            'by_month' => $months,
            'by_round' => $rounds,
            'by_payee' => $byPayee,
        ];
    }

    /** Ask for money to be added to a programme's budget. */
    public function requestTopup(Request $r, ScholarshipProgramme $programme, BudgetService $budgets)
    {
        $data = $r->validate([
            'amount' => 'required|numeric|min:1|max:999999999999',
            'reason' => 'required|string|min:5|max:500',
            'reference' => 'nullable|string|max:100',
        ], ['reason.required' => 'Say what the money is for (for example: second instalment, approval memo of 3 March).']);
        $budgets->request($programme, $r->user(), (float) $data['amount'], $data['reason'], $data['reference'] ?? null);

        return $this->show($r->merge(['programme_id' => $programme->id, 'level' => $programme->level]));
    }

    public function decideTopup(Request $r, BudgetTopup $topup, string $decision, BudgetService $budgets)
    {
        $data = $r->validate(['note' => ($decision === 'reject' ? 'required|string|min:3' : 'nullable|string').'|max:500']);
        match ($decision) {
            'approve' => $budgets->approve($topup, $r->user(), $data['note'] ?? null),
            'reject' => $budgets->reject($topup, $r->user(), $data['note']),
        };
        $p = $topup->programme;

        return $this->show($r->merge(['programme_id' => $p->id, 'level' => $p->level]));
    }

    public function cancelTopup(Request $r, BudgetTopup $topup, BudgetService $budgets)
    {
        $budgets->cancel($topup, $r->user());
        $p = $topup->programme;

        return $this->show($r->merge(['programme_id' => $p->id, 'level' => $p->level]));
    }

    /** Every top-up of a programme, newest first. */
    private function topups(ScholarshipProgramme $programme, Request $r): array
    {
        $me = $r->user();

        return $programme->budgetTopups()->with(['requester:id,name', 'decider:id,name'])->latest('id')->get()
            ->map(fn (BudgetTopup $t) => $t->only(['id', 'kind', 'amount', 'reason', 'reference', 'status', 'created_at', 'decided_at', 'decision_note', 'budget_after']) + [
                'status_label' => BudgetTopup::STATUSES[$t->status],
                'requested_by' => $t->requester?->name,
                'decided_by' => $t->decider?->name,
                'own' => $t->requested_by === $me->id,
                'can_decide' => $t->status === 'pending' && $me->hasAnyRole(['executive', 'super_admin']) && ($t->requested_by !== $me->id || $me->canApproveOwn()),
                'can_cancel' => $t->status === 'pending' && ($t->requested_by === $me->id || $me->hasRole('super_admin')),
            ])->all();
    }
}
