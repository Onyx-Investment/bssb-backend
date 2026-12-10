<?php

namespace App\Support;

use App\Models\Institution;

/**
 * The grade a scholar must keep to go on being paid: a minimum CGPA for each kind of institution, on the grading
 * scale that kind usually uses. A result on another scale (a student abroad on 4.0, say) is compared in proportion:
 * 2.40 on 5.0 is the same standing as 1.92 on 4.0.
 */
class AcademicStanding
{
    public const KINDS = [
        'university' => 'Universities',
        'polytechnic' => 'Polytechnics',
        'college_of_education' => 'Colleges of education',
        'abroad' => 'Universities abroad',
    ];

    public const DEFAULTS = [
        'university' => ['min' => 2.40, 'scale' => 5.0],
        'polytechnic' => ['min' => 2.50, 'scale' => 4.0],
        'college_of_education' => ['min' => 2.40, 'scale' => 5.0],
        'abroad' => ['min' => 2.50, 'scale' => 4.0],
    ];

    /** @return array{required: bool, minimums: array<string, array{min: float, scale: float}>} */
    public static function settings(): array
    {
        $s = (array) Settings::get('academic_standing', []);
        $min = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v = (array) ($s['minimums'][$k] ?? []);
            $min[$k] = ['min' => (float) ($v['min'] ?? $d['min']), 'scale' => (float) ($v['scale'] ?? $d['scale'])];
        }

        return ['required' => (bool) ($s['required'] ?? true), 'minimums' => $min];
    }

    public static function save(bool $required, array $minimums): array
    {
        $cur = self::settings()['minimums'];
        foreach ($minimums as $k => $v) {
            if (isset($cur[$k])) {
                $cur[$k] = ['min' => round((float) $v['min'], 2), 'scale' => round((float) $v['scale'], 1)];
            }
        }
        Settings::put('academic_standing', ['required' => $required, 'minimums' => $cur]);

        return self::settings();
    }

    /** Whether continuing students must give a verified result each session before they are paid. */
    public static function required(): bool
    {
        return self::settings()['required'];
    }

    public static function kindOf(?Institution $i): string
    {
        if ($i?->country) {
            return 'abroad';
        }

        return array_key_exists($i?->category ?? '', self::DEFAULTS) ? $i->category : 'university';
    }

    /** The minimum for this institution, expressed on the scale the result uses. */
    public static function minimumOn(?Institution $i, float $scale): float
    {
        $m = self::settings()['minimums'][self::kindOf($i)];

        return round($m['min'] / $m['scale'] * $scale, 2);
    }

    public static function meets(?Institution $i, float $cgpa, float $scale): bool
    {
        return $cgpa + 0.0001 >= self::minimumOn($i, $scale);
    }
}
