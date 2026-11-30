<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Application;
use App\Models\VerificationCentre;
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
            'appointment_date' => 'required|date|after:today|before:+31 days',
            'slot' => 'required|in:'.implode(',', config('bsguss.appointment_slots')),
        ]);
        $submitted = Application::where('student_id', $s->id)->whereNotIn('status', ['draft'])->exists();
        if (! $submitted) {
            throw ValidationException::withMessages(['status' => 'Submit your application before booking a biometric appointment.']);
        }
        if (in_array(optional($s->enrolment)->status, ['enrolled', 'enrolled_with_exception'], true)) {
            throw ValidationException::withMessages(['status' => 'Your biometrics are already captured.']);
        }
        if (now()->parse($data['appointment_date'])->isWeekend()) {
            throw ValidationException::withMessages(['appointment_date' => 'Centres are closed at weekends.']);
        }

        $appointment = DB::transaction(function () use ($s, $data) {
            $centre = VerificationCentre::whereKey($data['verification_centre_id'])->lockForUpdate()->firstOrFail();
            $perSlot = (int) ceil($centre->daily_capacity / count(config('bsguss.appointment_slots')));
            $taken = Appointment::where('verification_centre_id', $centre->id)->whereDate('appointment_date', $data['appointment_date'])
                ->where('slot', $data['slot'])->whereIn('status', ['booked', 'checked_in', 'completed'])->count();
            if ($taken >= $perSlot) {
                throw ValidationException::withMessages(['slot' => 'This slot is full. Choose another.']);
            }
            $s->appointments()->where('status', 'booked')->update(['status' => 'cancelled']);

            return Appointment::create($data + ['student_id' => $s->id, 'status' => 'booked', 'qr_token' => Str::random(32)]);
        });
        Audit::log('appointment.booked', $appointment);

        return $appointment->load('centre:id,name,address');
    }

    public function cancel(Request $r)
    {
        $r->user()->student->appointments()->where('status', 'booked')->update(['status' => 'cancelled']);

        return ['message' => 'Appointment cancelled'];
    }
}
