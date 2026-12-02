<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A person's name: letters (any alphabet), spaces, hyphens, apostrophes and full stops. No digits or other symbols. */
class PersonName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match("/^\p{L}[\p{L}\p{M}\s'’.\-]*$/u", trim($value))) {
            $fail('The :attribute can only contain letters, spaces, hyphens (-) and apostrophes (\').');
        }
    }
}
