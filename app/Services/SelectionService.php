<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Lga;
use App\Models\ScholarshipProgramme;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Picks award winners from eligible, accepted applications using the programme's selection rules:
 * merit score (weights + priority points), number of awards and the LGA quota.
 * A supervisor confirms the selection; a different senior officer (Governor/executive or super admin) approves the awards.
 */
class SelectionService
{
    /** Applications that can be selected: every check verified and accepted, or eligible by the rules. */
    public const POOL = ['eligible', 'approved', 'selected', 'reserve'];

    /** A continuing scholar can be confirmed once verification passed (eligible) or a supervisor accepted the case (approved). */
    public const CONTINUING_READY = ['eligible', 'approved'];

    /** @return array{rules: array, rows: Collection, summary: array, by_lga: array} */
    public function preview(ScholarshipProgramme $programme): array
    {
        $rules = $programme->selectionRules();
        // Continuing scholars (already on the scholarship) are confirmed separately. Fresh students and students
        // already in school who apply for the first time compete: the latter on their CGPA.
        $apps = Application::where('scholarship_programme_id', $programme->id)
            ->whereIn('status', [...self::POOL, 'awarded'])
            ->with(['student:id,surname,first_name,other_names,gender,lga_id,source,payment_stopped_at,payment_stop_reason,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by', 'student.lga:id,name', 'student.jambRecords:id,student_id,score',
                'student.ssceRecords:id,student_id,subjects', 'student.scholarshipAdmission.institution:id,name,acronym,category,state,country', 'student.scholarshipAdmission.course:id,name', 'programme:id,session'])
            ->get()
            ->reject(fn (Application $a) => \App\Support\ContinuingScholars::isContinuing($a))
            ->values();
        $results = \App\Models\AcademicResult::whereIn('student_id', $apps->where('applicant_type', 'existing')->pluck('student_id'))
            ->where('for_session', $programme->session)->whereIn('status', ['submitted', 'verified'])->get()->keyBy('student_id');

        $ranked = $apps->map(function (Application $a) use ($rules, $results) {
            $m = MeritScore::for($a->student, $rules, $a->applicant_type === 'existing' ? $results->get($a->student_id) : null);

            return ['app' => $a, 'merit' => $m, 'group' => $a->applicant_type === 'existing' ? 'in_school' : 'fresh'];
        })->sortBy([fn ($x, $y) => $y['merit']['score'] <=> $x['merit']['score'], fn ($x, $y) => ($y['merit']['jamb'] ?? 0) <=> ($x['merit']['jamb'] ?? 0)])->values();

        // Already-awarded students keep their place and count against the totals.
        $awarded = $ranked->filter(fn ($r) => $r['app']->status === 'awarded');
        $open = $ranked->reject(fn ($r) => $r['app']->status === 'awarded')->values();
        $lgas = Lga::orderBy('name')->get(['id', 'name']);

        // Shared: one list for everyone. Separate: students already in school have their own places.
        $separate = ($rules['in_school']['mode'] ?? 'shared') === 'separate';
        $totalAll = (int) $rules['total_awards'];
        $placesIn = $separate ? min($totalAll, max(0, (int) ($rules['in_school']['places'] ?? 0))) : 0;
        $groups = $separate
            ? ['fresh' => $totalAll - $placesIn, 'in_school' => $placesIn]
            : ['all' => $totalAll];
        $chosen = [];
        $reason = [];
        foreach ($groups as $group => $places) {
            $inGroup = fn ($r) => $group === 'all' || $r['group'] === $group;
            [$c, $why] = $this->choose(
                $open->filter($inGroup),
                max(0, $places - $awarded->filter($inGroup)->count()),
                $this->quota($rules, $lgas, $places, $totalAll),
                $awarded->filter($inGroup),
            );
            $chosen += $c;
            $reason += $why;
        }
        $byGroup = $separate ? collect($groups)->map(fn ($places, $g) => [
            'places' => $places,
            'candidates' => $ranked->where('group', $g)->count(),
        ])->all() : null;

        $rank = 0;
        $rows = $ranked->map(function ($r) use (&$rank, $open, $chosen, $reason) {
            $rank++;
            $i = $open->search(fn ($o) => $o['app']->id === $r['app']->id);
            $a = $r['app'];
            $adm = $a->student->scholarshipAdmission;

            return [
                'rank' => $rank,
                'application_id' => $a->id,
                'reference' => $a->reference,
                'status' => $a->status,
                'student_id' => $a->student->id,
                'full_name' => $a->student->full_name,
                'payment_stop' => PaymentStopService::of($a->student),
                'gender' => $a->student->gender,
                'lga_id' => $a->student->lga_id,
                'lga' => $a->student->lga?->name,
                'institution' => $adm?->institution?->acronym ?? $adm?->institution?->name,
                'category' => $adm?->institution?->category,
                'course' => $adm?->course?->name ?? $adm?->department,
                'jamb' => $r['merit']['jamb'],
                'jamb_points' => $r['merit']['jamb_points'],
                'ssce_points' => $r['merit']['ssce_points'],
                'bonus' => $r['merit']['bonus'],
                'score' => $r['merit']['score'],
                // For the score breakdown.
                'breakdown' => [
                    'jamb_weight' => $r['merit']['jamb_weight'], 'ssce_weight' => $r['merit']['ssce_weight'],
                    'best_five' => collect($r['merit']['best_five'])->map(fn ($g, $subject) => ['subject' => ucwords(mb_strtolower($subject)), 'grade' => $g, 'points' => MeritScore::GRADE_POINTS[$g]])->values(),
                    'ssce_raw' => $r['merit']['ssce_raw'],
                    'bonus_points' => $r['merit']['bonus_points'],
                ],
                'group' => $r['group'],
                'basis' => $r['merit']['basis'],
                'cgpa' => $r['merit']['cgpa'],
                'cgpa_scale' => $r['merit']['cgpa_scale'],
                'cgpa_points' => $r['merit']['cgpa_points'],
                'outcome' => $a->status === 'awarded' ? 'awarded' : ($i !== false && isset($chosen[$i]) ? 'selected' : 'reserve'),
                'reason' => $a->status === 'awarded' ? 'Already awarded' : ($i !== false ? ($reason[$i] ?? null) : null),
            ];
        });

        $byLga = $lgas->map(fn ($l) => [
            'lga' => $l->name,
            'candidates' => $rows->where('lga_id', $l->id)->count(),
            'selected' => $rows->where('lga_id', $l->id)->whereIn('outcome', ['selected', 'awarded'])->count(),
        ])->values()->all();

        return [
            'rules' => $rules,
            'rows' => $rows,
            'by_lga' => $byLga,
            'summary' => [
                'candidates' => $rows->count(),
                'places' => (int) $rules['total_awards'],
                'selected' => $rows->whereIn('outcome', ['selected', 'awarded'])->count(),
                'awarded' => $rows->where('outcome', 'awarded')->count(),
                'awaiting_award' => $apps->where('status', 'selected')->count(),
                'in_school_mode' => $separate ? 'separate' : 'shared',
                'groups' => $byGroup,
            ],
        ];
    }

