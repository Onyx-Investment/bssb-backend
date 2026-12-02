<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A ward, community, school or occupation: must contain letters; digits allowed (e.g. "Ward 2"); no stray symbols. */
class PlaceName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $v = is_string($value) ? trim($value) : '';
        if ($v === '' || ! preg_match('/\p{L}/u', $v) || ! preg_match("/^[\p{L}\p{M}\d\s'’.,()\/&\-]+$/u", $v)) {
            $fail('The :attribute must be written in words; only letters, numbers, spaces and - \' . , ( ) / & are allowed.');
        }
    }
}
