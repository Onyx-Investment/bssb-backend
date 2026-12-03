<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lga;
use App\Models\SenatorialDistrict;
use App\Support\Normalizer;
use Illuminate\Support\Facades\DB;

/**
 * Reference view of Bauchi State's senatorial districts, LGAs and wards, with how many students
 * (tertiary and secondary) come from each ward.
 *
 * Most register records carry the ward as typed text, so students are counted against a listed ward
 * when their ward is linked to it or their typed ward name matches it (ignoring case, spaces and
 * punctuation) in the same LGA. Typed names that match no listed ward are reported per LGA.
 */
class GeographyController extends Controller
{
    public function index()
    {
        $lgas = Lga::with(['wards' => fn ($q) => $q->orderBy('name')])->orderBy('name')->get();

        // [lga_id][ward key] => count, for tertiary students and secondary pupils.
        $tertiary = $this->counts('students', true);
        $secondary = $this->counts('secondary_pupils', false);

        $districts = SenatorialDistrict::orderBy('name')->get()->map(function ($d) use ($lgas, $tertiary, $secondary) {
            $rows = $lgas->where('senatorial_district_id', $d->id)->values()->map(function ($lga) use ($tertiary, $secondary) {
                $t = $tertiary[$lga->id] ?? [];
                $s = $secondary[$lga->id] ?? [];
                $listed = [];
                $wards = $lga->wards->map(function ($w) use (&$t, &$s, &$listed) {
                    $key = Normalizer::key($w->name);
                    $listed[$key] = true;
                    $students = ($t['id:'.$w->id] ?? 0) + ($t['name:'.$key] ?? 0);
                    $pupils = $s['name:'.$key] ?? 0;

                    return ['id' => $w->id, 'name' => $w->name, 'students' => $students, 'pupils' => $pupils];
                })->values();

                // Typed ward names that match no listed ward.
                $unlisted = collect($t['labels'] ?? [])
                    ->filter(fn ($label, $key) => ! isset($listed[$key]))
                    ->map(fn ($label, $key) => ['name' => $label, 'students' => $t['name:'.$key] ?? 0])
                    ->sortByDesc('students')->values();

                return [
                    'id' => $lga->id, 'name' => $lga->name, 'code' => $lga->code,
                    'wards' => $wards,
                    'students' => array_sum(array_filter($t, 'is_int')),
                    'pupils' => array_sum(array_filter($s, 'is_int')),
                    'unlisted' => ['wards' => $unlisted->count(), 'students' => $unlisted->sum('students'), 'top' => $unlisted->take(8)->all()],
                ];
            });

            return ['id' => $d->id, 'name' => $d->name, 'lgas' => $rows];
        })->values();

        return [
            'districts' => $districts,
            'totals' => ['districts' => $districts->count(), 'lgas' => $lgas->count(), 'wards' => $lgas->sum(fn ($l) => $l->wards->count())],
        ];
    }

    /** @return array<int, array<string, int|array<string, string>>> counts per LGA, keyed 'id:<ward id>' or 'name:<normalised name>', plus 'labels' */
    private function counts(string $table, bool $hasWardId): array
    {
        $cols = $hasWardId ? ['lga_id', 'ward_id', 'ward_name'] : ['lga_id', 'ward_name'];
        $out = [];
        DB::table($table)->whereNotNull('lga_id')->select($cols)->selectRaw('count(*) as n')->groupBy($cols)->orderBy('lga_id')
            ->each(function ($r) use (&$out) {
                $bucket = &$out[$r->lga_id];
                if (! empty($r->ward_id)) {
                    $bucket['id:'.$r->ward_id] = ($bucket['id:'.$r->ward_id] ?? 0) + $r->n;
                } elseif (($key = Normalizer::key($r->ward_name)) !== '') {
                    $bucket['name:'.$key] = ($bucket['name:'.$key] ?? 0) + $r->n;
                    $bucket['labels'][$key] ??= trim($r->ward_name);
                } else {
                    $bucket['none'] = ($bucket['none'] ?? 0) + $r->n;
                }
            });

        return $out;
    }
}
