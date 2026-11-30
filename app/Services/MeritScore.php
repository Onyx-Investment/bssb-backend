<?php

namespace App\Services;

use App\Models\Student;

/**
 * Ranks applicants by their submitted results, out of 100:
 *  - JAMB UTME score, out of 400, counts for 60 points;
 *  - best five SSCE grades (English and Mathematics always counted if present), A1 = 6 … C6 = 1, counts for 40 points.
 * The weights are deliberately simple so the ranking can be explained to anyone who asks.
 */
class MeritScore
{
    public const JAMB_WEIGHT = 60;

    public const SSCE_WEIGHT = 40;

    public const GRADE_POINTS = ['A1' => 6, 'B2' => 5, 'B3' => 4, 'C4' => 3, 'C5' => 2, 'C6' => 1];

    /** @return array{score: float, jamb: int|null, jamb_points: float, ssce_points: float, best_five: array<string, string>} */
    public static function for(Student $s): array
    {
        $jamb = $s->jambRecords->max('score');
        $jambPoints = $jamb ? min(400, (int) $jamb) / 400 * self::JAMB_WEIGHT : 0;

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
        $sscePoints = $ssce / 30 * self::SSCE_WEIGHT;

        return [
            'score' => round($jambPoints + $sscePoints, 2),
            'jamb' => $jamb ? (int) $jamb : null,
            'jamb_points' => round($jambPoints, 2),
            'ssce_points' => round($sscePoints, 2),
            'best_five' => $five,
        ];
    }
}
