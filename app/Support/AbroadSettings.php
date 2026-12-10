<?php

namespace App\Support;

/**
 * Studying abroad. The super admin chooses what students may pick when their university is outside Nigeria:
 *   off      — Nigerian institutions only;
 *   approved — only universities abroad the Board has approved (Settings → Institutions → Universities abroad);
 *   any      — any university on the world list.
 */
class AbroadSettings
{
    public const MODES = ['off', 'approved', 'any'];

    public static function mode(): string
    {
        $m = ((array) Settings::get('abroad', []))['mode'] ?? 'approved';

        return in_array($m, self::MODES, true) ? $m : 'approved';
    }

    public static function enabled(): bool
    {
        return self::mode() !== 'off';
    }

    public static function save(string $mode): array
    {
        Settings::put('abroad', ['mode' => $mode]);

        return self::settings();
    }

    public static function settings(): array
    {
        return [
            'mode' => self::mode(),
            'approved_count' => \App\Models\Institution::whereNotNull('country')->where('approved', true)->count(),
            'total_count' => \App\Models\Institution::whereNotNull('country')->count(),
        ];
    }

    /** Whether a student may choose this university abroad under the current setting. */
    public static function allows(\App\Models\Institution $i): bool
    {
        return match (self::mode()) {
            'any' => true,
            'approved' => $i->approved,
            default => false,
        };
    }
}
