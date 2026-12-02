<?php

namespace App\Services\Banking;

/** Compares the account name the bank returns with the owner's names. */
class NameMatch
{
    /**
     * matched: surname and at least one other name appear; partial: only one name appears; mismatch: none.
     *
     * @param  array<int, ?string>  $names  surname first
     */
    public static function check(string $accountName, array $names): string
    {
        $tokens = self::tokens($accountName);
        $names = array_values(array_filter(array_map(fn ($n) => self::tokens((string) $n), $names)));
        if (! $names) {
            return 'mismatch';
        }
        $hit = fn (array $parts) => (bool) array_intersect($parts, $tokens);
        $surname = $hit($names[0]);
        $others = collect(array_slice($names, 1))->filter($hit)->count();
        if ($surname && $others > 0) {
            return 'matched';
        }

        return ($surname || $others > 0) ? 'partial' : 'mismatch';
    }

    private static function tokens(string $s): array
    {
        $s = mb_strtoupper(preg_replace('/[^\p{L}\s]/u', ' ', $s));

        return array_values(array_filter(preg_split('/\s+/', $s), fn ($t) => mb_strlen($t) > 1));
    }
}
