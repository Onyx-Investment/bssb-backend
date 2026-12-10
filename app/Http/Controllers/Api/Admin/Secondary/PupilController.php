<?php

namespace App\Http\Controllers\Api\Admin\Secondary;

use App\Rules\ExamNumber;
use App\Rules\JambRegNo;
use App\Rules\NigerianPhone;
use App\Rules\PersonName;
use App\Rules\PlaceName;
use App\Http\Controllers\Controller;
use App\Models\Lga;
use App\Models\SecondaryPupil;
use App\Models\SecondaryPupilDocument;
use App\Models\SecondarySchool;
use App\Services\Banking\BankAccountService;
use App\Services\SecondaryService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/** Secondary school students on the scholarship: list, enrol, documents, checks, accounts, who is paid, approve. */
class PupilController extends Controller
{
    public function __construct(private SecondaryService $service) {}

    private function scoped(Request $r)
    {
        $lgas = $r->user()->scopedLgaIds();

        return SecondaryPupil::query()->when($lgas !== null, fn ($q) => $q->whereIn('lga_id', $lgas));
    }

    private function authorizeLga(Request $r, int $lgaId): void
    {
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($lgaId, $lgas, true), 403, 'This student is outside your LGA.');
    }

    public function options()
    {
        return [
            'classes' => SecondaryPupil::CLASSES,
            'income' => SecondaryPupil::INCOME,
            'reasons' => SecondaryPupil::REASONS,
            'statuses' => SecondaryPupil::STATUSES,
            'document_kinds' => SecondaryPupilDocument::KINDS,
            'ownership' => SecondarySchool::OWNERSHIP,
            'checks' => SecondaryPupil::CHECKS,
            'pay_to' => SecondaryPupil::PAY_TO,
            'relationships' => ['mother' => 'Mother', 'father' => 'Father', 'grandparent' => 'Grandparent', 'uncle_aunt' => 'Uncle or aunt', 'sibling' => 'Older sibling', 'guardian' => 'Other guardian'],
        ];
    }

    public function index(Request $r)
    {
        return $this->scoped($r)->with(['school:id,name', 'lga:id,name', 'nominator:id,name', 'screening'])
            ->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->when($r->lga_id, fn ($q) => $q->where('lga_id', $r->lga_id))
            ->when($r->school_id, fn ($q) => $q->where('secondary_school_id', $r->school_id))
            ->when($r->class_level, fn ($q) => $q->where('class_level', $r->class_level))
            ->when($r->q, fn ($q) => $q->search($r->q))
            ->latest()->paginate(50)
            ->through(fn (SecondaryPupil $p) => $p->only(['id', 'reference', 'full_name', 'gender', 'class_level', 'status', 'guardian_name', 'guardian_phone', 'household_income', 'created_at'])
                + ['school' => $p->school?->name, 'lga' => $p->lga?->name, 'nominated_by' => $p->nominator?->name, 'has_guardian_account' => $p->hasBankAccount(),
                    'screening' => $p->screening?->status ?? 'not_started', 'screening_done' => (bool) $p->screening?->complete(),
                    'checks_done' => collect($p->checkList())->where('status', 'verified')->count(), 'checks_total' => count(SecondaryPupil::CHECKS)]);
    }

    private function rules(): array
    {
        return [
            'secondary_school_id' => ['required', Rule::exists('secondary_schools', 'id')->where('active', true)],
            'class_level' => 'required|in:'.implode(',', SecondaryPupil::CLASSES),
            'admission_number' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\/\-]+$/'],
            'surname' => ['required', 'string', 'max:80', new PersonName],
            'first_name' => ['required', 'string', 'max:80', new PersonName],
            'other_names' => ['nullable', 'string', 'max:120', new PersonName],
            'gender' => 'required|in:male,female',
            'date_of_birth' => 'nullable|date|before:today|after:'.now()->subYears(25)->toDateString(),
            'lga_id' => 'required|exists:lgas,id',
            'ward_name' => ['nullable', 'string', 'max:120', new PlaceName],
            'community' => ['nullable', 'string', 'max:120', new PlaceName],
            'address' => 'nullable|string|max:300',
            'guardian_name' => ['required', 'string', 'max:150', new PersonName],
            'guardian_relationship' => 'required|string|max:30',
            'guardian_phone' => ['nullable', new NigerianPhone],
            'guardian_occupation' => ['nullable', 'string', 'max:120', new PlaceName],
            'household_size' => 'nullable|integer|min:1|max:60',
            'household_income' => 'required|in:'.implode(',', array_keys(SecondaryPupil::INCOME)),
            'indigence_reasons' => 'required|array|min:1',
            'indigence_reasons.*' => 'in:'.implode(',', array_keys(SecondaryPupil::REASONS)),
            'indigence_note' => 'nullable|string|max:2000',
            'annual_fee' => 'nullable|numeric|min:0|max:10000000',
        ];
    }

    private function clean(array $data): array
    {
        foreach (['surname', 'first_name', 'other_names', 'guardian_name'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = mb_convert_case(trim(preg_replace('/\s+/', ' ', $data[$k])), MB_CASE_TITLE);
            }
        }
        if (in_array('other', $data['indigence_reasons'] ?? [], true) && empty(trim($data['indigence_note'] ?? ''))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['indigence_note' => 'Explain the family\'s situation in the note.']);
        }

        return $data;
    }

    public function store(Request $r)
    {
        $data = $this->clean($r->validate($this->rules(), ['admission_number.regex' => 'The admission number can only contain letters, digits, / and -.']));
        $this->authorizeLga($r, (int) $data['lga_id']);
        $pupil = $this->service->nominate($data, $r->user());

        return response()->json($this->payload($r, $pupil), 201);
    }

    public function update(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $this->clean($r->validate($this->rules(), ['admission_number.regex' => 'The admission number can only contain letters, digits, / and -.']));
        $this->service->update($pupil, $data);

        return $this->payload($r, $pupil->fresh());
    }

    public function show(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        Audit::access('secondary_pupil', $pupil->id, 'view');

        return $this->payload($r, $pupil);
    }

    private function payload(Request $r, SecondaryPupil $pupil): array
    {
        $pupil->load(['school.lga:id,name', 'lga:id,name', 'documents', 'nominator:id,name', 'approver:id,name', 'payments.round:id,name', 'ownAccount', 'screening.fingerprints:id,secondary_screening_id,finger,quality']);
        $sign = fn (SecondaryPupilDocument $d) => \App\Support\FileUrl::temporary('files.pupil_document', now()->addMinutes(10), ['document' => $d->id]);

        return [
            // array_merge, not +, so the names replace the id columns of the same name.
            'pupil' => array_merge($pupil->makeHidden(['documents', 'payments', 'school', 'lga', 'nominator', 'approver', 'ownAccount', 'screening', 'checks'])->toArray(), [
                'school' => $pupil->school?->only(['id', 'name']) + ['lga' => $pupil->school?->lga?->name, 'bank' => $pupil->school?->bankSummary()],
                'lga' => $pupil->lga?->name,
                'nominated_by' => $pupil->nominator?->name,
                'approved_by' => $pupil->approver?->name,
                'photo_url' => ($d = $pupil->documents->firstWhere('kind', 'passport')) ? $sign($d) : null,
            ]),
            'guardian_bank' => $pupil->bankSummary(),
            'own_bank' => $pupil->ownAccount?->bankSummary(),
            'checks' => $pupil->checkList(),
            'screening' => $pupil->screening ? $pupil->screening->only(['status', 'photo_band', 'liveness_passed', 'photo_taken_at', 'enrolled_at', 'exceptions', 'dedup_result', 'duplicate_note'])
                + ['fingers' => $pupil->screening->fingerprints->pluck('finger'), 'photo_url' => $pupil->screening->photo_path ? \App\Support\FileUrl::temporary('files.secondary_screening', now()->addMinutes(10), ['pupil' => $pupil->id]) : null] : null,
            'pay_to_label' => SecondaryPupil::PAY_TO[$pupil->pay_to] ?? 'Follows the payment round',
            'documents' => $pupil->documents->map(fn ($d) => $d->only(['id', 'kind', 'original_name', 'mime', 'size', 'created_at']) + ['url' => $sign($d), 'label' => SecondaryPupilDocument::KINDS[$d->kind] ?? $d->kind]),
            'blockers' => $this->service->approvalBlockers($pupil),
            'can_approve' => $pupil->status === 'nominated' && $r->user()->hasAnyRole(['supervisor', 'super_admin']) && ($pupil->nominated_by !== $r->user()->id || $r->user()->canApproveOwn()),
            'own_enrolment' => $pupil->nominated_by === $r->user()->id,
            'payments' => $pupil->payments->map(fn ($p) => ['id' => $p->id, 'round' => $p->round?->name, 'payee' => $p->payee, 'purpose' => $p->purpose, 'amount' => $p->amount, 'status' => $p->status, 'paid_at' => $p->paid_at]),
        ];
    }

    public function upload(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $r->validate([
            'kind' => 'required|in:'.implode(',', array_keys(SecondaryPupilDocument::KINDS)),
            'file' => 'required|file|max:'.config('bsguss.documents.max_kb', 2048).'|mimes:pdf,jpg,jpeg,png',
        ]);
        $this->service->addDocument($pupil, $data['kind'], $data['file'], $r->user());

        return $this->payload($r, $pupil->fresh());
    }

    public function saveBank(Request $r, SecondaryPupil $pupil, BankAccountService $banks)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);
        $banks->saveForOwner($pupil, $data, explode(' ', $pupil->guardian_name), false, $r->user());
        app(\App\Services\FinanceService::class)->refreshSecondaryPayees($pupil);

        return $this->payload($r, $pupil->fresh());
    }

    public function saveOwnBank(Request $r, SecondaryPupil $pupil, BankAccountService $banks)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);
        $account = $pupil->ownAccount()->firstOrNew([]);
        $account->secondary_pupil_id = $pupil->id;
        $banks->saveForOwner($account, $data, [$pupil->surname, $pupil->first_name, $pupil->other_names], false, $r->user());
        app(\App\Services\FinanceService::class)->refreshSecondaryPayees($pupil);

        return $this->payload($r, $pupil->fresh());
    }

    public function setCheck(Request $r, SecondaryPupil $pupil, string $type)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $r->validate(['status' => 'required|in:pending,verified,query', 'reason' => 'nullable|string|max:500']);
        $this->service->setCheck($pupil, $type, $data['status'], $data['reason'] ?? null, $r->user());

        return $this->payload($r, $pupil->fresh());
    }

    public function setPayTo(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil->lga_id);
        $data = $r->validate(['pay_to' => 'nullable|in:'.implode(',', array_keys(SecondaryPupil::PAY_TO))]);
        $this->service->setPayTo($pupil, $data['pay_to'] ?? null, $r->user());

        return $this->payload($r, $pupil->fresh());
    }

    public function approve(Request $r, SecondaryPupil $pupil)
    {
        $this->service->approve($pupil, $r->user(), $r->validate(['note' => 'nullable|string|max:500'])['note'] ?? null);

        return $this->payload($r, $pupil->fresh());
    }

    public function reject(Request $r, SecondaryPupil $pupil)
    {
        $this->service->reject($pupil, $r->user(), $r->validate(['reason' => 'required|string|max:500'])['reason']);

        return $this->payload($r, $pupil->fresh());
    }

    public function withdraw(Request $r, SecondaryPupil $pupil)
    {
        $this->service->withdraw($pupil, $r->user(), $r->validate(['reason' => 'required|string|max:500'])['reason']);

        return $this->payload($r, $pupil->fresh());
    }

    /** Secondary dashboard numbers. */
    public function stats(Request $r)
    {
        $q = fn () => $this->scoped($r);

        return [
            'by_status' => $q()->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'by_class' => $q()->where('status', 'approved')->selectRaw('class_level, count(*) c')->groupBy('class_level')->pluck('c', 'class_level'),
            'by_gender' => $q()->where('status', 'approved')->selectRaw('gender, count(*) c')->groupBy('gender')->pluck('c', 'gender'),
            'by_lga' => Lga::orderBy('name')->get(['id', 'name'])->map(fn ($l) => [
                'lga' => $l->name,
                'nominated' => $q()->where('lga_id', $l->id)->where('status', 'nominated')->count(),
                'approved' => $q()->where('lga_id', $l->id)->where('status', 'approved')->count(),
            ])->filter(fn ($x) => $x['nominated'] + $x['approved'] > 0)->values(),
            'schools' => SecondarySchool::where('active', true)->count(),
            'schools_without_account' => SecondarySchool::where('active', true)->whereNull('account_last4')->whereHas('pupils', fn ($p) => $p->where('status', 'approved'))->count(),
            'programme' => \App\Models\ScholarshipProgramme::active('secondary')?->only(['id', 'name', 'session', 'budget']),
        ];
    }
}
