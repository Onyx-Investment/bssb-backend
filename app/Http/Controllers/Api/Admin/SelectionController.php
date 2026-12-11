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
            'continuing' => $this->continuing($p),
            'second_approval' => \App\Support\AwardSettings::secondApproval(),
        ];
    }

    /** Existing scholars in this session: waiting for confirmation (eligible), confirmed (awarded) or still being checked. */
    private function continuing(ScholarshipProgramme $p): array
    {
        // Continuing scholars, and students already in school who say they are and are waiting for an officer.
        $apps = \App\Models\Application::where('scholarship_programme_id', $p->id)->where('applicant_type', 'existing')
            ->whereNotIn('status', ['draft', 'withdrawn'])
            ->with(['student:id,surname,first_name,other_names,lga_id,source,payment_stopped_at,payment_stop_reason,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by', 'student.lga:id,name', 'student.scholarshipAdmission.institution:id,name,acronym,country', 'programme:id,session'])
            ->orderBy('id')->get()
            ->filter(fn ($a) => \App\Support\ContinuingScholars::isContinuing($a) || $a->scholar_claim === 'declared')->values();
        $results = \App\Models\AcademicResult::whereIn('student_id', $apps->pluck('student_id'))->where('for_session', $p->session)->get()->keyBy('student_id');

        return [
            'everyone_competes' => \App\Support\ContinuingScholars::everyoneCompetes(),
            'counts' => ['claims' => $apps->filter(fn ($a) => ! \App\Support\ContinuingScholars::isContinuing($a))->count(),
                'waiting' => $apps->filter(fn ($a) => in_array($a->status, \App\Services\SelectionService::CONTINUING_READY, true) && \App\Support\ContinuingScholars::isContinuing($a))->count(), 'awarded' => $apps->where('status', 'awarded')->count(), 'in_review' => $apps->whereNotIn('status', [...\App\Services\SelectionService::CONTINUING_READY, 'awarded'])->count()],
            'rows' => $apps->map(fn ($a) => [
                'application_id' => $a->id, 'reference' => $a->reference, 'status' => $a->status,
                'continuing' => \App\Support\ContinuingScholars::isContinuing($a),
                'continuing_reason' => \App\Support\ContinuingScholars::reason($a),
                'claim' => $a->scholar_claim,
                'name' => $a->student->full_name, 'lga' => $a->student->lga?->name,
                'payment_stop' => \App\Services\PaymentStopService::of($a->student),
                'institution' => $a->student->scholarshipAdmission?->institution?->name,
                'abroad' => (bool) $a->student->scholarshipAdmission?->institution?->country,
                'school_id_number' => $a->student->scholarshipAdmission?->school_id_number,
                'result' => ($res = $results->get($a->student_id)) ? ['cgpa' => (float) $res->cgpa, 'scale' => (float) $res->scale, 'standing' => $res->standing()] : null,
            ])->values(),
        ];
    }

    public function awardContinuing(Request $r)
    {
        $data = $r->validate(['application_ids' => 'required|array|min:1', 'application_ids.*' => 'integer']);

        return ['awarded' => $this->selection->awardContinuing($this->programme(), $data['application_ids'], $r->user())];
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
            'in_school.mode' => 'nullable|in:shared,separate',
            'in_school.places' => 'nullable|integer|min:0|max:100000',
        ]);
        $data['in_school'] = ['mode' => $data['in_school']['mode'] ?? 'shared', 'places' => (int) ($data['in_school']['places'] ?? 0)];
        if ($data['in_school']['mode'] === 'separate' && $data['in_school']['places'] > $data['total_awards']) {
            throw ValidationException::withMessages(['in_school.places' => 'Places for students already in school cannot be more than the number of awards.']);
        }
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
        $direct = ! \App\Support\AwardSettings::secondApproval();
        $n = $this->selection->confirm($this->programme(), $r->user());

        return ['selected' => $n, 'awarded' => $direct ? $n : 0, 'second_approval' => ! $direct];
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
            'in_school' => ['mode' => $rules['in_school']['mode'] ?? 'shared', 'places' => (int) ($rules['in_school']['places'] ?? 0)],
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
