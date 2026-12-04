<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\AppointmentChangeRequest;
use App\Models\Student;
use App\Models\User;
use App\Models\VerificationCentre;
use App\Services\Sms\SmsService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Requests to change a booked screening (centre, or date and time) and the officer's decision on them. */
class AppointmentChanges
{
    public function __construct(private ScreeningSchedule $schedule) {}

    /** The student's booking that can still be changed (booked, not yet checked in). */
    public static function current(Student $s): ?Appointment
    {
        return $s->appointments()->where('status', 'booked')->latest()->first();
    }

    public function request(Student $s, array $data): AppointmentChangeRequest
    {
        $appt = self::current($s);
        if (! $appt) {
            throw ValidationException::withMessages(['type' => 'You have no screening booking to change.']);
        }
        if (AppointmentChangeRequest::where('student_id', $s->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['type' => 'You already have a change request waiting for a decision. Cancel it first to ask for something else.']);
        }
        $centreId = $data['type'] === 'centre' ? (int) $data['verification_centre_id'] : $appt->verification_centre_id;
        if ($data['type'] === 'centre' && $centreId === $appt->verification_centre_id) {
            throw ValidationException::withMessages(['verification_centre_id' => 'Choose a different centre.']);
        }
        if ($data['type'] === 'date' && $data['appointment_date'] === $appt->appointment_date->toDateString() && $data['slot'] === $appt->slot) {
            throw ValidationException::withMessages(['slot' => 'Choose a different date or time.']);
        }
        if (! VerificationCentre::whereKey($centreId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['verification_centre_id' => 'That centre is not taking bookings.']);
        }
        $this->assertPlace($centreId, $data['appointment_date'], $data['slot']);

        $req = AppointmentChangeRequest::create([
            'student_id' => $s->id,
            'appointment_id' => $appt->id,
            'type' => $data['type'],
            'from_centre_id' => $appt->verification_centre_id,
            'from_date' => $appt->appointment_date,
            'from_slot' => $appt->slot,
            'verification_centre_id' => $centreId,
            'appointment_date' => $data['appointment_date'],
            'slot' => $data['slot'],
            'reason' => trim($data['reason']),
        ]);
        Audit::log('appointment.change_requested', $req);

        return $req;
    }

    public function approve(AppointmentChangeRequest $req, User $officer, ?string $note): AppointmentChangeRequest
    {
        DB::transaction(function () use ($req, $officer, $note) {
            $req = AppointmentChangeRequest::whereKey($req->id)->lockForUpdate()->firstOrFail();
            if ($req->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This request has already been decided.']);
            }
            $appt = Appointment::whereKey($req->appointment_id)->lockForUpdate()->firstOrFail();
            if ($appt->status !== 'booked') {
                throw ValidationException::withMessages(['status' => 'The student has already been checked in, so the booking cannot be moved.']);
            }
            VerificationCentre::whereKey($req->verification_centre_id)->lockForUpdate()->first();
            $this->assertPlace($req->verification_centre_id, $req->appointment_date->toDateString(), $req->slot, $appt->id);
            $appt->update(['verification_centre_id' => $req->verification_centre_id, 'appointment_date' => $req->appointment_date, 'slot' => $req->slot]);
            $req->update(['status' => 'approved', 'decided_by' => $officer->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
        $req->refresh()->load(['centre', 'student']);
        Audit::log('appointment.change_approved', $req);
        $when = $req->appointment_date->format('D j M Y').', '.$this->slotText($req->slot);
        $this->notify($req, "Your screening has been moved to {$req->centre->name}, {$when}. Print your updated slip from the portal.");

        return $req;
    }

    public function reject(AppointmentChangeRequest $req, User $officer, string $note): AppointmentChangeRequest
    {
        if ($req->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'This request has already been decided.']);
        }
        $req->update(['status' => 'rejected', 'decided_by' => $officer->id, 'decided_at' => now(), 'decision_note' => $note]);
        Audit::log('appointment.change_rejected', $req);
        $this->notify($req->load('student'), 'Your request to change your screening was not approved: '.$note.' Your original booking stands.');

        return $req;
    }

    /** The requested centre is open at that date and time, from tomorrow, and has a place. */
    private function assertPlace(int $centreId, string $date, string $slot, ?int $ignoreAppointment = null): void
    {
        if ($date <= now()->toDateString()) {
            throw ValidationException::withMessages(['appointment_date' => 'Choose a date from tomorrow.']);
        }
        $time = collect($this->schedule->timesFor($centreId, $date))->first(fn ($t) => ScreeningSchedule::key($t) === $slot);
        if (! $time) {
            throw ValidationException::withMessages(['slot' => 'The centre is not open at that time any more. Choose another time.']);
        }
        $taken = Appointment::where('verification_centre_id', $centreId)->whereDate('appointment_date', $date)->where('slot', $slot)
            ->whereIn('status', ScreeningSchedule::ACTIVE)->when($ignoreAppointment, fn ($q) => $q->whereKeyNot($ignoreAppointment))->count();
        if ($taken >= (int) $time['capacity']) {
            throw ValidationException::withMessages(['slot' => 'That time is now full. Choose another time.']);
        }
    }

    private function slotText(string $slot): string
    {
        [$a, $b] = array_pad(explode('-', $slot), 2, null);
        $f = fn ($t) => $t ? \Carbon\Carbon::createFromFormat('H:i', $t)->format('g:i A') : '';

        return $b ? $f($a).' - '.$f($b) : ucfirst($slot);
    }

    private function notify(AppointmentChangeRequest $req, string $message): void
    {
        if ($phone = $req->student?->phone) {
            try {
                app(SmsService::class)->send($phone, $message, 'appointment_change');
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
