<?php

namespace App\Support;

/**
 * The software's name, as the Board sets it in Settings → Software name.
 * Both portals, SMS messages and bank narrations read it from here.
 */
class Branding
{
    public const DEFAULTS = [
        'name' => 'Bauchi State Government Tertiary Scholarship Scheme',
        'short_name' => 'Tertiary Scholarship Scheme',
        'abbreviation' => 'BSGUSS',
        'organisation' => 'Bauchi State Scholarship Board',
    ];

    public static function all(): array
    {
        $saved = array_filter((array) Settings::get('branding', []), fn ($v) => is_string($v) && trim($v) !== '');

        return array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
    }

    public static function get(string $key): string
    {
        return self::all()[$key] ?? self::DEFAULTS[$key];
    }

    public static function save(array $values): array
    {
        Settings::put('branding', array_intersect_key(array_map('trim', $values), self::DEFAULTS));

        return self::all();
    }
}
