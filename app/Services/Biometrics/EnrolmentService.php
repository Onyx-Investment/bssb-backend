<?php

namespace App\Services\Biometrics;

use App\Models\Application;
use App\Models\Appointment;
use App\Models\BiometricEnrolment;
use App\Models\BiometricException;
use App\Models\BiometricVerification;
use App\Models\FingerprintTemplate;
use App\Models\Student;
use App\Models\User;
use App\Services\ApplicationService;
use App\Services\DuplicateService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnrolmentService
{
    public function __construct(
        private FingerprintMatcher $matcher,
        private DuplicateService $duplicates,
        private ApplicationService $applications,
    ) {}

    /**
     * @param  array<int, array{finger:string, template:string, quality:int, scanner_model?:string, scanner_serial?:string}>  $fingers
     * @param  array<int, array{finger:string, reason:string, note?:string}>  $exceptions
     */
    public function enrol(Student $student, array $fingers, array $exceptions, User $officer, ?Appointment $appointment = null): BiometricEnrolment
    {
        $required = config('bsguss.fingerprint.required_fingers');
        $minQ = config('bsguss.fingerprint.min_quality');
        $captured = collect($fingers)->keyBy('finger');
        $excepted = collect($exceptions)->keyBy('finger');

        foreach ($captured as $f => $c) {
            if ((int) ($c['quality'] ?? 0) < $minQ) {
                throw ValidationException::withMessages(["fingers.$f" => "Quality for {$f} is below {$minQ}. Recapture it."]);
            }
        }
        $missing = array_values(array_filter($required, fn ($f) => ! $captured->has($f) && ! $excepted->has($f)));
        if ($missing) {
            throw ValidationException::withMessages(['fingers' => 'Capture or record an exception for: '.implode(', ', $missing)]);
        }
        if (! $student->currentFace('centre')->exists()) {
            throw ValidationException::withMessages(['face' => 'Take the centre live photo before fingerprints.']);
        }

        $enrolment = DB::transaction(function () use ($student, $captured, $excepted, $officer, $appointment) {
            $enrolment = BiometricEnrolment::updateOrCreate(['student_id' => $student->id], [
                'verification_centre_id' => $appointment?->verification_centre_id,
                'appointment_id' => $appointment?->id,
                'officer_id' => $officer->id,
                'status' => 'captured',
            ]);
            $enrolment->templates()->delete();
            $enrolment->exceptions()->delete();
            foreach ($captured as $f => $c) {
                FingerprintTemplate::create([
                    'biometric_enrolment_id' => $enrolment->id,
                    'finger' => $f,
                    'template' => $c['template'],
                    'template_2' => $c['template_2'] ?? null,
                    'quality' => $c['quality'],
                    'scanner_model' => $c['scanner_model'] ?? null,
                    'scanner_serial' => $c['scanner_serial'] ?? null,
                ]);
            }
            foreach ($excepted as $f => $e) {
                BiometricException::create([
                    'biometric_enrolment_id' => $enrolment->id,
                    'finger' => $f,
                    'reason' => $e['reason'],
                    'note' => $e['note'] ?? null,
                    'recorded_by' => $officer->id,
                ]);
            }

            return $enrolment;
        });

        $dedup = $this->matcher->enrolAndSearch($student->id, self::gallery($captured));
        // Secondary school students share the gallery under a high subject id; they are not tertiary duplicates.
        $dedup['secondary_matches'] = array_values(array_filter($dedup['matches'], fn ($m) => \App\Services\SecondaryScreeningService::isSecondarySubject((int) $m['student_id'])));
        $dedup['matches'] = array_values(array_filter($dedup['matches'], fn ($m) => ! \App\Services\SecondaryScreeningService::isSecondarySubject((int) $m['student_id'])));
        foreach ($dedup['matches'] as $m) {
            $this->duplicates->flag($student->id, $m['student_id'], 'fingerprint', $m['score'], "Matched on {$m['finger']}");
        }
        $status = $dedup['matches'] ? 'duplicate_flagged' : ($excepted->isNotEmpty() ? 'enrolled_with_exception' : 'enrolled');
        $enrolment->update(['status' => $status, 'dedup_result' => $dedup, 'enrolled_at' => now()]);
        $appointment?->update(['status' => 'completed']);
        Audit::log('biometrics.enrolled', $enrolment, ['status' => $status, 'dedup_checked' => $dedup['checked']]);

        $this->syncCheck($student, $officer);

        return $enrolment->fresh(['templates', 'exceptions']);
    }

    /**
     * What the matcher holds for one person: each finger's scan, plus its second scan as "<finger>#2".
     *
     * @param  iterable<string, array{template: string, template_2?: ?string}|object>  $fingers  keyed by finger
     */
    public static function gallery(iterable $fingers): array
    {
        $out = [];
        foreach ($fingers as $finger => $f) {
            $f = (array) (is_object($f) && method_exists($f, 'only') ? $f->only(['finger', 'template', 'template_2']) : $f);
            $finger = $f['finger'] ?? $finger;
            $out[$finger] = $f['template'];
            if (! empty($f['template_2'])) {
                $out[$finger.'#2'] = $f['template_2'];
            }
        }

        return $out;
    }

    public function approveException(BiometricException $exception, User $supervisor): void
    {
        $exception->update(['approved_by' => $supervisor->id, 'approved_at' => now()]);
        Audit::log('biometrics.exception_approved', $exception);
        $this->syncCheck($exception->enrolment->student, $supervisor);
    }

    /** One supervisor decision for every exception still waiting on this student's enrolment. */
    public function approveAllExceptions(Student $student, User $supervisor): int
    {
        $enrolment = $student->enrolment()->firstOrFail();
        $pending = $enrolment->exceptions()->whereNull('approved_at')->get();
        foreach ($pending as $e) {
            $e->update(['approved_by' => $supervisor->id, 'approved_at' => now()]);
            Audit::log('biometrics.exception_approved', $e);
        }
        $this->syncCheck($student, $supervisor);

        return $pending->count();
    }

    /** Sets the application's biometrics check from the enrolment state. */
    public function syncCheck(Student $student, User $by): void
    {
        $app = Application::where('student_id', $student->id)->latest('id')->first();
        $enrolment = $student->enrolment()->with('exceptions')->first();
        if (! $app || ! $enrolment || ! $app->checks()->where('type', 'biometrics')->exists()) {
            return;
        }
        $centreFace = $student->currentFace('centre')->first();
        [$status, $reason] = match (true) {
            $enrolment->status === 'duplicate_flagged' => ['pending', 'Fingerprint matches another student. Supervisor must resolve the duplicate flag.'],
            $enrolment->exceptions->whereNull('approved_at')->isNotEmpty() => ['pending', 'Fingerprint exception awaiting supervisor approval.'],
            $centreFace && $centreFace->match_band === 'flag' => ['pending', 'Centre photo flagged against the online photo. Officer must review.'],
            in_array($enrolment->status, ['enrolled', 'enrolled_with_exception'], true) => ['verified', null],
            default => ['pending', 'Enrolment incomplete'],
        };
        $this->applications->setCheckSystem($app, 'biometrics', $status, $reason, $by);
    }

    public function verify(Student $student, string $probe, string $purpose, User $officer): BiometricVerification
    {
        $score = $this->matcher->verify($student->id, $probe);
        if ($score === null) {
            throw ValidationException::withMessages(['template' => 'The fingerprint matcher is not available.']);
        }
        $v = BiometricVerification::create([
            'student_id' => $student->id,
            'type' => 'finger_1to1',
            'purpose' => $purpose,
            'score' => $score,
            'matched' => $score >= config('bsguss.fingerprint.match_threshold'),
            'officer_id' => $officer->id,
        ]);
        Audit::log('biometrics.verified', $v, ['matched' => $v->matched]);

        return $v;
    }
}
