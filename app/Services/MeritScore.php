<?php

namespace App\Services;

use App\Models\Student;

/**
 * Ranks applicants by their submitted results. Weights come from the programme's selection rules
 * (default: JAMB score out of 400 counts for 60 points, best five SSCE grades for 40):
 *  - best five SSCE grades always count English and Mathematics if present; A1 = 6 … C6 = 1;
 *  - priority groups the Board switches on (female students, priority courses, an institution in Bauchi State) add points.
 * The rules are deliberately simple so the ranking can be explained to anyone who asks.
 */
class MeritScore
{
    public const JAMB_WEIGHT = 60;

    public const SSCE_WEIGHT = 40;

    public const GRADE_POINTS = ['A1' => 6, 'B2' => 5, 'B3' => 4, 'C4' => 3, 'C5' => 2, 'C6' => 1];

    /** @return array{score: float, jamb: int|null, jamb_points: float, ssce_points: float, bonus_points: float, bonus: array<string, float>, best_five: array<string, string>} */
    public static function for(Student $s, ?array $rules = null, ?\App\Models\AcademicResult $cgpa = null): array
    {
        $jw = (float) ($rules['jamb_weight'] ?? self::JAMB_WEIGHT);
        $sw = (float) ($rules['ssce_weight'] ?? self::SSCE_WEIGHT);
        // Students already in school are ranked on their CGPA instead: CGPA / scale × (JAMB + SSCE weights),
        // so a 4.50 of 5.0 scores the same 90% share a fresh student would get from their exams.
        $cgpaPoints = $cgpa && (float) $cgpa->scale > 0 ? min(1, (float) $cgpa->cgpa / (float) $cgpa->scale) * ($jw + $sw) : null;
        $jamb = $cgpaPoints === null ? $s->jambRecords->max('score') : null;
        $jambPoints = $jamb ? min(400, (int) $jamb) / 400 * $jw : 0;

        // Best grade per subject across sittings.
        $best = [];
        foreach ($s->ssceRecords as $sitting) {
            foreach ($sitting->subjects ?? [] as $sub) {
                $name = mb_strtoupper(trim($sub['subject'] ?? ''));
                $pts = self::GRADE_POINTS[strtoupper($sub['grade'] ?? '')] ?? 0;
                if ($name && $pts > 0 && $pts > (self::GRADE_POINTS[$best[$name] ?? ''] ?? 0)) {
                    $best[$name] = strtoupper($sub['grade']);
                }
            }
        }
        $core = array_intersect_key($best, array_flip(['ENGLISH LANGUAGE', 'MATHEMATICS']));
        $rest = array_diff_key($best, $core);
        uasort($rest, fn ($a, $b) => self::GRADE_POINTS[$b] <=> self::GRADE_POINTS[$a]);
        $five = $core + array_slice($rest, 0, 5 - count($core), true);
        $ssce = array_sum(array_map(fn ($g) => self::GRADE_POINTS[$g], $five));
        $sscePoints = $ssce / 30 * $sw;
        // Students abroad sit no JAMB: their SSCE counts for the JAMB share as well, so they are not ranked at zero for it.
        if (! $jamb && $s->scholarshipAdmission?->institution?->country) {
            $sscePoints = $ssce / 30 * ($sw + $jw);
        }
        if ($cgpaPoints !== null) {
            $sscePoints = 0;
        }

        $bonus = [];
        $p = $rules['priorities'] ?? [];
        if (($p['female']['enabled'] ?? false) && $s->gender === 'female') {
            $bonus['Female student'] = (float) $p['female']['points'];
        }
        $adm = $s->scholarshipAdmission;
        $course = mb_strtoupper(trim($adm?->course?->name ?? $adm?->department ?? ''));
        if (($p['courses']['enabled'] ?? false) && $course !== '') {
            foreach ($p['courses']['list'] ?? [] as $c) {
                if (mb_strtoupper(trim($c)) === $course) {
                    $bonus['Priority course'] = (float) $p['courses']['points'];
                    break;
                }
            }
        }
        if (($p['bauchi_institution']['enabled'] ?? false) && strcasecmp((string) $adm?->institution?->state, 'Bauchi') === 0) {
            $bonus['Institution in Bauchi State'] = (float) $p['bauchi_institution']['points'];
        }
        $bonusPoints = array_sum($bonus);

        return [
            'score' => round($jambPoints + $sscePoints + ($cgpaPoints ?? 0) + $bonusPoints, 2),
            'basis' => $cgpaPoints !== null ? 'cgpa' : 'exams',
            'cgpa' => $cgpa ? (float) $cgpa->cgpa : null,
            'cgpa_scale' => $cgpa ? (float) $cgpa->scale : null,
            'cgpa_points' => $cgpaPoints !== null ? round($cgpaPoints, 2) : null,
            'jamb' => $jamb ? (int) $jamb : null,
            'jamb_points' => round($jambPoints, 2),
            'ssce_points' => round($sscePoints, 2),
            'bonus_points' => round($bonusPoints, 2),
            'bonus' => $bonus,
            'best_five' => $five,
            'ssce_raw' => $ssce,
            'jamb_weight' => $jw,
            'ssce_weight' => $sw,
        ];
    }
}
