<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BiometricException;
use App\Models\FaceSession;
use App\Models\Student;
use App\Services\Biometrics\EnrolmentService;
use App\Services\Biometrics\FaceCaptureService;
use App\Support\Audit;
use App\Support\StudentCard;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/** Biometric enrolment at verification centres. */
class CentreDeskController extends Controller
{
    public function __construct(private FaceCaptureService $faces, private EnrolmentService $enrolment) {}

    public function appointments(Request $r)
    {
        $centres = $r->user()->scopedCentreIds();
        $date = $r->input('date', now()->toDateString());

        return Appointment::with(['student:id,surname,first_name,other_names,lga_id', 'student.lga:id,name', 'centre:id,name'])
            ->when($centres !== null, fn ($q) => $q->whereIn('verification_centre_id', $centres))
            ->when($r->centre_id, fn ($q) => $q->where('verification_centre_id', $r->centre_id))
            ->whereDate('appointment_date', $date)
            ->where('status', '!=', 'cancelled')
            ->orderBy('slot')->orderBy('id')->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'student_id' => $a->student_id,
                'full_name' => $a->student->full_name,
                'lga' => $a->student->lga?->name,
                'centre' => $a->centre->name,
                'slot' => $a->slot,
                'status' => $a->status,
                'checked_in_at' => $a->checked_in_at,
            ]);
    }

    public function checkIn(Request $r)
    {
        $r->validate(['qr_token' => 'required|string']);
        $a = Appointment::where('qr_token', $r->qr_token)->firstOrFail();
        $centres = $r->user()->scopedCentreIds();
        abort_if($centres !== null && ! in_array($a->verification_centre_id, $centres), 403, 'This screening is booked at another centre.');
        if ($a->status === 'cancelled') {
            throw ValidationException::withMessages(['qr_token' => 'This screening booking was cancelled.']);
        }
        if (! $a->appointment_date->isToday()) {
            throw ValidationException::withMessages(['qr_token' => 'This appointment is for '.$a->appointment_date->toFormattedDateString().'.']);
        }
        if ($a->status === 'booked') {
            $a->update(['status' => 'checked_in', 'checked_in_at' => now(), 'checked_in_by' => $r->user()->id]);
            Audit::log('appointment.checked_in', $a);
        }

        return $this->student($r, $a->student, $a);
    }

    /** Everything the officer needs at the desk for one student. */
    public function student(Request $r, Student $student, ?Appointment $appointment = null)
    {
        $appointment ??= $student->appointments()->whereIn('status', ['checked_in', 'booked'])->latest()->first();
        $sign = fn ($route, $p) => \App\Support\FileUrl::temporary($route, now()->addMinutes(15), $p);
        $online = $student->currentFace('application')->first();
        $centre = $student->currentFace('centre')->first();
        Audit::access('student', $student->id, 'centre_desk');

        return [
            'profile' => StudentPresenter::profile($student),
            'application' => $student->applications()->latest()->first()?->only(['id', 'reference', 'status']),
            'appointment' => $appointment?->only(['id', 'status', 'slot', 'appointment_date', 'checked_in_at']),
            'online_photo' => $online ? ['url' => $sign('files.face', ['capture' => $online->id])] + $online->only(['match_band', 'created_at']) : null,
            'centre_photo' => $centre ? ['url' => $sign('files.face', ['capture' => $centre->id]), 'same_as_online' => $online && $online->image_path === $centre->image_path]
                + $centre->only(['id', 'match_band', 'match_reference_score', 'match_passport_score', 'liveness_passed', 'created_at']) : null,
            'passport_url' => $student->passport_photo_path ? $sign('files.passport', ['student' => $student->id]) : null,
            'enrolment' => $student->enrolment()->with(['templates:id,biometric_enrolment_id,finger,quality', 'exceptions'])->first(),
            'required_fingers' => config('bsguss.fingerprint.required_fingers'),
            'min_quality' => config('bsguss.fingerprint.min_quality'),
        ];
    }

    public function search(Request $r)
    {
        $r->validate(['q' => 'required|string|min:3']);

        // Enough to confirm the person before opening their record (shown in a modal at the desk).
        return StudentCard::with(Student::search($r->q)->inLgas($r->user()->scopedLgaIds()))
            ->limit(20)->get()
            ->map(fn (Student $s) => StudentCard::make($s));
    }

    /**
     * Compares the two scans of one finger taken at enrolment. They must match each other before the finger is
     * accepted, so every saved finger can be found again. checked=false when matching is off (no check made).
     */
    public function compare(Request $r, \App\Services\Biometrics\FingerprintMatcher $matcher)
    {
        $data = $r->validate(['a' => 'required|string|max:200000', 'b' => 'required|string|max:200000']);
        if (config('bsguss.fingerprint.driver') !== 'http') {
            return ['checked' => false, 'score' => null, 'threshold' => (int) config('bsguss.fingerprint.match_threshold')];
        }
        $score = $matcher->compare($data['a'], $data['b']);

        return ['checked' => $score !== null, 'score' => $score, 'threshold' => (int) config('bsguss.fingerprint.match_threshold')];
    }

    public function faceSession(Request $r, Student $student)
    {
        $s = $this->faces->startSession($student, 'centre');

        return ['token' => $s->token, 'challenge' => $s->challenge, 'expires_at' => $s->expires_at];
    }

    public function faceCapture(Request $r, Student $student)
    {
        $r->validate(['token' => 'required|string', 'image' => 'required|string', 'frames' => 'array|max:6', 'signals' => 'required|array']);
        $session = FaceSession::where('token', $r->token)->where('student_id', $student->id)->where('context', 'centre')->firstOrFail();
        $capture = $this->faces->capture($session, $r->image, $r->input('frames', []), $r->input('signals'), $r->user(), ['user_agent' => substr((string) $r->userAgent(), 0, 250)]);

        return $capture->only(['id', 'liveness_passed', 'match_band', 'match_reference_score', 'match_passport_score', 'match_legacy_score']);
    }

    public function enrol(Request $r, Student $student)
    {
        $data = $r->validate([
            'appointment_id' => 'nullable|exists:appointments,id',
            'fingers' => 'array',
            'fingers.*.finger' => 'required|in:L_THUMB,L_INDEX,L_MIDDLE,L_RING,L_LITTLE,R_THUMB,R_INDEX,R_MIDDLE,R_RING,R_LITTLE',
            'fingers.*.template' => 'required|string|max:200000',
            'fingers.*.template_2' => 'nullable|string|max:200000', // second scan of the same finger
            'fingers.*.quality' => 'required|integer|min:0|max:100',
            'fingers.*.scanner_model' => 'nullable|string|max:60',
            'fingers.*.scanner_serial' => 'nullable|string|max:60',
            'exceptions' => 'array',
            'exceptions.*.finger' => 'required|string',
            'exceptions.*.reason' => 'required|in:amputated,injured,unreadable,other',
            'exceptions.*.note' => 'nullable|string|max:500',
        ]);
        $appointment = isset($data['appointment_id']) ? Appointment::find($data['appointment_id']) : null;
        $e = $this->enrolment->enrol($student, $data['fingers'] ?? [], $data['exceptions'] ?? [], $r->user(), $appointment);

        return $e;
    }

    public function approveException(Request $r, BiometricException $exception)
    {
        $this->enrolment->approveException($exception, $r->user());

        return $exception->fresh();
    }

    public function approveAllExceptions(Request $r, Student $student)
    {
        return ['approved' => $this->enrolment->approveAllExceptions($student, $r->user())];
    }

    public function verify(Request $r, Student $student)
    {
        $data = $r->validate(['template' => 'required|string', 'purpose' => 'required|in:award,renewal,disbursement,spot_check']);

        return $this->enrolment->verify($student, $data['template'], $data['purpose'], $r->user());
    }
}
