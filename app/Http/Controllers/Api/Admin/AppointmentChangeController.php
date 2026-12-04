<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\AppointmentChangeRequest;
use App\Services\AppointmentChanges;
use App\Services\ScreeningSchedule;
use Illuminate\Http\Request;

/** Students' requests to move their screening to another centre, or to another date or time. */
class AppointmentChangeController extends Controller
{
    public function __construct(private AppointmentChanges $changes) {}

    public function index(Request $r)
    {
        $status = $r->query('status', 'pending');
        $rows = AppointmentChangeRequest::with(['student.lga:id,name', 'centre', 'fromCentre', 'decider:id,name'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'pending' ? 'created_at' : 'decided_at', $status === 'pending' ? 'asc' : 'desc')
            ->limit(200)->get();

        return [
            'counts' => AppointmentChangeRequest::selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status'),
            'requests' => $rows->map(function (AppointmentChangeRequest $c) {
                $time = collect(app(ScreeningSchedule::class)->timesFor($c->verification_centre_id, $c->appointment_date->toDateString()))
                    ->first(fn ($t) => ScreeningSchedule::key($t) === $c->slot);
                $taken = Appointment::where('verification_centre_id', $c->verification_centre_id)->whereDate('appointment_date', $c->appointment_date)
                    ->where('slot', $c->slot)->whereIn('status', ScreeningSchedule::ACTIVE)->count();

                return $c->summary() + [
                    'student' => ['id' => $c->student_id, 'name' => $c->student?->full_name, 'phone' => $c->student?->phone, 'lga' => $c->student?->lga?->name],
                    'decided_by' => $c->decider?->name,
                    // Whether the requested time still has a place (checked again on approval).
                    'places_left' => $time ? max(0, (int) $time['capacity'] - $taken) : null,
                ];
            }),
        ];
    }

    public function approve(Request $r, AppointmentChangeRequest $change)
    {
        $note = $r->validate(['note' => 'nullable|string|max:500'])['note'] ?? null;

        return $this->changes->approve($change, $r->user(), $note)->summary();
    }

    public function reject(Request $r, AppointmentChangeRequest $change)
    {
        $note = $r->validate(['note' => 'required|string|min:3|max:500'])['note'];

        return $this->changes->reject($change, $r->user(), $note)->summary();
    }
}
