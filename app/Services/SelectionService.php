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

    /** @return array{rules: array, rows: Collection, summary: array, by_lga: array} */
    public function preview(ScholarshipProgramme $programme): array
    {
        $rules = $programme->selectionRules();
        $apps = Application::where('scholarship_programme_id', $programme->id)
            ->whereIn('status', [...self::POOL, 'awarded'])
            ->with(['student:id,surname,first_name,other_names,gender,lga_id', 'student.lga:id,name', 'student.jambRecords:id,student_id,score',
                'student.ssceRecords:id,student_id,subjects', 'student.scholarshipAdmission.institution:id,name,acronym,category,state', 'student.scholarshipAdmission.course:id,name'])
            ->get();

        $ranked = $apps->map(function (Application $a) use ($rules) {
            $m = MeritScore::for($a->student, $rules);

            return ['app' => $a, 'merit' => $m];
        })->sortBy([fn ($x, $y) => $y['merit']['score'] <=> $x['merit']['score'], fn ($x, $y) => ($y['merit']['jamb'] ?? 0) <=> ($x['merit']['jamb'] ?? 0)])->values();

        // Already-awarded students keep their place and count against the totals.
        $awarded = $ranked->filter(fn ($r) => $r['app']->status === 'awarded');
        $open = $ranked->reject(fn ($r) => $r['app']->status === 'awarded')->values();
        $total = max(0, (int) $rules['total_awards'] - $awarded->count());

        $chosen = [];
        $reason = [];
        $lgas = Lga::orderBy('name')->get(['id', 'name']);
        $quota = match ($rules['lga_quota']) {
            'equal' => $lgas->mapWithKeys(fn ($l) => [$l->id => intdiv((int) $rules['total_awards'], max(1, $lgas->count()))])->all(),
            'custom' => collect($rules['lga_quota_custom'])->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])->all(),
            default => [],
        };
        // Quota places already used by awarded students.
        foreach ($awarded as $r) {
            $lid = $r['app']->student->lga_id;
            if (isset($quota[$lid])) {
                $quota[$lid] = max(0, $quota[$lid] - 1);
            }
        }
        // 1. Each LGA's best candidates up to its quota.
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
        // 2. Places left (an LGA with too few candidates, or no quota) go to the best remaining on merit.
        foreach ($open as $i => $r) {
            if (count($chosen) >= $total) {
                break;
            }
            if (! isset($chosen[$i])) {
                $chosen[$i] = true;
                $reason[$i] = 'Merit';
            }
        }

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
            ],
        ];
    }

    /** A supervisor confirms the preview: chosen applications become "selected", the rest go on the reserve list. */
    public function confirm(ScholarshipProgramme $programme, User $by): int
    {
        $preview = $this->preview($programme);
        DB::transaction(function () use ($preview, $by) {
            foreach ($preview['rows'] as $row) {
                if ($row['outcome'] === 'awarded') {
                    continue;
                }
                $a = Application::find($row['application_id']);
                $a->forceFill(['score' => $row['score'], 'selection_rank' => $row['rank'], 'selection_reason' => $row['reason']])->save();
                if ($row['outcome'] === 'selected') {
                    $a->forceFill(['selected_by' => $by->id, 'selected_at' => now()])->save();
                    $a->transition('selected', 'Selected: '.$row['reason'], $by);
                } else {
                    $a->transition('reserve', 'Not within the number of awards', $by);
                }
            }
        });
        Audit::log('selection.confirmed', $programme, $preview['summary']);

        return $preview['rows']->where('outcome', 'selected')->count();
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