    /**
     * Picks up to $total from $open (best first): each LGA's best up to its quota, then the best remaining on merit.
     * Keys are positions in $open, so results from several groups can be merged.
     *
     * @return array{0: array<int, bool>, 1: array<int, string>}
     */
    private function choose(Collection $open, int $total, array $quota, Collection $awarded): array
    {
        $chosen = [];
        $reason = [];
        foreach ($awarded as $r) {
            $lid = $r['app']->student->lga_id;
            if (isset($quota[$lid])) {
                $quota[$lid] = max(0, $quota[$lid] - 1);
            }
        }
        if ($quota) {
            foreach ($open as $i => $r) {
                $lid = $r['app']->student->lga_id;
                if (count($chosen) < $total && ($quota[$lid] ?? 0) > 0) {
                    $chosen[$i] = true;
                    $reason[$i] = 'LGA quota';
                    $quota[$lid]--;
                }
            }
        }
        foreach ($open as $i => $r) {
            if (count($chosen) >= $total) {
                break;
            }
            if (! isset($chosen[$i])) {
                $chosen[$i] = true;
                $reason[$i] = 'Merit';
            }
        }

        return [$chosen, $reason];
    }

    /** LGA quota for a group with $places out of $total places: equal shares, or the custom quota in proportion. */
    private function quota(array $rules, Collection $lgas, int $places, int $total): array
    {
        return match ($rules['lga_quota']) {
            'equal' => $lgas->mapWithKeys(fn ($l) => [$l->id => intdiv($places, max(1, $lgas->count()))])->all(),
            'custom' => collect($rules['lga_quota_custom'])->mapWithKeys(fn ($n, $id) => [(int) $id => $total > 0 ? intdiv((int) $n * $places, $total) : 0])->all(),
            default => [],
        };
    }

