<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Small key/value store for switches the Board changes from the admin portal. */
class Settings
{
    public static function get(string $key, mixed $default = null): mixed
    {
        return Cache::remember("setting.{$key}", 300, function () use ($key, $default) {
            $raw = DB::table('system_settings')->where('key', $key)->value('value');

            return $raw === null ? $default : json_decode($raw, true);
        });
    }

    public static function put(string $key, mixed $value): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value), 'updated_at' => now()]);
        Cache::forget("setting.{$key}");
    }

    public const CATEGORIES = [
        'university' => 'Universities',
        'polytechnic' => 'Polytechnics',
        'college_of_education' => 'Colleges of education',
    ];

    /** Institution categories the scheme currently covers. */
    public static function enabledCategories(): array
    {
        $on = self::get('institution_categories', []) + array_fill_keys(array_keys(self::CATEGORIES), true);

        return array_keys(array_filter($on));
    }
}
