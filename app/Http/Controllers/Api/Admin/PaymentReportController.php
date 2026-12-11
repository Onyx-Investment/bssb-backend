<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentRound;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Payments report: what has been paid, what failed and what is still on the way, round by round, with the
 * latest round compared with the one before. Amounts are naira; "failed" means the payment is failed now
 * (a failed payment that was paid on a retry counts as paid).
 */
class PaymentReportController extends Controller
{
    private const OPEN = ['pending', 'verified', 'scheduled'];

    public function index(Request $r)
    {
        $level = $r->query('level') === 'secondary' && \App\Support\Modules::secondary() ? 'secondary' : 'tertiary';
        $rounds = PaymentRound::with('programme:id,name,session,level')->whereHas('programme', fn ($q) => $q->where('level', $level))
            ->orderBy('created_at')->orderBy('id')->get();
        $ids = $rounds->pluck('id');

        $byRound = Payment::whereIn('payment_round_id', $ids)
            ->selectRaw('payment_round_id, status, count(*) c, coalesce(sum(amount), 0) t, count(distinct coalesce(secondary_pupil_id, student_id)) people')
            ->groupBy('payment_round_id', 'status')->get()->groupBy('payment_round_id');
        $paidDates = Payment::whereIn('payment_round_id', $ids)->where('status', 'paid')
            ->selectRaw('payment_round_id, min(paid_at) first_paid, max(paid_at) last_paid')->groupBy('payment_round_id')->get()->keyBy('payment_round_id');

        $rows = $rounds->map(function (PaymentRound $round) use ($byRound, $paidDates) {
            $g = collect($byRound->get($round->id, []))->keyBy('status');
            $n = fn (array|string $st) => (int) collect((array) $st)->sum(fn ($s) => $g->get($s)?->c ?? 0);
            $t = fn (array|string $st) => (float) collect((array) $st)->sum(fn ($s) => $g->get($s)?->t ?? 0);

            return [
                'id' => $round->id, 'name' => $round->name, 'session' => $round->programme?->session, 'status' => $round->status,
                'created_at' => $round->created_at?->toIso8601String(),
                'first_paid' => $paidDates->get($round->id)?->first_paid, 'last_paid' => $paidDates->get($round->id)?->last_paid,
                'payments' => (int) $g->sum('c'), 'total' => (float) $g->sum('t'),
                'paid' => ['count' => $n('paid'), 'amount' => $t('paid')],
                'failed' => ['count' => $n('failed'), 'amount' => $t('failed')],
                'held' => ['count' => $n('held'), 'amount' => $t('held')],
                'in_progress' => ['count' => $n(self::OPEN), 'amount' => $t(self::OPEN)],
            ];
        })->values();

        $sum = fn (string $k, string $f) => $f === 'count' ? (int) $rows->sum(fn ($x) => $x[$k]['count']) : (float) $rows->sum(fn ($x) => $x[$k]['amount']);
        $paidPayments = Payment::whereIn('payment_round_id', $ids)->where('status', 'paid');

        // Latest round against the one before it.
        $latest = $rows->last();
        $previous = $rows->count() > 1 ? $rows[$rows->count() - 2] : null;
        $change = fn ($a, $b) => $b ? round(($a - $b) / $b * 100, 1) : null;

        return [
            'level' => $level,
            'totals' => [
                'rounds' => $rows->count(),
                'paid' => ['count' => $sum('paid', 'count'), 'amount' => $sum('paid', 'amount')],
                'failed' => ['count' => $sum('failed', 'count'), 'amount' => $sum('failed', 'amount')],
                'held' => ['count' => $sum('held', 'count'), 'amount' => $sum('held', 'amount')],
                'in_progress' => ['count' => $sum('in_progress', 'count'), 'amount' => $sum('in_progress', 'amount')],
                'students_paid' => (int) (clone $paidPayments)->distinct()->count(DB::raw('coalesce(secondary_pupil_id, student_id)')),
                'success_rate' => ($done = $sum('paid', 'count') + $sum('failed', 'count')) ? round($sum('paid', 'count') / $done * 100, 1) : null,
            ],
            'comparison' => $latest ? [
                'latest' => $latest, 'previous' => $previous,
                'paid_amount_change' => $previous ? $change($latest['paid']['amount'], $previous['paid']['amount']) : null,
                'paid_count_change' => $previous ? $change($latest['paid']['count'], $previous['paid']['count']) : null,
                'failed_count_change' => $previous ? $latest['failed']['count'] - $previous['failed']['count'] : null,
            ] : null,
            'rounds' => $rows,
            'by_session' => $rows->groupBy('session')->map(fn ($g, $s) => ['session' => $s, 'rounds' => $g->count(), 'paid' => (float) $g->sum(fn ($x) => $x['paid']['amount']), 'students' => (int) $g->sum(fn ($x) => $x['paid']['count'])])->values(),
            'by_lga' => $this->paidBy($ids, $level, 'lga'),
            'by_kind' => $level === 'tertiary' ? $this->paidBy($ids, $level, 'kind') : [],
            'recent_failures' => Payment::whereIn('payment_round_id', $ids)->where('status', 'failed')
                ->with(['student:id,surname,first_name,other_names', 'pupil:id,surname,first_name,other_names', 'school:id,name', 'round:id,name'])
                ->latest('updated_at')->limit(15)->get()
                ->map(fn (Payment $p) => ['id' => $p->id, 'round_id' => $p->payment_round_id, 'round' => $p->round?->name, 'name' => $p->payeeName(), 'amount' => (float) $p->amount,
                    'reason' => $p->transfer_message ?: $p->note, 'when' => $p->updated_at?->toIso8601String()]),
        ];
    }

    /** Paid amounts split by LGA or by kind of institution. */
    private function paidBy($roundIds, string $level, string $by): array
    {
        $q = Payment::query()->whereIn('payments.payment_round_id', $roundIds)->where('payments.status', 'paid');
        if ($level === 'secondary') {
            $q->join('secondary_pupils as p', 'p.id', '=', 'payments.secondary_pupil_id')->leftJoin('lgas', 'lgas.id', '=', 'p.lga_id')
                ->selectRaw("coalesce(lgas.name, 'Not recorded') k");
        } elseif ($by === 'lga') {
            $q->join('students as s', 's.id', '=', 'payments.student_id')->leftJoin('lgas', 'lgas.id', '=', 's.lga_id')
                ->selectRaw("coalesce(lgas.name, 'Not recorded') k");
        } else {
            $q->join('students as s', 's.id', '=', 'payments.student_id')
                ->leftJoin('admission_records as ar', fn ($j) => $j->on('ar.student_id', '=', 's.id')->where('ar.is_scholarship_admission', true))
                ->leftJoin('institutions as i', 'i.id', '=', 'ar.institution_id')
                ->selectRaw("coalesce(case when i.country is not null and i.country <> '' then 'abroad' else i.category end, 'not_recorded') k");
        }

        return $q->selectRaw('count(*) c, coalesce(sum(payments.amount), 0) t')->groupBy('k')->orderByDesc('t')->get()
            ->map(fn ($x) => ['name' => $x->k, 'count' => (int) $x->c, 'amount' => (float) $x->t])->all();
    }
}