    /**
     * A supervisor confirms the preview: chosen applications become "selected", the rest go on the reserve list.
     * When a second officer's approval is switched off (Settings → Awards), the selected students are awarded at once.
     */
    public function confirm(ScholarshipProgramme $programme, User $by): int
    {
        $preview = $this->preview($programme);
        $direct = ! \App\Support\AwardSettings::secondApproval();
        if ($preview['rows']->whereIn('outcome', ['selected', 'reserve'])->isEmpty()) {
            throw ValidationException::withMessages(['selection' => 'There are no candidates to select. Only applications that passed verification are ranked; continuing scholars are confirmed in their own section.']);
        }
        DB::transaction(function () use ($preview, $by, $direct) {
            foreach ($preview['rows'] as $row) {
                if ($row['outcome'] === 'awarded') {
                    continue;
                }
                $a = Application::find($row['application_id']);
                $a->forceFill(['score' => $row['score'], 'selection_rank' => $row['rank'], 'selection_reason' => $row['reason']])->save();
                if ($row['outcome'] === 'selected') {
                    $a->forceFill(['selected_by' => $by->id, 'selected_at' => now()])->save();
                    $a->transition('selected', 'Selected: '.$row['reason'], $by);
                    if ($direct) {
                        $a->forceFill(['awarded_by' => $by->id, 'awarded_at' => now()])->save();
                        $a->transition('awarded', 'Awarded on selection (second approval switched off)', $by);
                    }
                } else {
                    $a->transition('reserve', 'Not within the number of awards', $by);
                }
            }
        });
        Audit::log('selection.confirmed', $programme, $preview['summary'] + ['awarded_directly' => $direct]);

        return $preview['rows']->where('outcome', 'selected')->count();
    }

    /**
     * Existing scholars whose application passed verification (including their current result) continue their
     * scholarship: a senior officer confirms them and they are awarded for this session without ranking.
     */
    public function awardContinuing(ScholarshipProgramme $programme, array $ids, User $by): int
    {
        $apps = Application::where('scholarship_programme_id', $programme->id)->where('applicant_type', 'existing')
            ->whereIn('status', self::CONTINUING_READY)->whereIn('id', $ids)->get()
            ->filter(fn (Application $a) => \App\Support\ContinuingScholars::isContinuing($a));
        if ($apps->isEmpty()) {
            throw ValidationException::withMessages(['applications' => 'None of these students is waiting to be confirmed.']);
        }
        DB::transaction(function () use ($apps, $by) {
            foreach ($apps as $a) {
                $a->forceFill(['awarded_by' => $by->id, 'awarded_at' => now(), 'selection_reason' => 'Continuing scholar'])->save();
                $a->transition('awarded', 'Continuing scholar confirmed', $by);
            }
        });
        Audit::log('selection.continuing_awarded', $programme, ['count' => $apps->count()]);

        return $apps->count();
    }

    /** A different senior officer approves the selected list; those students are awarded. */
    public function approveAwards(ScholarshipProgramme $programme, User $by): int
    {
        $selected = Application::where('scholarship_programme_id', $programme->id)->where('status', 'selected')->get();
        if ($selected->isEmpty()) {
            throw ValidationException::withMessages(['selection' => 'There is no confirmed selection waiting for approval.']);
        }
        $own = $selected->contains(fn ($a) => $a->selected_by === $by->id);
        if ($own && ! $by->canApproveOwn()) {
            throw ValidationException::withMessages(['selection' => 'You confirmed this selection, so another senior officer must approve the awards.']);
        }
        DB::transaction(function () use ($selected, $by) {
            foreach ($selected as $a) {
                $a->forceFill(['awarded_by' => $by->id, 'awarded_at' => now()])->save();
                $a->transition('awarded', 'Award approved', $by);
            }
        });
        Audit::log('selection.awards_approved', $programme, ['count' => $selected->count()] + ($own ? ['self_approved' => true] : []));

        return $selected->count();
    }
}
