<?php

namespace App\Support;

/**
 * Whether students must come to the Disbursement desk in person (thumbprint, or a supervisor's check) before
 * they can be paid. On by default. When off, finance verifies payments on the round page, recorded as
 * "in-person verification not required". The super admin switches it in Settings.
 */
class DisbursementSettings
{
    public static function requirePresence(): bool
    {
        $s = (array) Settings::get('disbursement', []);

        return (bool) ($s['require_presence'] ?? true);
    }

    public static function save(bool $requirePresence): array
    {
        Settings::put('disbursement', ['require_presence' => $requirePresence]);

        return self::settings();
    }

    /** @return array{require_presence: bool} */
    public static function settings(): array
    {
        return ['require_presence' => self::requirePresence()];
    }
}
