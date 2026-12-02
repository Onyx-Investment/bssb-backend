<?php

namespace App\Services;

use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\ScholarshipProgramme;
use App\Models\SecondaryPupil;

/**
 * When an award ends. Payments are made for every session up to and including the final session, then stop.
 *
 * Tertiary: final session = entry session + course length - 1 (one year less for direct entry).
 *   Entry session: the admission session, or the session of the award when none was recorded.
 *   Course length: the course list, else a rule on the course name, else the kind of institution.
 * Secondary: SS3 is the last class, so final session = session of the recorded class + (SS3 - class).
 * An officer's setting (extension, repeated year, leaving early) takes the place of the worked-out session.
 */
class GraduationService
{
    /** Course-name rules for university courses typed in by hand: [pattern, years]. First match wins. */
    public const NAME_RULES = [
        ['/medicine|surgery|mbbs|dentist|dental|veterinary|optometry/i', 6],
        ['/pharmac|engineering|architect|\blaw\b|nursing|agricultur|medical lab|physiotherap|radiograph|anatom|physiolog|estate management|quantity survey|urban.*planning/i', 5],
    ];

    /** Course length when nothing else is known, by kind of institution. */
    public const CATEGORY_YEARS = ['university' => 4, 'polytechnic' => 2, 'college_of_education' => 3];

    public static function start(?string $session): ?int
    {
        return $session && preg_match('/^(\d{4})\/\d{4}$/', $session, $m) ? (int) $m[1] : null;
    }

    public static function name(int $start): string
    {
        return $start.'/'.($start + 1);
    }

    /** The current session of a scheme (its active programme). */
    public static function currentSession(string $level): ?string
    {
        return ScholarshipProgramme::active($level)?->session;
    }

    /** Course length in years and how it was found. */
    public static function courseYears(?AdmissionRecord $a): array
    {
        if ($a?->course?->duration_years) {
            return [(int) $a->course->duration_years, 'course list'];
        }
        $cat = $a?->institution?->category;
        $name = trim(($a?->course?->name ?? '').' '.($a?->department ?? ''));
        // Longer degree courses are a university matter; at a polytechnic or college the usual length applies.
        if (in_array($cat, ['university', null], true)) {
            foreach (self::NAME_RULES as [$re, $years]) {
                if ($name !== '' && preg_match($re, $name)) {
                    return [$years, 'course name'];
                }
            }
        }

        return [self::CATEGORY_YEARS[$cat] ?? 4, $cat ? 'kind of institution' : 'standard length'];
    }

    /**
     * @return array{final_session: ?string, final_start: ?int, source: string, basis: string, years: ?int, entry_session: ?string, entry_type: ?string, note: ?string}
     */
    public static function forApplication(Application $app): array
    {
        $app->loadMissing(['student.scholarshipAdmission.course:id,name,duration_years', 'student.scholarshipAdmission.institution:id,category', 'programme:id,session']);
        $a = $app->student?->scholarshipAdmission;
        $entry = self::start($a?->admission_session) ? $a->admission_session : $app->programme?->session;
        $entryType = $a?->admission_type ?? 'UTME';
        [$years, $how] = self::courseYears($a);
        $length = max(1, $years - ($entryType === 'DE' ? 1 : 0));
        $calc = self::start($entry) !== null ? self::start($entry) + $length - 1 : null;
        $basis = $calc === null ? 'No admission session recorded'
            : sprintf('%d-year course (%s)%s, from %s%s', $years, $how, $entryType === 'DE' ? ', direct entry' : '', $entry, self::start($a?->admission_session) ? '' : ' (session of the award)');

        if ($app->final_session) {
            return ['final_session' => $app->final_session, 'final_start' => self::start($app->final_session), 'source' => 'set', 'basis' => 'Set by an officer'.($calc !== null ? '; worked out: '.self::name($calc) : ''),
                'years' => $years, 'entry_session' => $entry, 'entry_type' => $entryType, 'note' => $app->final_session_note, 'calculated' => $calc !== null ? self::name($calc) : null];
        }

        return ['final_session' => $calc !== null ? self::name($calc) : null, 'final_start' => $calc, 'source' => $calc !== null ? 'calculated' : 'unknown', 'basis' => $basis,
            'years' => $years, 'entry_session' => $entry, 'entry_type' => $entryType, 'note' => null, 'calculated' => $calc !== null ? self::name($calc) : null];
    }

    /** Class index 1 (JSS1) to 6 (SS3). */
    public static function classIndex(?string $class): ?int
    {
        $i = array_search($class, SecondaryPupil::CLASSES, true);

        return $i === false ? null : $i + 1;
    }

    /** The class a secondary student should be in during a session (null after SS3). */
    public static function classIn(SecondaryPupil $p, ?string $session): ?string
    {
        $from = self::start($p->class_session ?? $p->programme?->session);
        $idx = self::classIndex($p->class_level);
        $at = self::start($session);
        if ($from === null || $idx === null || $at === null) {
            return $p->class_level;
        }
        $now = $idx + ($at - $from);

        return $now >= 1 && $now <= 6 ? SecondaryPupil::CLASSES[$now - 1] : null;
    }

    public static function forPupil(SecondaryPupil $p): array
    {
        $p->loadMissing('programme:id,session');
        $from = $p->class_session ?? $p->programme?->session;
        $idx = self::classIndex($p->class_level);
        $calc = self::start($from) !== null && $idx !== null ? self::start($from) + (6 - $idx) : null;
        $basis = $calc === null ? 'Class or session not recorded' : sprintf('%s in %s; SS3 is the last class', $p->class_level, $from);

        if ($p->final_session) {
            return ['final_session' => $p->final_session, 'final_start' => self::start($p->final_session), 'source' => 'set', 'basis' => 'Set by an officer'.($calc !== null ? '; worked out: '.self::name($calc) : ''),
                'years' => null, 'entry_session' => $from, 'entry_type' => $p->class_level, 'note' => $p->final_session_note, 'calculated' => $calc !== null ? self::name($calc) : null];
        }

        return ['final_session' => $calc !== null ? self::name($calc) : null, 'final_start' => $calc, 'source' => $calc !== null ? 'calculated' : 'unknown', 'basis' => $basis,
            'years' => null, 'entry_session' => $from, 'entry_type' => $p->class_level, 'note' => null, 'calculated' => $calc !== null ? self::name($calc) : null];
    }

    /** stopped (past the final session) | final (this is the last session paid) | next (the next session is the last) | continuing | unknown */
    public static function standing(?int $finalStart, ?string $session): string
    {
        $now = self::start($session);
        if ($finalStart === null || $now === null) {
            return 'unknown';
        }

        return match (true) {
            $finalStart < $now => 'stopped',
            $finalStart === $now => 'final',
            $finalStart === $now + 1 => 'next',
            default => 'continuing',
        };
    }

    /** Whether a round in this session may still pay the award. Unknown final sessions are paid (and listed for checking). */
    public static function payableIn(?int $finalStart, ?string $roundSession): bool
    {
        $now = self::start($roundSession);

        return $finalStart === null || $now === null || $finalStart >= $now;
    }
}
