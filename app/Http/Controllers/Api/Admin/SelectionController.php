<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lga;
use App\Models\ScholarshipProgramme;
use App\Services\SelectionService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SelectionController extends Controller
{
    public function __construct(private SelectionService $selection) {}

    private function programme(): ScholarshipProgramme
    {
        return ScholarshipProgramme::active() ?? abort(404, 'There is no active scholarship programme.');
    }

    public function show()
    {
        $p = $this->programme();
        $preview = $this->selection->preview($p);

        return [
            'programme' => $p->only(['id', 'name', 'session']),
            'rules' => $preview['rules'],
            'eligibility' => array_merge(\App\Services\EligibilityService::defaultRules(), $p->eligibility_rules ?? []),
            'lgas' => Lga::orderBy('name')->get(['id', 'name']),
            'summary' => $preview['summary'],
            'by_lga' => $preview['by_lga'],
            'rows' => $preview['rows']->values(),
        ];
    }

    public function rules()
    {
        $p = $this->programme();

        return ['rules' => $p->selectionRules(), 'lgas' => Lga::orderBy('name')->get(['id', 'name'])];
    }

    public function saveRules(Request $r)
    {
        $data = $r->validate([
            'jamb_weight' => 'required|numeric|min:0|max:100',
            'ssce_weight' => 'required|numeric|min:0|max:100',
            'total_awards' => 'required|integer|min:1|max:100000',
            'lga_quota' => 'required|in:none,equal,custom',
            'lga_quota_custom' => 'nullable|array',
            'lga_quota_custom.*' => 'integer|min:0',
            'priorities.female.enabled' => 'boolean',
            'priorities.female.points' => 'numeric|min:0|max:50',
            'priorities.courses.enabled' => 'boolean',
            'priorities.courses.points' => 'numeric|min:0|max:50',
            'priorities.courses.list' => 'array',
            'priorities.courses.list.*' => 'string|max:150',
            'priorities.bauchi_institution.enabled' => 'boolean',
            'priorities.bauchi_institution.points' => 'numeric|min:0|max:50',
        ]);
        if ((float) $data['jamb_weight'] + (float) $data['ssce_weight'] != 100) {
            throw ValidationException::withMessages(['jamb_weight' => 'The JAMB and SSCE weights must add up to 100.']);
        }
        if ($data['lga_quota'] === 'custom' && array_sum($data['lga_quota_custom'] ?? []) > $data['total_awards']) {
            throw ValidationException::withMessages(['lga_quota_custom' => 'The LGA places add up to more than the number of awards.']);
        }
        $p = $this->programme();
        $p->update(['selection_rules' => $data]);
        Audit::log('selection.rules_saved', $p, $data);

        return $p->fresh()->selectionRules();
    }

    public function confirm(Request $r)
    {
        return ['selected' => $this->selection->confirm($this->programme(), $r->user())];
    }

    public function approve(Request $r)
    {
        return ['awarded' => $this->selection->approveAwards($this->programme(), $r->user())];
    }

    /** Plain-language criteria for the student portal. */
    public static function publicSummary(ScholarshipProgramme $p): array
    {
        $rules = $p->selectionRules();
        $elig = array_merge(\App\Services\EligibilityService::defaultRules(), $p->eligibility_rules ?? []);
        $pr = collect($rules['priorities'])->filter(fn ($x) => $x['enabled'] ?? false);

        return [
            'total_awards' => (int) $rules['total_awards'],
            'jamb_weight' => (float) $rules['jamb_weight'],
            'ssce_weight' => (float) $rules['ssce_weight'],
            // An equal split with fewer awards than LGAs guarantees nothing, so it reads as merit only.
            'lga_quota' => $rules['lga_quota'] === 'equal' && (int) $rules['total_awards'] < Lga::count() ? 'none' : $rules['lga_quota'],
            'min_jamb_score' => $elig['min_jamb_score'] ?? null,
            'ssce_min_credits' => $elig['ssce_min_credits'] ?? null,
            'ssce_required_subjects' => $elig['ssce_required_subjects'] ?? [],
            'priorities' => array_values(array_filter([
                $pr->has('female') ? 'Female students: +'.$pr['female']['points'].' points' : null,
                $pr->has('courses') ? 'Priority courses ('.implode(', ', $pr['courses']['list']).'): +'.$pr['courses']['points'].' points' : null,
                $pr->has('bauchi_institution') ? 'Studying at an institution in Bauchi State: +'.$pr['bauchi_institution']['points'].' points' : null,
            ])),
        ];
    }
}
