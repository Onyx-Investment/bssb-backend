<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AppointmentChangeRequest;
use App\Models\Application;
use App\Models\VerificationCentre;
use App\Services\AppointmentChanges;
use App\Services\ScreeningSchedule;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AppointmentController extends Controller
{
    public function book(Request $r)
    {
        $s = $r->user()->student;
        $data = $r->validate([
            'verification_centre_id' => 'required|exists:verification_centres,id',
            'appointment_date' => 'required|date|after:today',
            'slot' => 'required|string|max:20',
        ]);
        $submitted = Application::where('student_id', $s->id)->whereNotIn('status', ['draft'])->exists();
        if (! $submitted) {
            throw ValidationException::withMessages(['status' => 'Submit your application before booking your screening.']);
        }
        if (in_array(optional($s->enrolment)->status, ['enrolled', 'enrolled_with_exception'], true)) {
            throw ValidationException::withMessages(['status' => 'Your biometrics are already captured.']);
        }
        // One booking: after that, the student asks for a change of centre or of date and time.
        if ($s->appointments()->whereIn('status', ['booked', 'checked_in'])->exists()) {
            throw ValidationException::withMessages(['status' => 'You have already booked your screening. To change the centre or the date, send a change request.']);
        }

        $appointment = DB::transaction(function () use ($s, $data) {
            $centre = VerificationCentre::whereKey($data['verification_centre_id'])->lockForUpdate()->firstOrFail();
            // Only the days and times published on the Screening dates page can be booked.
            $time = collect(app(ScreeningSchedule::class)->timesFor($centre->id, $data['appointment_date']))
                ->first(fn ($t) => ScreeningSchedule::key($t) === $data['slot']);
            if (! $time) {
                throw ValidationException::withMessages(['slot' => 'This centre is not open at that time. Choose one of the times shown.']);
            }
            $perSlot = (int) $time['capacity'];
            $taken = Appointment::where('verification_centre_id', $centre->id)->whereDate('appointment_date', $data['appointment_date'])
                ->where('slot', $data['slot'])->whereIn('status', ['booked', 'checked_in', 'completed'])->count();
            if ($taken >= $perSlot) {
                throw ValidationException::withMessages(['slot' => 'This slot is full. Choose another.']);
            }
            return Appointment::create($data + ['student_id' => $s->id, 'status' => 'booked', 'qr_token' => Str::random(32)]);
        });
        Audit::log('appointment.booked', $appointment);

        return $appointment->load('centre:id,name,address');
    }

    /** Ask to move the booking to another centre, or to another date or time (one or the other). */
    public function requestChange(Request $r, AppointmentChanges $changes)
    {
        $data = $r->validate([
            'type' => 'required|in:centre,date',
            'verification_centre_id' => 'required_if:type,centre|nullable|integer|exists:verification_centres,id',
            'appointment_date' => 'required|date',
            'slot' => 'required|string|max:20',
            'reason' => 'required|string|min:5|max:500',
        ]);
        $req = $changes->request($r->user()->student, $data);

        return response()->json($req->load(['centre', 'fromCentre'])->summary(), 201);
    }

    public function cancelChange(Request $r)
    {
        $req = AppointmentChangeRequest::where('student_id', $r->user()->student->id)->where('status', 'pending')->firstOrFail();
        $req->update(['status' => 'cancelled']);
        Audit::log('appointment.change_cancelled', $req);

        return ['message' => 'Change request withdrawn'];
    }
}
