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
        if ($r->boolean('abroad')) {
            return $this->abroad($r);
        }

        return Institution::select(['id', 'name', 'acronym', 'type', 'category', 'state'])
            ->whereNull('country')
            ->where('approved', true)
            ->whereIn('category', Settings::enabledCategories())
            ->when($r->category, fn ($q) => $q->where('category', $r->category))
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$r->q}%")->orWhere('acronym', 'like', "%{$r->q}%")))
            ->when($r->type, fn ($q) => $q->where('type', $r->type))
            ->withCount(['courses' => fn ($q) => $q->where('approved', true)])
            ->orderBy('name')->get();
    }

    /**
     * Universities abroad the student may choose, by the Studying abroad setting: the Board's approved list, or
     * any university on the world list. With about 10,000 universities, at most 50 are returned: search by name
     * or pick a country.
     */
    private function abroad(Request $r)
    {
        $mode = \App\Support\AbroadSettings::mode();
        if ($mode === 'off') {
            return [];
        }
        $q = Institution::select(['id', 'name', 'acronym', 'type', 'category', 'country', 'country_code', 'website'])
            ->whereNotNull('country')
            ->when($mode === 'approved', fn ($q) => $q->where('approved', true))
            ->when($r->country, fn ($q) => $q->where('country_code', $r->country));
        if ($r->filled('q')) {
            $term = trim((string) $r->q);
            $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('country', 'like', "{$term}%"));
        } elseif ($mode === 'any' && ! $r->country) {
            return []; // too many to list: type a name or choose a country
        }
        if ($r->filled('id')) {
            $q->orWhere(fn ($w) => $w->whereKey($r->integer('id'))->whereNotNull('country'));
        }

        return $q->orderBy('name')->limit(50)->get()->map(fn ($i) => $i->toArray() + ['courses_count' => 0]);
    }

    /** Countries with universities students may choose, by the Studying abroad setting. */
    public function abroadCountries()
    {
        $mode = \App\Support\AbroadSettings::mode();
        if ($mode === 'off') {
            return ['mode' => 'off', 'countries' => []];
        }

        return [
            'mode' => $mode,
            'countries' => Institution::whereNotNull('country')->when($mode === 'approved', fn ($q) => $q->where('approved', true))
                ->selectRaw('country_code as code, max(country) as name, count(*) as count')->groupBy('country_code')->orderBy('name')->get(),
        ];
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
