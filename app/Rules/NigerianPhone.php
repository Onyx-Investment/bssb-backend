<?php

namespace App\Rules;

use App\Support\Normalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A Nigerian mobile number: 080…, 081…, 070…, 090…, 091… (11 digits) or +234… */
class NigerianPhone implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = is_string($value) ? trim($value) : '';
        if (! preg_match('/^\+?[\d\s\-]+$/', $raw) || ! Normalizer::phone($raw)) {
            $fail('Enter a Nigerian mobile number of 11 digits, for example 08031234567.');
        }
    }
}
