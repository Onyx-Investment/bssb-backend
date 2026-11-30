<?php

namespace App\Support;

/** Keyed hash for fields that are stored encrypted but must still be searchable (NIN). */
class Hasher
{
    public static function make(string $value): string
    {
        $key = (string) config('bsguss.hash_key');

        return hash_hmac('sha256', $value, $key);
    }
}
