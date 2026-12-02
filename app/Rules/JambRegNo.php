<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** JAMB registration number: 8 to 12 digits followed by two letters, e.g. 202512345678AB. */
class JambRegNo implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $v = strtoupper(preg_replace('/\s+/', '', (string) $value));
        if (! preg_match('/^\d{8,12}[A-Z]{2}$/', $v)) {
            $fail('A JAMB registration number is 8 to 12 digits followed by two letters, for example 202512345678AB.');
        }
    }
}
