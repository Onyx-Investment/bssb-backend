<?php

namespace App\Support;

/**
 * Whether new awards need a second officer. On (default): a supervisor confirms the selection and a different
 * senior officer approves the awards (maker-checker). Off: confirming the selection awards the selected students
 * at once. Continuing scholars are confirmed on their own and are not affected. The super admin switches it in Settings.
 */
class AwardSettings
{
    public static function secondApproval(): bool
    {
        $s = (array) Settings::get('awards', []);

        return (bool) ($s['second_approval'] ?? true);
    }

    public static function save(bool $secondApproval): array
    {
        Settings::put('awards', ['second_approval' => $secondApproval]);

        return self::settings();
    }

    /** @return array{second_approval: bool} */
    public static function settings(): array
    {
        return ['second_approval' => self::secondApproval()];
    }
}
