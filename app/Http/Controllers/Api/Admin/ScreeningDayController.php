<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ScreeningDay;
use App\Models\VerificationCentre;
use App\Services\ScreeningSchedule;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** Screening dates: the days and times students can book (supervisor and super admin). */
class ScreeningDayController extends Controller
{
    public function __construct(private ScreeningSchedule $schedule) {}

    /** The calendar from..to, for every centre (centre empty) or for one centre. */
    public function index(Request $r)
    {
        $data = $r->validate([
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
            'centre' => 'nullable|integer|exists:verification_centres,id',
        ]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($from->diffInDays($to) > 62) {
            $to = $from->addDays(62);
        }
        $centreId = $data['centre'] ?? null;

        $rows = ScreeningDay::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($q) => $q->whereNull('verification_centre_id')->when($centreId, fn ($w) => $w->orWhere('verification_centre_id', $centreId)))
            ->get();
        $booked = $this->schedule->booked(null, $from, $to);

        $days = [];
        foreach ($rows->groupBy(fn ($d) => $d->date->toDateString()) as $date => $pair) {
            $all = $pair->firstWhere('verification_centre_id', null);
            $own = $centreId ? $pair->firstWhere('verification_centre_id', $centreId) : null;
            $counts = [];
            foreach ($booked as $k => $n) {
                [$c, $d, $slot] = explode('|', $k);
                if ($d === $date && (! $centreId || (int) $c === (int) $centreId)) {
                    $counts[$slot] = ($counts[$slot] ?? 0) + $n;
                }
            }
            $days[] = [
                'date' => $date,
                'all_centres' => $all?->times,
                'centre' => $own?->times, // this centre's own times ([] = closed here); null = follows all centres
                'booked' => (object) $counts,
            ];
        }
        // Bookings on days that are no longer in the calendar still show up, so nobody is lost.
        foreach ($booked as $k => $n) {
            [$c, $d, $slot] = explode('|', $k);
            if ($centreId && (int) $c !== (int) $centreId) {
                continue;
            }
            if (! collect($days)->contains('date', $d)) {
                $days[] = ['date' => $d, 'all_centres' => null, 'centre' => null, 'booked' => (object) [$slot => $n]];
            }
        }

        return [
            'centres' => VerificationCentre::orderBy('name')->get(['id', 'name', 'active']),
            'days' => collect($days)->sortBy('date')->values(),
        ];
    }

    /** Sets (or removes) the times for one date. */
    public function save(Request $r)
    {
        $data = $r->validate([
            'centre_id' => 'nullable|integer|exists:verification_centres,id',
            'date' => 'required|date',
            'remove' => 'boolean',
            'times' => 'array',
            'times.*.start' => 'required|string',
            'times.*.end' => 'required|string',
            'times.*.capacity' => 'required|integer',
        ]);
        $centreId = $data['centre_id'] ?? null;
        $times = ($data['remove'] ?? false) ? null : ($data['times'] ?? []);
        $day = $this->schedule->saveDay($centreId, $data['date'], $times, $r->user()->id);
        Audit::log('screening_day.saved', $day, ['centre_id' => $centreId, 'date' => $data['date'], 'times' => $times]);

        return ['day' => $day];
    }

    /** Opens or closes a range of days on chosen weekdays. */
    public function bulk(Request $r)
    {
        $data = $r->validate([
            'centre_id' => 'nullable|integer|exists:verification_centres,id',
            'from' => 'required|date',
            'to' => 'required|date',
            'weekdays' => 'required|array|min:1',
            'weekdays.*' => 'integer|between:0,6',
            'action' => 'required|in:open,close',
            'times' => 'array',
            'times.*.start' => 'required|string',
            'times.*.end' => 'required|string',
            'times.*.capacity' => 'required|integer',
        ]);
        $res = $this->schedule->bulk(
            $data['centre_id'] ?? null, $data['from'], $data['to'], array_map('intval', $data['weekdays']),
            $data['action'], $data['times'] ?? [], $r->user()->id,
        );
        Audit::log('screening_day.bulk', null, ['request' => $data, 'result' => $res]);

        return $res;
    }
}
