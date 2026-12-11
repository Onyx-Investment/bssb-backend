<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Payment;
use App\Models\SecondaryPupil;
use App\Services\GraduationService;
use App\Services\PaymentStopService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Graduation and payment stoppages: when each award ends, who is in their final session,
 * who finishes next session, and who has already finished. Officers can set a final session by hand.
 */
class StoppageController extends Controller
{
    public const STANDINGS = [
        'halted' => 'Payment stopped by an officer',
        'requested' => 'Stop waiting for a supervisor\'s approval',
        'final' => 'Final session: payments stop after this session',
        'next' => 'Final session is next session',
        'stopped' => 'Finished: no longer paid',
        'unknown' => 'Final session not known',
        'continuing' => 'Continuing',
    ];

    public function index(Request $r)
    {
        $level = $r->query('level') === 'secondary' && \App\Support\Modules::secondary() ? 'secondary' : 'tertiary';
        $session = GraduationService::currentSession($level);
        $rows = $level === 'secondary' ? $this->secondaryRows($session) : $this->tertiaryRows($session);

        $counts = $rows->countBy('standing')->all() + array_fill_keys(array_keys(self::STANDINGS), 0);
        $filtered = $rows
            ->when($r->standing, fn ($c) => $c->where('standing', $r->standing))
            ->when($r->lga, fn ($c) => $c->where('lga', $r->lga))
            ->when($r->q, fn ($c) => $c->filter(fn ($x) => str_contains(mb_strtolower($x['name'].' '.$x['reference'].' '.$x['institution']), mb_strtolower($r->q))))
            ->sortBy(fn ($x) => sprintf('%d|%s|%s', $x['final_start'] ?? 9999, $x['lga'], $x['name']))->values();

        if ($r->query('format') === 'csv') {
            Audit::log('stoppages.exported', null, ['level' => $level, 'count' => $filtered->count()]);

            return $this->csv($filtered, $level, 'payment-stoppages');
        }

        $page = max(1, (int) $r->query('page', 1));
        $paged = new LengthAwarePaginator($filtered->forPage($page, 50)->values(), $filtered->count(), 50, $page);

        return [
            'level' => $level,
            'session' => $session,
            'next_session' => ($s = GraduationService::start($session)) !== null ? GraduationService::name($s + 1) : null,
            'counts' => $counts,
            'lgas' => $rows->pluck('lga')->filter()->unique()->sort()->values(),
            'standings' => self::STANDINGS,
            'rows' => $paged,
        ];
    }

    private function tertiaryRows(?string $session): Collection
    {
        return Application::where('status', 'awarded')
            ->with(['student:id,surname,first_name,other_names,lga_id,payment_stopped_at,payment_stop_reason,payment_stopped_by,payment_stop_approved_by,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by', 'student.paymentStopper:id,name', 'student.paymentStopApprover:id,name', 'student.paymentStopRequester:id,name', 'student.lga:id,name', 'student.scholarshipAdmission.course:id,name,duration_years',
                'student.scholarshipAdmission.institution:id,name,acronym,category', 'programme:id,session', 'finalSetter:id,name'])
            ->orderByDesc('id')->get()->unique('student_id')
            ->map(function (Application $a) use ($session) {
                $g = GraduationService::forApplication($a);
                $adm = $a->student?->scholarshipAdmission;

                return [
                    'kind' => 'tertiary', 'id' => $a->id, 'student_id' => $a->student_id,
                    'name' => $a->student?->full_name ?? '', 'reference' => $a->reference ?? '', 'lga' => $a->student?->lga?->name ?? '',
                    'institution' => $adm?->institution?->acronym ?: ($adm?->institution?->name ?? ''),
                    'course' => $adm?->course?->name ?? $adm?->department,
                    'entry' => trim(($g['entry_session'] ?? '—').' · '.($g['entry_type'] === 'DE' ? 'Direct entry' : 'UTME')),
                    'years' => $g['years'],
                    'set_by' => $a->finalSetter?->name, 'set_at' => $a->final_session_set_at,
                    'payment_stop' => PaymentStopService::of($a->student),
                ] + $g + ['standing' => $a->student?->payment_stopped_at ? 'halted' : ($a->student?->payment_stop_requested_at ? 'requested' : GraduationService::standing($g['final_start'], $session))];
            })->values();
    }

    private function secondaryRows(?string $session): Collection
    {
        return SecondaryPupil::where('status', 'approved')->with(['lga:id,name', 'school:id,name', 'programme:id,session', 'finalSetter:id,name', ...PaymentStopService::PEOPLE])->get()
            ->map(function (SecondaryPupil $p) use ($session) {
                $g = GraduationService::forPupil($p);

                return [
                    'kind' => 'secondary', 'id' => $p->id, 'student_id' => $p->id,
                    'name' => $p->full_name, 'reference' => $p->reference ?? '', 'lga' => $p->lga?->name ?? '',
                    'institution' => $p->school?->name ?? '',
                    'course' => ($now = GraduationService::classIn($p, $session)) ? "{$now} this session" : 'Past SS3',
                    'entry' => $p->class_level.' in '.($g['entry_session'] ?? '—'),
                    'years' => null,
                    'set_by' => $p->finalSetter?->name, 'set_at' => $p->final_session_set_at,
                    'payment_stop' => PaymentStopService::of($p),
                ] + $g + ['standing' => $p->payment_stopped_at ? 'halted' : ($p->payment_stop_requested_at ? 'requested' : GraduationService::standing($g['final_start'], $session))];
            })->values();
    }

