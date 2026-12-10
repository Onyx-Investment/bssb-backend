<?php

namespace App\Services;

use App\Models\AcademicResult;
use App\Models\Application;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Student;
use App\Models\User;
use App\Support\AcademicStanding;
use App\Support\Audit;
use Illuminate\Validation\ValidationException;

/**
 * Results that continuing scholars give each session. An officer checks the CGPA against the uploaded result;
 * a result below the minimum for the kind of institution holds the student's payments until a supervisor
 * decides: continue (for example on probation) or discontinue.
 */
class AcademicResultService
{
    public function __construct(private ApplicationService $applications) {}

    /** The session a new result is for: the active scholarship session. */
    public static function currentSession(): ?string
    {
        return \App\Models\ScholarshipProgramme::active('tertiary')?->session;
    }

    /**
     * Whether a result is due from this student for the current session, and whether they can send it now.
     * Existing scholars give it with their application; scholars awarded in an earlier session give one each new
     * session (while CGPA to continue is on), from their dashboard.
     *
     * @return array{due: bool, can_submit: bool, session: ?string, current: ?AcademicResult}
     */
    public static function dueFor(Student $s, Application $app): array
    {
        $session = self::currentSession();
        $r = $session ? AcademicResult::where('student_id', $s->id)->where('for_session', $session)->first() : null;
        $awardedBefore = $session && $s->applications()->where('status', 'awarded')->whereHas('programme', fn ($q) => $q->where('session', '!=', $session))->exists();
        $due = $app->applicant_type === 'existing' || ($awardedBefore && \App\Support\AcademicStanding::required());
        $open = $app->isEditable() || $awardedBefore || $app->status === 'awarded' || ($app->applicant_type === 'existing' && $r?->status === 'rejected');

        return ['due' => $due, 'can_submit' => $due && $open && (! $r || $r->status !== 'verified'), 'session' => $session, 'current' => $r];
    }

    public function submit(Student $s, array $data, ?Application $app = null): AcademicResult
    {
        $session = self::currentSession() ?? throw ValidationException::withMessages(['result' => 'There is no active scholarship session.']);
        $existing = AcademicResult::where('student_id', $s->id)->where('for_session', $session)->first();
        if ($existing && $existing->status === 'verified') {
            throw ValidationException::withMessages(['result' => "Your result for {$session} has already been checked."]);
        }
        $type = DocumentType::where('code', 'CURRENT_RESULT')->whereNull('scholarship_programme_id')->first();
        $doc = $type ? Document::where('student_id', $s->id)->where('document_type_id', $type->id)->latest('id')->first() : null;
        if (! $doc) {
            throw ValidationException::withMessages(['document' => 'Upload your current result first.']);
        }
        if ((float) $data['cgpa'] > (float) $data['scale']) {
            throw ValidationException::withMessages(['cgpa' => 'The CGPA cannot be higher than the grading scale.']);
        }
        $result = AcademicResult::updateOrCreate(['student_id' => $s->id, 'for_session' => $session], [
            'application_id' => $app?->id,
            'institution_id' => $s->scholarshipAdmission?->institution_id,
            'school_id_number' => strtoupper(trim($data['school_id_number'])),
            'current_level' => $data['current_level'] ?? null,
            'result_session' => $data['result_session'] ?? null,
            'cgpa' => $data['cgpa'],
            'scale' => $data['scale'],
            'document_id' => $doc->id,
            'status' => 'submitted',
            'meets_minimum' => null, 'minimum' => null, 'decision' => null, 'note' => null,
            'verified_by' => null, 'verified_at' => null, 'decided_by' => null, 'decided_at' => null,
        ]);
        Audit::log('result.submitted', $result, ['session' => $session]);

        return $result;
    }

    /** Officer confirms the CGPA (correcting it if the student typed it wrongly). */
    public function verify(AcademicResult $r, float $cgpa, float $scale, User $by, ?string $note = null): AcademicResult
    {
        if ($cgpa > $scale) {
            throw ValidationException::withMessages(['cgpa' => 'The CGPA cannot be higher than the grading scale.']);
        }
        $inst = $r->institution ?? $r->student->scholarshipAdmission?->institution;
        $minimum = AcademicStanding::minimumOn($inst, $scale);
        $r->update([
            'cgpa' => $cgpa, 'scale' => $scale, 'status' => 'verified', 'minimum' => $minimum,
            'meets_minimum' => AcademicStanding::meets($inst, $cgpa, $scale),
            'note' => $note, 'verified_by' => $by->id, 'verified_at' => now(), 'decision' => null, 'decided_by' => null, 'decided_at' => null,
        ]);
        if ($r->document && $r->document->status !== 'verified') {
            $r->document->update(['status' => 'verified', 'review_reason' => null, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
        }
        Audit::log('result.verified', $r, ['cgpa' => $cgpa, 'scale' => $scale, 'minimum' => $minimum, 'meets' => $r->meets_minimum]);
        $this->syncCheck($r, 'verified', null, $by);

        return $r;
    }

    /** The result cannot be accepted (unreadable, wrong student, not stamped...): the student uploads it again. */
    public function reject(AcademicResult $r, string $reason, User $by): AcademicResult
    {
        $r->update(['status' => 'rejected', 'note' => $reason, 'verified_by' => $by->id, 'verified_at' => now(), 'meets_minimum' => null]);
        $r->document?->update(['status' => 'needs_correction', 'review_reason' => $reason, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
        Audit::log('result.rejected', $r, ['reason' => $reason]);
        $this->syncCheck($r, 'needs_correction', $reason, $by);

        return $r;
    }

    /** Below the minimum: a supervisor lets the student continue (for example on probation) or discontinues them. */
    public function decide(AcademicResult $r, string $decision, string $note, User $by): AcademicResult
    {
        if ($r->status !== 'verified' || $r->meets_minimum) {
            throw ValidationException::withMessages(['decision' => 'Only a checked result below the minimum needs a decision.']);
        }
        $r->update(['decision' => $decision, 'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]);
        Audit::log('result.decided', $r, ['decision' => $decision]);

        return $r;
    }

    /** An existing student's application has a "Current result" check that follows the result. */
    private function syncCheck(AcademicResult $r, string $status, ?string $reason, User $by): void
    {
        $app = $r->application;
        if ($app && $app->applicant_type === 'existing' && in_array($app->status, ['under_verification', 'needs_correction', 'verified', 'eligible', 'ineligible'], true)) {
            $this->applications->setCheckSystem($app, 'result', $status, $reason, $by);
        }
    }
}
