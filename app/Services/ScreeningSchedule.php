<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\ScreeningDay;
use App\Models\VerificationCentre;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The screening exercise calendar set by the supervisor or super admin.
 *
 * A day with no centre applies to every centre. A centre's own day for the same date replaces it for that
 * centre only; with no times it closes the centre that day. Each time has its own capacity (students per
 * time at one centre). An appointment stores the time as "09:00-10:00" in its slot column.
 */
class ScreeningSchedule
{
    public const ACTIVE = ['booked', 'checked_in', 'completed'];

    public static function key(array $t): string
    {
        return "{$t['start']}-{$t['end']}";
    }

    /** Checks and tidies a list of times: HH:MM, start before end, no repeats, sorted. */
    public static function cleanTimes(array $times): array
    {
        $out = [];
        foreach ($times as $i => $t) {
            $start = (string) ($t['start'] ?? '');
            $end = (string) ($t['end'] ?? '');
            $cap = (int) ($t['capacity'] ?? 0);
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end)) {
                throw ValidationException::withMessages(["times.$i" => 'Enter times as HH:MM, e.g. 09:00.']);
            }
            if ($start >= $end) {
                throw ValidationException::withMessages(["times.$i" => "The time $start-$end ends before it starts."]);
            }
            if ($cap < 1 || $cap > 2000) {
                throw ValidationException::withMessages(["times.$i" => 'Capacity must be between 1 and 2000 students.']);
            }
            $key = "$start-$end";
            if (isset($out[$key])) {
                throw ValidationException::withMessages(["times.$i" => "$start-$end is listed twice."]);
            }
            $out[$key] = ['start' => $start, 'end' => $end, 'capacity' => $cap];
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * The days and times one centre is open from $from to $to (inclusive), with places left.
     *
     * @return array<int, array{date: string, slots: array<int, array{slot: string, start: string, end: string, capacity: int, remaining: int}>}>
     */
    public function openDays(VerificationCentre $centre, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = ScreeningDay::whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($q) => $q->whereNull('verification_centre_id')->orWhere('verification_centre_id', $centre->id))
            ->orderBy('date')->get();
        $booked = $this->booked($centre->id, $from, $to);

        $days = [];
        foreach ($rows->groupBy(fn ($d) => $d->date->toDateString()) as $date => $pair) {
            $day = $pair->firstWhere('verification_centre_id', $centre->id) ?? $pair->first();
            $slots = [];
            foreach ($day->times as $t) {
                $k = self::key($t);
                $slots[] = ['slot' => $k, 'start' => $t['start'], 'end' => $t['end'], 'capacity' => (int) $t['capacity'], 'remaining' => max(0, (int) $t['capacity'] - ($booked["$date|$k"] ?? 0))];
            }
            if ($slots) {
                $days[] = ['date' => $date, 'slots' => $slots];
            }
        }

