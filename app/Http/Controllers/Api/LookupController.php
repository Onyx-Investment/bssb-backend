<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\ScholarshipProgramme;
use App\Models\VerificationCentre;
use App\Support\Settings;
use Illuminate\Http\Request;

class LookupController extends Controller
{
    public function banks(\App\Services\Banking\BankDirectory $banks)
    {
        return $banks->options();
    }

    /** The software's name, for both portals (public: the login pages show it). */
    public function branding()
    {
        return response()->json(\App\Support\Branding::all())->header('Cache-Control', 'public, max-age=60');
    }

    public function programme()
    {
        $p = ScholarshipProgramme::active('tertiary');

        return [
            'programme' => $p?->only(['id', 'name', 'code', 'year', 'session', 'opens_at', 'closes_at']),
            'selection' => $p ? \App\Http\Controllers\Api\Admin\SelectionController::publicSummary($p) : null,
            'guardian_consent' => \App\Support\ConsentSettings::required(),
        ];
    }

    public function lgas()
    {
        return Lga::with('wards:id,lga_id,name')->orderBy('name')->get(['id', 'name', 'code']);
    }

    public function institutions(Request $r)
    {
        return Institution::select(['id', 'name', 'acronym', 'type', 'category', 'state'])
            ->where('approved', true)
            ->whereIn('category', Settings::enabledCategories())
            ->when($r->category, fn ($q) => $q->where('category', $r->category))
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$r->q}%")->orWhere('acronym', 'like', "%{$r->q}%")))
            ->when($r->type, fn ($q) => $q->where('type', $r->type))
            ->withCount(['courses' => fn ($q) => $q->where('approved', true)])
            ->orderBy('name')->get();
    }

    public function courses(Institution $institution)
    {
        return Course::where('institution_id', $institution->id)->where('approved', true)
            ->orderBy('name')->get(['id', 'name', 'faculty', 'department', 'duration_years']);
    }

    public function centres()
    {
        return VerificationCentre::where('active', true)->with('lga:id,name')->orderBy('name')
            ->get(['id', 'name', 'address', 'lga_id', 'daily_capacity']);
    }

    /** Available dates for a centre over the next 30 days (weekdays only), with remaining capacity per slot. */
    /** Open days and times at a centre, from tomorrow, as set on the Screening dates page. */
    public function slots(VerificationCentre $centre, \App\Services\ScreeningSchedule $schedule)
    {
        $from = \Carbon\CarbonImmutable::tomorrow();

        return $schedule->openDays($centre, $from, $from->addYear());
    }
}
