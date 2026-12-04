<?php

namespace App\Support;

use App\Models\Student;

/**
 * Parent/guardian consent for applicants under 18: the "Guardian consent" step (confirmed by SMS, or
 * attested by an officer at a centre) and the "Signed parent/guardian consent form" document.
 * The super admin switches both on or off together in Settings. Off by default.
 */
class ConsentSettings
{
    public const FORM_CODE = 'GUARDIAN_CONSENT_FORM';

    public static function required(): bool
    {
        $s = (array) Settings::get('guardian_consent', []);

        return (bool) ($s['required'] ?? false);
    }

    public static function save(bool $required): array
    {
        Settings::put('guardian_consent', ['required' => $required]);

        return self::settings();
    }

    /** @return array{required: bool, age: int} */
    public static function settings(): array
    {
        return ['required' => self::required(), 'age' => 18];
    }

    /** Whether this student must have a parent or guardian's consent before submitting. */
    public static function appliesTo(Student $s): bool
    {
        return self::required() && $s->age !== null && $s->age < 18;
    }
}
