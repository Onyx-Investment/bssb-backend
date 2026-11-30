<?php

namespace App\Support;

use App\Models\Lga;
use App\Models\LgaAlias;
use App\Models\Ward;
use Carbon\Carbon;
use Throwable;

/** Cleans values coming from legacy files and forms into one consistent shape. */
class Normalizer
{
    private static ?array $lgaIndex = null;
    private static array $wardIndex = [];

    public static function name(?string $v): ?string
    {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : mb_strtoupper($v);
    }

    /** Splits "SURNAME Firstname Other" into parts. Surname is taken as the first word. */
    public static function splitFullName(?string $full): array
    {
        $parts = array_values(array_filter(explode(' ', (string) self::name(str_replace(',', ' ', (string) $full)))));

        return [
            'surname' => $parts[0] ?? null,
            'first_name' => $parts[1] ?? null,
            'other_names' => count($parts) > 2 ? implode(' ', array_slice($parts, 2)) : null,
        ];
    }

    /** Returns phone in +234XXXXXXXXXX form, or null if it is not a valid Nigerian mobile number. */
    public static function phone(?string $v): ?string
    {
        $d = preg_replace('/\D/', '', (string) $v);
        if ($d === '') {
            return null;
        }
        if (str_starts_with($d, '234') && strlen($d) === 13) {
            $d = substr($d, 3);
        } elseif (str_starts_with($d, '0') && strlen($d) === 11) {
            $d = substr($d, 1);
        }
        if (strlen($d) !== 10 || ! in_array($d[0], ['7', '8', '9'], true)) {
            return null;
        }

        return '+234'.$d;
    }

    public static function date(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return Carbon::instance($v)->toDateString();
        }
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        // Excel serial date
        if (is_numeric($v) && (float) $v > 10000 && (float) $v < 80000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $v)->toDateString();
        }
        $v = str_replace(['.', ' '], ['/', '/'], $v);
        // Day-first formats come first: Nigerian records write 03/04/2008 for 3 April 2008.
        foreach (['d/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'Y-m-d', 'Y/m/d', 'd/m/y', 'j/n/y', 'd-M-Y', 'j-M-Y', 'd/M/Y', 'd-M-y'] as $fmt) {
            try {
                $c = Carbon::createFromFormat('!'.$fmt, $v);
                if ($c && strcasecmp($c->format($fmt), $v) === 0) {
                    return $c->toDateString();
                }
            } catch (Throwable) {
            }
        }
        try {
            return Carbon::parse($v)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    public static function gender(?string $v): ?string
    {
        $v = strtoupper(trim((string) $v));

        return match (true) {
            in_array($v, ['M', 'MALE', 'BOY'], true) => 'male',
            in_array($v, ['F', 'FEMALE', 'GIRL'], true) => 'female',
            default => null,
        };
    }

    public static function key(?string $v): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $v));
    }

    /** Matches an LGA name or alias ("T/Balewa", "Itas-Gadau") to an LGA id. */
    public static function lgaId(?string $v): ?int
    {
        if (self::$lgaIndex === null) {
            self::$lgaIndex = [];
            foreach (Lga::all() as $l) {
                self::$lgaIndex[self::key($l->name)] = $l->id;
                self::$lgaIndex[self::key($l->code)] = $l->id;
            }
            foreach (LgaAlias::all() as $a) {
                self::$lgaIndex[self::key($a->alias)] = $a->lga_id;
            }
        }
        $k = self::key(preg_replace('/\bL\.?G\.?A\.?\b|LOCAL GOVERNMENT( AREA)?/i', '', (string) $v));
        if ($k === '') {
            return null;
        }
        if (isset(self::$lgaIndex[$k])) {
            return self::$lgaIndex[$k];
        }
        // Closest name within a small edit distance (typos such as "Katugum").
        $best = null;
        $bestDist = 3;
        foreach (self::$lgaIndex as $name => $id) {
            $d = levenshtein($k, $name);
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $id;
            }
        }

        return $best;
    }

    public static function wardId(?int $lgaId, ?string $v): ?int
    {
        if (! $lgaId || ! $v) {
            return null;
        }
        if (! isset(self::$wardIndex[$lgaId])) {
            self::$wardIndex[$lgaId] = Ward::where('lga_id', $lgaId)->pluck('id', 'name')
                ->mapWithKeys(fn ($id, $name) => [self::key($name) => $id])->all();
        }

        return self::$wardIndex[$lgaId][self::key($v)] ?? null;
    }

    public static function examNumber(?string $v): ?string
    {
        $v = strtoupper(preg_replace('/\s+/', '', (string) $v));

        return $v === '' ? null : $v;
    }

    public static function resetCaches(): void
    {
        self::$lgaIndex = null;
        self::$wardIndex = [];
    }
}
