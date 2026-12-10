<?php

namespace App\Services;

use App\Models\Application;
use App\Models\DocumentType;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Models\User;
use App\Models\VerificationCheck;
use App\Support\Audit;
use App\Support\ConsentSettings;
use App\Support\ReferenceGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApplicationService
{
    public function __construct(private DuplicateService $duplicates, private EligibilityService $eligibility) {}

    public static function activeProgramme(): ScholarshipProgramme
    {
        $p = ScholarshipProgramme::active('tertiary');
        if (! $p) {
            throw ValidationException::withMessages(['programme' => 'No scholarship programme is open at the moment.']);
        }

        return $p;
    }

    /** The student's application for the open programme, created on first use. $officer marks an assisted application. */
    public function draftFor(Student $student, ?User $officer = null): Application
    {
        $programme = self::activeProgramme();
        $app = Application::firstOrCreate(
            ['student_id' => $student->id, 'scholarship_programme_id' => $programme->id],
            [
                'reference' => ReferenceGenerator::application($programme->year),
                'status' => 'draft',
                'completed_steps' => [],
                'channel' => $officer ? 'assisted' : 'online',
                'assisted_by' => $officer?->id,
            ]
        );
        if ($officer && ! $app->assisted_by && $app->isEditable()) {
            $app->update(['channel' => 'assisted', 'assisted_by' => $officer->id]);
        }

        return $app;
    }

    /** Document types that apply to this student (some only apply under 18, etc.). */
    public function documentTypesFor(Student $student, ScholarshipProgramme $programme, ?Application $app = null): Collection
    {
        $app ??= Application::where('student_id', $student->id)->where('scholarship_programme_id', $programme->id)->first();
        $applicant = $app?->applicant_type ?? 'new';
        $abroad = $student->studiesAbroad();

        return DocumentType::where('active', true)
            ->where(fn ($q) => $q->whereNull('scholarship_programme_id')->orWhere('scholarship_programme_id', $programme->id))
            ->orderBy('sort_order')->get()
            ->filter(function (DocumentType $t) use ($student, $applicant, $abroad) {
                // The consent form is only asked for while guardian consent is switched on (Settings).
                if ($t->code === ConsentSettings::FORM_CODE && ! ConsentSettings::required()) {
                    return false;
                }
                $c = $t->condition ?? [];
                // New or existing (continuing) students only; some papers (JAMB) do not apply to students abroad.
                if (isset($c['applicant']) && $c['applicant'] !== $applicant) {
                    return false;
                }
                if (array_key_exists('abroad', $c) && (bool) $c['abroad'] !== $abroad) {
                    return false;
                }
                if (isset($c['under_age'])) {
                    return $student->age !== null && $student->age < $c['under_age'];
                }

                return true;
            })->values();
    }

    /** Returns a list of what is still missing before the application can be submitted. */
    public function missing(Application $app): array
    {
        $s = $app->student->loadMissing(['jambRecords', 'ssceRecords', 'scholarshipAdmission.institution', 'guardians']);
        $missing = [];
        $existing = $app->applicant_type === 'existing';
        $abroad = $s->studiesAbroad();
        $labels = ['surname' => 'Surname', 'first_name' => 'First name', 'date_of_birth' => 'Date of birth', 'gender' => 'Gender', 'phone' => 'Phone number', 'lga_id' => 'LGA of origin', 'community' => 'Community or town', 'residential_address' => 'Residential address'];
        foreach ($labels as $f => $label) {
            if (empty($s->{$f})) {
                $missing[] = ['step' => 'personal', 'item' => $label];
            }
        }
        if (! $s->ward_id && ! $s->ward_name) {
            $missing[] = ['step' => 'personal', 'item' => 'Ward'];
        }
        if ($s->guardians->isEmpty()) {
            $missing[] = ['step' => 'personal', 'item' => 'Parent or guardian'];
        }
        // Existing (continuing) students: no JAMB or SSCE; their current result instead. Students abroad: no JAMB.
        if (! $existing && ! $abroad) {
            if ($s->jambRecords->isEmpty()) {
                $missing[] = ['step' => 'academic', 'item' => 'JAMB details'];
            } elseif (! $s->jambRecords->first()->first_choice_institution_id) {
                $missing[] = ['step' => 'academic', 'item' => 'JAMB first choice institution'];
            }
        }
        if (! $existing && ($s->ssceRecords->isEmpty() || $s->ssceRecords->every(fn ($r) => empty($r->subjects)))) {
            $missing[] = ['step' => 'academic', 'item' => 'SSCE result with subjects'];
        }
        $adm = $s->scholarshipAdmission;
        if (! $adm || ! $adm->institution_id || (! $adm->course_id && ! $adm->department)) {
            $missing[] = ['step' => 'admission', 'item' => $existing ? 'Institution and course' : 'Admission institution and course'];
        }
        if ($existing && ! $adm?->school_id_number) {
            $missing[] = ['step' => 'admission', 'item' => 'School ID (matriculation) number'];
        }
        if ($existing && ! \App\Models\AcademicResult::where('student_id', $s->id)->where('for_session', $app->programme->session)->whereIn('status', ['submitted', 'verified'])->exists()) {
            $missing[] = ['step' => 'result', 'item' => 'Current result (CGPA)'];
        }
        $uploaded = $s->documents()->pluck('document_type_id')->all();
        foreach ($this->documentTypesFor($s, $app->programme, $app) as $t) {
            if ($t->required && ! in_array($t->id, $uploaded)) {
                $missing[] = ['step' => 'documents', 'item' => $t->name];
            }
        }
        // No live photo here: the biometric officer takes it with a webcam at screening, with the fingerprints.
        if (ConsentSettings::appliesTo($s) && ! $s->consents()->whereNotNull('otp_verified_at')->exists()) {
            $missing[] = ['step' => 'consent', 'item' => 'Guardian consent'];
        }

        return $missing;
    }

    public function submit(Application $app, array $declarations): Application
    {
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['status' => 'This application has already been submitted.']);
        }
        $programme = $app->programme;
        if ($programme->closes_at && $programme->closes_at->isPast() && $app->status === 'draft') {
            throw ValidationException::withMessages(['status' => 'The application window has closed.']);
        }
        if ($missing = $this->missing($app)) {
            throw ValidationException::withMessages(['missing' => collect($missing)->pluck('item')->implode(', ').' still missing']);
        }

        DB::transaction(function () use ($app, $declarations) {
            $resubmission = $app->status === 'needs_correction';
            $app->declarations = $declarations + ['accepted_at' => now()->toIso8601String(), 'ip' => request()->ip()];
            $app->submitted_at ??= now();
            $app->save();

            if ($resubmission) {
                $app->checks()->where('status', 'needs_correction')->update(['status' => 'pending', 'reason' => null, 'decided_at' => null]);
                $app->transition('under_verification', 'Resubmitted after corrections');
            } else {
                foreach (array_keys(\App\Support\Checks::for($app)) as $type) {
                    VerificationCheck::firstOrCreate(['application_id' => $app->id, 'type' => $type]);
                }
                $app->transition('submitted');
                $app->transition('under_verification', 'Queued for verification');
                $this->assign($app);
            }
            $app->student->update(['record_status' => 'submitted']);
        });

        $this->duplicates->scan($app->student->fresh(['jambRecords', 'ssceRecords']));
        Audit::log('application.submitted', $app);

        return $app->fresh();
    }

    /** Round-robin to the verification officer in the student's LGA with the fewest open cases. */
    public function assign(Application $app): void
    {
        $lgaId = $app->student->lga_id;
        $officer = User::role('verification_officer')->where('is_active', true)
            ->whereHas('scopes', fn ($q) => $q->where('lga_id', $lgaId))
            ->get()
            ->sortBy(fn (User $u) => Application::where('assigned_officer_id', $u->id)->whereIn('status', ['under_verification', 'needs_correction'])->count())
            ->first();
        if ($officer) {
            $app->update(['assigned_officer_id' => $officer->id]);
        }
    }

    public function setCheck(Application $app, string $type, string $status, ?string $reason, User $officer): VerificationCheck
    {
        if (! array_key_exists($type, \App\Support\Checks::for($app))) {
            throw ValidationException::withMessages(['type' => 'Unknown check']);
        }
        if ($status !== 'verified' && ! $reason) {
            throw ValidationException::withMessages(['reason' => 'A reason is required unless the check is verified.']);
        }
        if ($type === 'result' && $status === 'verified'
            && ! \App\Models\AcademicResult::where('application_id', $app->id)->where('status', 'verified')->exists()) {
            throw ValidationException::withMessages(['status' => 'Confirm the CGPA on the student\'s result first.']);
        }
        $check = VerificationCheck::firstOrCreate(['application_id' => $app->id, 'type' => $type]);
        $check->update(['status' => $status, 'reason' => $reason, 'officer_id' => $officer->id, 'decided_at' => now()]);
        Audit::log('check.'.$status, $app, ['type' => $type, 'reason' => $reason]);
        $this->recompute($app->fresh(['checks', 'programme', 'student']), $officer);

        return $check;
    }

    /** A check set by the system (e.g. biometrics) rather than by an officer's decision. */
    public function setCheckSystem(Application $app, string $type, string $status, ?string $reason, ?User $by = null): void
    {
        $check = VerificationCheck::firstOrCreate(['application_id' => $app->id, 'type' => $type]);
        if ($check->status === $status && $check->reason === $reason) {
            return;
        }
        $check->update(['status' => $status, 'reason' => $reason, 'officer_id' => $by?->id, 'decided_at' => $status === 'pending' ? null : now()]);
        $this->recompute($app->fresh(['checks', 'programme', 'student']), $by);
    }

    /** Moves the application forward based on its checks. Rejection is a separate supervisor decision. */
    public function recompute(Application $app, ?User $by = null): void
    {
        if (! in_array($app->status, ['under_verification', 'needs_correction', 'verified', 'eligible', 'ineligible'], true)) {
            return;
        }
        // Only the checks this application needs (no JAMB check abroad; result instead of JAMB/SSCE for existing students).
        $needed = array_keys(\App\Support\Checks::for($app));
        $statuses = $app->checks->whereIn('type', $needed)->pluck('status');
        if ($statuses->contains('needs_correction')) {
            $app->transition('needs_correction', 'One or more checks need correction', $by);

            return;
        }
        if ($statuses->count() === count($needed) && $statuses->every(fn ($s) => $s === 'verified')) {
            if ($app->status !== 'verified' && ! in_array($app->status, ['eligible', 'ineligible'])) {
                $app->transition('verified', 'All checks verified', $by);
                $app->student->update(['record_status' => 'verified']);
            }
            $result = $this->eligibility->evaluate($app);
            $app->update(['eligibility_result' => $result]);
            $app->transition($result['passed'] ? 'eligible' : 'ineligible', $result['passed'] ? null : implode('; ', $result['failed']), $by);

            return;
        }
        if ($app->status !== 'under_verification') {
            $app->transition('under_verification', null, $by);
        }
    }

    /** What still stands between this application and an accept decision. */
    public function acceptBlockers(Application $app): array
    {
        $blockers = [];
        foreach (\App\Support\Checks::for($app) as $type => $label) {
            $status = $app->checks->firstWhere('type', $type)?->status ?? 'pending';
            if ($status !== 'verified') {
                $blockers[] = $type === 'biometrics' && $status === 'pending'
                    ? 'Biometrics: fingerprints not captured yet (Biometric capture)'
                    : "{$label}: ".str_replace('_', ' ', $status);
            }
        }
        if (in_array($app->status, ['approved', 'awarded', 'rejected', 'withdrawn'], true)) {
            $blockers[] = 'This application has already been decided';
        }

        return $blockers;
    }

    public function accept(Application $app, User $supervisor, ?string $note = null): void
    {
        $app->loadMissing('checks');
        if ($blockers = $this->acceptBlockers($app)) {
            throw ValidationException::withMessages(['application' => 'Cannot accept yet: '.implode('; ', $blockers)]);
        }
        if ($app->status === 'ineligible' && ! $note) {
            throw ValidationException::withMessages(['note' => 'The eligibility rules failed for this applicant. Give a reason to accept anyway.']);
        }
        $app->transition('approved', $note ?: 'Application accepted', $supervisor);
        Audit::log('application.accepted', $app, ['note' => $note]);
    }

    public function reject(Application $app, string $reason, User $supervisor): void
    {
        $app->transition('rejected', $reason, $supervisor);
        Audit::log('application.rejected', $app, ['reason' => $reason]);
    }
}
