<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Gap-free sequential references such as BSSB/2027/000001, safe under concurrency. */
class ReferenceGenerator
{
    public static function next(string $key): int
    {
        return DB::transaction(function () use ($key) {
            DB::table('reference_counters')->insertOrIgnore(['key' => $key, 'value' => 0]);
            $row = DB::table('reference_counters')->where('key', $key)->lockForUpdate()->first();
            $next = $row->value + 1;
            DB::table('reference_counters')->where('key', $key)->update(['value' => $next]);

            return $next;
        });
    }

    public static function application(int $year): string
    {
        $n = self::next("application:$year");

        return sprintf('%s/%d/%06d', config('bsguss.reference_prefix'), $year, $n);
    }
}
