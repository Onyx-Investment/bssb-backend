<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** WAEC, NECO or NABTEB examination number: 7 to 20 letters and digits (a / is allowed), with at least six digits. */
class ExamNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $v = strtoupper(preg_replace('/\s+/', '', (string) $value));
        if (! preg_match('/^[A-Z0-9\/]{7,20}$/', $v) || preg_match_all('/\d/', $v) < 6) {
            $fail('Enter the examination number as printed on the result (letters and digits only, at least six digits).');
        }
    }
}
