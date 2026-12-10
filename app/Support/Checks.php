<?php

namespace App\Support;

use App\Models\Application;

/**
 * The verification checks an application needs. New students: identity, indigene, JAMB, SSCE, admission,
 * biometrics and bank. Students abroad have no JAMB. Existing (continuing) students have no JAMB or SSCE
 * check; their current result is checked instead.
 */
class Checks
{
    public static function labels(): array
    {
        return config('bsguss.checks') + ['result' => 'Current result'];
    }

    /** @return array<string, string> type => label */
    public static function for(Application $app): array
    {
        $all = self::labels();
        $existing = $app->applicant_type === 'existing';
        $abroad = (bool) $app->student?->studiesAbroad();
        $skip = $existing ? ['jamb', 'ssce'] : ['result'];
        if ($abroad) {
            $skip[] = 'jamb';
        }

        return array_diff_key($all, array_flip($skip));
    }

    public static function label(string $type): string
    {
        return self::labels()[$type] ?? $type;
    }
}