        return $days;
    }

    /** The times a centre has on one date (its own day, else the all-centres day), or [] when closed. */
    public function timesFor(int $centreId, string $date): array
    {
        $rows = ScreeningDay::whereDate('date', $date)
            ->where(fn ($q) => $q->whereNull('verification_centre_id')->orWhere('verification_centre_id', $centreId))->get();
        $day = $rows->firstWhere('verification_centre_id', $centreId) ?? $rows->first();

        return $day?->times ?? [];
    }

    /** Active bookings per "date|slot" at one centre, or at each centre ("centre|date|slot") when $centreId is null. */
    public function booked(?int $centreId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Appointment::whereBetween('appointment_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('status', self::ACTIVE)
            ->when($centreId, fn ($q) => $q->where('verification_centre_id', $centreId))
            ->selectRaw('verification_centre_id, appointment_date, slot, count(*) as c')
            ->groupBy('verification_centre_id', 'appointment_date', 'slot')->get()
            ->mapWithKeys(fn ($r) => [($centreId ? '' : $r->verification_centre_id.'|').$r->appointment_date->toDateString().'|'.$r->slot => (int) $r->c]);
    }

    /**
     * Saves the times for one date (a centre, or every centre when $centreId is null). Refuses a change that
     * would leave booked students without a place: a time they booked removed, or capacity below the bookings.
     * $times null removes the day (for a centre: it follows the all-centres day again).
     */
    public function saveDay(?int $centreId, string $date, ?array $times, ?int $userId): ?ScreeningDay
    {
        $d = CarbonImmutable::parse($date);
        if ($d->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['date' => 'Past days cannot be changed.']);
        }
        $times = $times === null ? null : self::cleanTimes($times);

        // Which centres take their times from this row, and what each would have afterwards.
        $affected = $this->centresUsing($centreId, $d->toDateString());
        $booked = $this->booked(null, $d, $d);
        foreach ($affected as $cid) {
            $after = $times;
            if ($after === null) {
                $after = $centreId ? (ScreeningDay::whereNull('verification_centre_id')->whereDate('date', $d)->first()?->times ?? []) : [];
            }
            $caps = collect($after)->mapWithKeys(fn ($t) => [self::key($t) => (int) $t['capacity']]);
            foreach ($booked as $k => $n) {
                [$c, $day, $slot] = explode('|', $k);
                if ((int) $c !== $cid) {
                    continue;
                }
                $label = $d->format('D j M').', '.$slot;
                if (! $caps->has($slot)) {
                    $centre = VerificationCentre::find($cid)?->name;
                    throw ValidationException::withMessages(['times' => "$n student(s) are booked at $centre for $label. Keep that time, or move their bookings first."]);
                }
                if ($caps[$slot] < $n) {
                    throw ValidationException::withMessages(['times' => "$n student(s) are already booked for $label; capacity cannot go below that."]);
                }
            }
        }

        $where = ['verification_centre_id' => $centreId, 'date' => $d->toDateString()];
        $existing = ScreeningDay::where('verification_centre_id', $centreId)->whereDate('date', $d)->first();
        if ($times === null || ($times === [] && $centreId === null)) {
            $existing?->delete();

            return null;
        }
        if ($existing) {
            $existing->update(['times' => $times, 'updated_by' => $userId]);

            return $existing;
        }

        return ScreeningDay::create($where + ['times' => $times, 'updated_by' => $userId]);
    }

    /** Active centres whose times on $date come from the row for $centreId (null: the all-centres row). */
    private function centresUsing(?int $centreId, string $date): array
    {
        if ($centreId) {
            return [$centreId];
        }
        $own = ScreeningDay::whereNotNull('verification_centre_id')->whereDate('date', $date)->pluck('verification_centre_id')->all();

        return VerificationCentre::whereNotIn('id', $own)->pluck('id')->all();
    }

    /**
     * Opens (or closes) many days at once: every date from $from to $to on the chosen weekdays
     * (0 = Sunday … 6 = Saturday). Days that cannot change because of bookings are skipped and reported.
     *
     * @return array{changed: int, skipped: array<int, array{date: string, reason: string}>}
     */
    public function bulk(?int $centreId, string $from, string $to, array $weekdays, string $action, array $times, ?int $userId): array
    {
        $a = CarbonImmutable::parse($from);
        $b = CarbonImmutable::parse($to);
        if ($b->lt($a)) {
            throw ValidationException::withMessages(['to' => 'The end date is before the start date.']);
        }
        if ($a->diffInDays($b) > 366) {
            throw ValidationException::withMessages(['to' => 'Choose at most a year at a time.']);
        }
        if ($a->lt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['from' => 'Start from today or later.']);
        }
        if ($action === 'open') {
            $times = self::cleanTimes($times);
            if (! $times) {
                throw ValidationException::withMessages(['times' => 'Add at least one time.']);
            }
        }
        $changed = 0;
        $skipped = [];
        foreach (CarbonPeriod::create($a, $b) as $d) {
            if (! in_array($d->dayOfWeek, $weekdays, true)) {
                continue;
            }
            try {
                // Closing: the all-centres day is removed; a centre gets an empty day (closed there).
                $this->saveDay($centreId, $d->toDateString(), $action === 'open' ? $times : ($centreId ? [] : null), $userId);
                $changed++;
            } catch (ValidationException $e) {
                $skipped[] = ['date' => $d->toDateString(), 'reason' => collect($e->errors())->flatten()->first()];
            }
        }

        return ['changed' => $changed, 'skipped' => $skipped];
    }
}
