<?php

namespace App\Support;

use App\Models\Application;

/**
 * Students already in school ("existing" applicants) are either continuing scholars — already on the
 * scholarship, confirmed for the session without competing — or applying for the first time and ranked on
 * their CGPA. The super admin switches on how continuing scholars are recognised:
 *   automatic     — on the imported register of scholars, or awarded in an earlier session;
 *   self_declared — the student says so and an officer confirms it.
 * Or the Board makes everyone compete (compete = on, e.g. when funds are short): no one is a continuing scholar,
 * so students already on the scholarship are ranked on their CGPA with first-time applicants already in school,
 * need the minimum CGPA to be eligible and take places like any new award.
 */
class ContinuingScholars
{
    public static function settings(): array
    {
        $s = (array) Settings::get('continuing_scholars', []);

        return ['automatic' => (bool) ($s['automatic'] ?? true), 'self_declared' => (bool) ($s['self_declared'] ?? true), 'compete' => (bool) ($s['compete'] ?? false)];
    }

    public static function save(bool $automatic, bool $selfDeclared, ?bool $compete = null): array
    {
        $compete ??= self::settings()['compete'];
        Settings::put('continuing_scholars', ['automatic' => $automatic, 'self_declared' => $selfDeclared, 'compete' => $compete]);

        return self::settings();
    }

    /** Everyone competes for places this session, including students already on the scholarship. */
    public static function everyoneCompetes(): bool
    {
        return self::settings()['compete'];
    }

    /** Students may say "I am already on the scholarship" for an officer to confirm. */
    public static function claimsOpen(): bool
    {
        $cfg = self::settings();

        return $cfg['self_declared'] && ! $cfg['compete'];
    }

    /** Recognised automatically: on the register of scholars, or awarded in an earlier session. */
    public static function automaticReason(Application $app): ?string
    {
        $s = $app->student;
        if (! $s) {
            return null;
        }
        if ($s->source === \App\Models\Student::SOURCE_LEGACY) {
            return 'On the register of scholars';
        }
        $session = $app->programme?->session;
        $earlier = $s->applications()->where('status', 'awarded')->where('id', '!=', $app->id)
            ->whereHas('programme', fn ($q) => $q->where('session', '!=', $session))->exists();

        return $earlier ? 'Awarded in an earlier session' : null;
    }

    /** Why this application is a continuing scholar's, or null when the student competes for a new award. */
    public static function reason(Application $app): ?string
    {
        $cfg = self::settings();
        if ($app->applicant_type !== 'existing' || $cfg['compete']) {
            return null;
        }
        if ($cfg['automatic'] && ($r = self::automaticReason($app))) {
            return $r;
        }
        if ($cfg['self_declared'] && $app->scholar_claim === 'confirmed') {
            return 'Confirmed by an officer';
        }

        return null;
    }

    public static function isContinuing(Application $app): bool
    {
        return self::reason($app) !== null;
    }

    /** The claim and how it stands, for the student and the case view. */
    public static function state(Application $app): array
    {
        $cfg = self::settings();

        return [
            'continuing' => self::isContinuing($app),
            'reason' => self::reason($app),
            'automatic_reason' => $cfg['automatic'] && ! $cfg['compete'] ? self::automaticReason($app) : null,
            'claim' => $app->scholar_claim,
            'can_declare' => self::claimsOpen() && $app->applicant_type === 'existing',
        ] + $cfg;
    }
}
