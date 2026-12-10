<?php

namespace App\Support;

/**
 * Optional parts of the system the super admin can switch on or off. The secondary school scheme is off: the
 * Board's scheme is for higher education only. Its pages and data are kept and come back if it is switched on.
 */
class Modules
{
    public static function secondary(): bool
    {
        return (bool) (((array) Settings::get('modules', []))['secondary'] ?? false);
    }

    public static function save(array $values): array
    {
        $cur = self::settings();
        Settings::put('modules', array_merge($cur, array_intersect_key($values, $cur)));

        return self::settings();
    }

    /** @return array{secondary: bool} */
    public static function settings(): array
    {
        return ['secondary' => self::secondary()];
    }
}
