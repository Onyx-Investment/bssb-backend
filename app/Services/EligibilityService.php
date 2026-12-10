<?php

namespace App\Services;

use App\Models\Application;

/**
 * Evaluates a programme's eligibility rules (stored as JSON on the programme) once every
 * verification check has passed. This is a screening aid; officers still make the decision.
 */
class EligibilityService
{
    public const CREDIT_GRADES = ['A1', 'B2', 'B3', 'C4', 'C5', 'C6'];

    public static function defaultRules(): array
    {
        return [
            'state_of_origin' => 'Bauchi',
            'min_age' => (int) config('bsguss.min_applicant_age', 15),
            'max_age' => 30,
            'min_jamb_score' => null,
            'require_admission' => true,
            'accepted_ssce_bodies' => ['WAEC', 'NECO', 'NABTEB'],
            'ssce_min_credits' => 5,
            'ssce_required_subjects' => ['ENGLISH LANGUAGE', 'MATHEMATICS'],
            'max_ssce_sittings' => 2,
            'institution_types' => ['federal', 'state', 'private'],
            'require_biometrics' => true,
        ];
    }

    /** @return array{passed: bool, failed: string[], evaluated_at: string} */
    public function evaluate(Application $app): array
    {
        $rules = array_merge(self::defaultRules(), $app->programme->eligibility_rules ?? []);
        $s = $app->student->loadMissing(['jambRecords', 'ssceRecords', 'scholarshipAdmission.institution', 'enrolment']);
        $failed = [];

        if (strcasecmp((string) $s->state_of_origin, $rules['state_of_origin']) !== 0) {
            $failed[] = "State of origin is not {$rules['state_of_origin']}";
        }
        if (($rules['min_age'] ?? null) && $s->age !== null && $s->age < $rules['min_age']) {
            $failed[] = "Younger than {$rules['min_age']}";
        }
        // Already in school and applying for the first time: their CGPA must meet the minimum (continuing scholars
        // below it are decided on by a supervisor instead).
        if ($app->applicant_type === 'existing' && ! \App\Support\ContinuingScholars::isContinuing($app)) {
            $res = \App\Models\AcademicResult::where('student_id', $s->id)->where('for_session', $app->programme->session)->where('status', 'verified')->first();
            if ($res && ! $res->meets_minimum) {
                $failed[] = 'CGPA '.number_format((float) $res->cgpa, 2).' is below the minimum of '.number_format((float) $res->minimum, 2);
            }
        }
        if (! ($app->applicant_type === 'existing') && $rules['max_age'] && $s->age !== null && $s->age > $rules['max_age']) {
            $failed[] = "Older than {$rules['max_age']}";
        }
        $existing = $app->applicant_type === 'existing';
        $abroad = $s->studiesAbroad();
        $checks = $app->checks->keyBy('type');
        foreach (\App\Support\Checks::for($app) as $type => $label) {
            if ($type === 'biometrics' && ! $rules['require_biometrics']) {
                continue;
            }
            if (($checks[$type]->status ?? null) !== 'verified') {
                $failed[] = $label.' check is not verified';
            }
        }

        // Existing (continuing) students were admitted years ago: no JAMB or SSCE rules. Students abroad: no JAMB.
        $jamb = $s->jambRecords->sortByDesc('score')->first();
        if ($existing || $abroad) {
            // not applicable
        } elseif (! $jamb) {
            $failed[] = 'No JAMB record';
        } elseif ($rules['min_jamb_score'] && (int) $jamb->score < $rules['min_jamb_score']) {
            $failed[] = "JAMB score below {$rules['min_jamb_score']}";
        }

        $sittings = $s->ssceRecords->filter(fn ($r) => in_array($r->exam_body, $rules['accepted_ssce_bodies'], true));
        if ($existing) {
            // not applicable
        } elseif ($sittings->isEmpty()) {
            $failed[] = 'No accepted SSCE result';
        } else {
            if ($sittings->count() > $rules['max_ssce_sittings']) {
                $failed[] = "More than {$rules['max_ssce_sittings']} SSCE sittings";
            }
            $credits = [];
            foreach ($sittings as $r) {
                foreach ($r->subjects ?? [] as $sub) {
                    if (in_array(strtoupper($sub['grade'] ?? ''), self::CREDIT_GRADES, true)) {
                        $credits[strtoupper(trim($sub['subject']))] = true;
                    }
                }
            }
            if (count($credits) < $rules['ssce_min_credits']) {
                $failed[] = "Fewer than {$rules['ssce_min_credits']} SSCE credits";
            }
            foreach ($rules['ssce_required_subjects'] as $req) {
                if (! isset($credits[strtoupper($req)])) {
                    $failed[] = "No credit in {$req}";
                }
            }
        }

        $adm = $s->scholarshipAdmission;
        if ($rules['require_admission']) {
            if (! $adm || ! $adm->institution) {
                $failed[] = 'No admission record';
            } elseif ($adm->institution->country) {
                if (! \App\Support\AbroadSettings::allows($adm->institution)) {
                    $failed[] = \App\Support\AbroadSettings::enabled() ? 'University abroad is not on the approved list' : 'Universities abroad are not covered by the scholarship';
                }
            } else {
                if (! $adm->institution->approved) {
                    $failed[] = 'Institution is not on the approved list';
                }
                if (! in_array($adm->institution->type, $rules['institution_types'], true)) {
                    $failed[] = 'Institution type not eligible';
                }
                if (! in_array($adm->institution->category, \App\Support\Settings::enabledCategories(), true)) {
                    $failed[] = \App\Support\Settings::CATEGORIES[$adm->institution->category].' are not covered by the scholarship';
                }
            }
        }

        return ['passed' => ! $failed, 'failed' => $failed, 'evaluated_at' => now()->toIso8601String()];
    }
}