    /**
     * Upcoming stoppages: award holders whose payments end after this session (last payment now) or after next
     * session, with what they were last paid, so finance can plan the money freed up.
     */
    public function upcoming(Request $r)
    {
        $level = $r->query('level') === 'secondary' && \App\Support\Modules::secondary() ? 'secondary' : 'tertiary';
        $session = GraduationService::currentSession($level);
        $rows = ($level === 'secondary' ? $this->secondaryRows($session) : $this->tertiaryRows($session))
            ->whereIn('standing', ['final', 'next'])->values();
        $last = $this->lastAmounts($rows, $level);
        $rows = $rows->map(fn ($x) => $x + ['last_amount' => $last[$x['student_id']] ?? null])
            ->sortBy(fn ($x) => sprintf('%s|%s|%s', $x['standing'] === 'final' ? 0 : 1, $x['institution'], $x['name']))->values();

        if ($r->query('format') === 'csv') {
            Audit::log('stoppages.upcoming_exported', null, ['level' => $level, 'count' => $rows->count()]);

            return $this->csv($rows, $level, 'upcoming-stoppages');
        }

        $group = fn (string $standing) => [
            'count' => $rows->where('standing', $standing)->count(),
            'amount' => (float) $rows->where('standing', $standing)->sum('last_amount'),
            'by_institution' => $rows->where('standing', $standing)->groupBy(fn ($x) => $x['institution'] ?: 'Not recorded')
                ->map(fn ($g, $k) => ['name' => $k, 'count' => $g->count()])->sortByDesc('count')->values()->take(12),
            'by_lga' => $rows->where('standing', $standing)->groupBy(fn ($x) => $x['lga'] ?: 'Not recorded')
                ->map(fn ($g, $k) => ['name' => $k, 'count' => $g->count()])->sortByDesc('count')->values(),
        ];

        return [
            'level' => $level,
            'session' => $session,
            'next_session' => ($st = GraduationService::start($session)) !== null ? GraduationService::name($st + 1) : null,
            'after_next_session' => $st !== null ? GraduationService::name($st + 2) : null,
            'final' => $group('final'),
            'next' => $group('next'),
            'rows' => $rows->map(fn ($x) => collect($x)->only(['kind', 'id', 'student_id', 'name', 'reference', 'lga', 'institution', 'course', 'final_session', 'basis', 'standing', 'last_amount', 'source', 'note'])->all()),
        ];
    }

    /** The latest payment amount of each student (paid first, else the latest one in a round). */
    private function lastAmounts(Collection $rows, string $level): array
    {
        $ids = $rows->pluck('student_id')->all();
        if (! $ids) {
            return [];
        }
        $col = $level === 'secondary' ? 'secondary_pupil_id' : 'student_id';

        return Payment::whereIn($col, $ids)->when($level !== 'secondary', fn ($q) => $q->whereNull('secondary_pupil_id'))
            ->whereNotIn('status', ['held'])
            ->selectRaw("{$col} as who, amount, status, id")->orderByRaw("status = 'paid' desc")->orderByDesc('id')->get()
            ->groupBy('who')->map(fn ($g) => (float) $g->first()->amount)->all();
    }

    /** Asks for a student's payments to be stopped (tertiary: by their award). A different supervisor approves. */
    public function stopTertiary(Request $r, Application $application, PaymentStopService $stops)
    {
        $data = $r->validate(['reason' => 'required|string|min:5|max:500'], ['reason.required' => 'Say why the payments should be stopped.']);
        $stops->request($application->student, $data['reason'], $r->user());

        return ['requested' => true];
    }

    public function approveStopTertiary(Request $r, Application $application, PaymentStopService $stops)
    {
        return $stops->approve($application->student, $r->user());
    }

    public function rejectStopTertiary(Request $r, Application $application, PaymentStopService $stops)
    {
        $data = $r->validate(['note' => 'required|string|min:5|max:500'], ['note.required' => 'Say why the stop is turned down.']);
        $stops->reject($application->student, $data['note'], $r->user());

        return ['rejected' => true];
    }

    public function resumeTertiary(Request $r, Application $application, PaymentStopService $stops)
    {
        $data = $r->validate(['note' => 'required|string|min:5|max:500'], ['note.required' => 'Say why the payments are resumed.']);

        return $stops->resume($application->student, $data['note'], $r->user());
    }

    public function stopSecondary(Request $r, SecondaryPupil $pupil, PaymentStopService $stops)
    {
        $data = $r->validate(['reason' => 'required|string|min:5|max:500'], ['reason.required' => 'Say why the payments should be stopped.']);
        $stops->request($pupil, $data['reason'], $r->user());

        return ['requested' => true];
    }

    public function approveStopSecondary(Request $r, SecondaryPupil $pupil, PaymentStopService $stops)
    {
        return $stops->approve($pupil, $r->user());
    }

    public function rejectStopSecondary(Request $r, SecondaryPupil $pupil, PaymentStopService $stops)
    {
        $data = $r->validate(['note' => 'required|string|min:5|max:500'], ['note.required' => 'Say why the stop is turned down.']);
        $stops->reject($pupil, $data['note'], $r->user());

        return ['rejected' => true];
    }

    public function resumeSecondary(Request $r, SecondaryPupil $pupil, PaymentStopService $stops)
    {
        $data = $r->validate(['note' => 'required|string|min:5|max:500'], ['note.required' => 'Say why the payments are resumed.']);

        return $stops->resume($pupil, $data['note'], $r->user());
    }

    /** Set (or clear, to go back to the worked-out session) the final session of an award. */
    public function setTertiary(Request $r, Application $application)
    {
        abort_unless($application->status === 'awarded', 422, 'Only an awarded student has a final session.');
        $data = $this->validated($r);
        $before = GraduationService::forApplication($application)['final_session'];
        $application->update($this->changes($data, $r));
        $after = GraduationService::forApplication($application->fresh());
        $held = $this->holdLaterPayments(Payment::where('application_id', $application->id)->orWhere(fn ($q) => $q->where('student_id', $application->student_id)->whereNull('secondary_pupil_id')), $after['final_start'], $after['final_session']);
        Audit::log('stoppages.final_session_set', $application, ['from' => $before, 'to' => $after['final_session'], 'note' => $data['note'] ?? null, 'held' => $held]);

        return ['final_session' => $after['final_session'], 'held' => $held];
    }

    public function setSecondary(Request $r, SecondaryPupil $pupil)
    {
        abort_unless($pupil->status === 'approved', 422, 'Only an approved student has a final session.');
        $data = $this->validated($r);
        $before = GraduationService::forPupil($pupil)['final_session'];
        $pupil->update($this->changes($data, $r));
        $after = GraduationService::forPupil($pupil->fresh());
        $held = $this->holdLaterPayments(Payment::where('secondary_pupil_id', $pupil->id), $after['final_start'], $after['final_session']);
        Audit::log('stoppages.final_session_set', $pupil, ['from' => $before, 'to' => $after['final_session'], 'note' => $data['note'] ?? null, 'held' => $held]);

        return ['final_session' => $after['final_session'], 'held' => $held];
    }

    private function validated(Request $r): array
    {
        return $r->validate([
            'final_session' => ['nullable', 'regex:/^\d{4}\/\d{4}$/', function ($attr, $v, $fail) {
                if ($v && (int) substr($v, 5) !== (int) substr($v, 0, 4) + 1) {
                    $fail('The two years of a session follow each other, for example 2027/2028.');
                }
            }],
            'note' => 'required_with:final_session|nullable|string|min:5|max:500',
        ], ['final_session.regex' => 'Write the session as two years with a slash, for example 2027/2028.', 'note.required_with' => 'Say why (for example: repeated 300 level, extra year approved by the institution).']);
    }

    private function changes(array $data, Request $r): array
    {
        $set = ! empty($data['final_session']);

        return [
            'final_session' => $set ? $data['final_session'] : null,
            'final_session_note' => $set ? $data['note'] : null,
            'final_session_set_by' => $set ? $r->user()->id : null,
            'final_session_set_at' => $set ? now() : null,
        ];
    }

    /** Payments not yet in a bank schedule, in rounds after the final session, are put on hold. */
    private function holdLaterPayments($query, ?int $finalStart, ?string $finalSession): int
    {
        if ($finalStart === null) {
            return 0;
        }
        $held = 0;
        DB::transaction(function () use ($query, $finalStart, $finalSession, &$held) {
            $query->whereIn('status', ['pending', 'verified'])->whereNull('payment_schedule_id')->with('round.programme:id,session')->get()
                ->each(function (Payment $p) use ($finalStart, $finalSession, &$held) {
                    if (! GraduationService::payableIn($finalStart, $p->round?->programme?->session)) {
                        $p->update(['status' => 'held', 'note' => "Award ended: final session {$finalSession}."]);
                        $held++;
                    }
                });
        });

        return $held;
    }

    private function csv(Collection $rows, string $level, string $name)
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Name', 'Reference', 'LGA', $level === 'secondary' ? 'School' : 'Institution', $level === 'secondary' ? 'Class' : 'Course', $level === 'secondary' ? 'Class recorded' : 'Entry', 'Final session', 'How it was found', 'Standing', 'Note', 'Last amount', 'Payment stopped because']);
        foreach ($rows as $x) {
            fputcsv($out, [$x['name'], $x['reference'], $x['lga'], $x['institution'], $x['course'], $x['entry'], $x['final_session'] ?? 'Not known', $x['basis'], self::STANDINGS[$x['standing']], $x['note'], $x['last_amount'] ?? '', $x['payment_stop']['reason'] ?? '']);
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="'.$name.'-'.$level.'.csv"']);
    }
}
