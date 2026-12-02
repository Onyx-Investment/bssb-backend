<?php

namespace App\Http\Controllers\Api\Admin\Secondary;

use App\Rules\ExamNumber;
use App\Rules\JambRegNo;
use App\Rules\NigerianPhone;
use App\Rules\PersonName;
use App\Rules\PlaceName;
use App\Http\Controllers\Controller;
use App\Models\SecondarySchool;
use App\Services\Banking\BankAccountService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Secondary schools that receive fees for scholarship pupils. */
class SchoolController extends Controller
{
    public function index(Request $r)
    {
        $lgas = $r->user()->scopedLgaIds();

        return SecondarySchool::with('lga:id,name')
            ->withCount(['pupils as pupils_count' => fn ($q) => $q->whereIn('status', ['nominated', 'approved'])])
            ->withCount(['pupils as approved_count' => fn ($q) => $q->where('status', 'approved')])
            ->when($lgas !== null && ! $r->boolean('all'), fn ($q) => $q->whereIn('lga_id', $lgas))
            ->when($r->lga_id, fn ($q) => $q->where('lga_id', $r->lga_id))
            ->when($r->q, fn ($q) => $q->where('name', 'like', '%'.$r->q.'%'))
            ->when($r->boolean('active_only'), fn ($q) => $q->where('active', true))
            ->orderBy('name')->paginate((int) $r->query('per_page', 50))
            ->through(fn (SecondarySchool $s) => $s->toArray() + ['bank' => $s->bankSummary()]);
    }

    public function save(Request $r, ?SecondarySchool $school = null)
    {
        $data = $r->validate([
            'name' => ['required', 'string', 'max:200', new PlaceName, Rule::unique('secondary_schools')->where('lga_id', $r->lga_id)->ignore($school?->id)],
            'lga_id' => 'required|exists:lgas,id',
            'address' => 'nullable|string|max:300',
            'ownership' => 'required|in:'.implode(',', array_keys(SecondarySchool::OWNERSHIP)),
            'principal_name' => ['nullable', 'string', 'max:150', new PersonName],
            'phone' => ['nullable', new NigerianPhone],
            'email' => 'nullable|email|max:150',
            'active' => 'boolean',
        ]);
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array((int) $data['lga_id'], $lgas, true), 403, 'This LGA is outside your area.');
        $school = $school ? tap($school)->update($data) : SecondarySchool::create($data + ['created_by' => $r->user()->id]);
        Audit::log('secondary.school_saved', $school);

        return $school->load('lga:id,name')->toArray() + ['bank' => $school->bankSummary()];
    }

    public function saveBank(Request $r, SecondarySchool $school, BankAccountService $banks)
    {
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);
        // A school account is usually in the school's name; the check compares with the main words of its name.
        $words = collect(preg_split('/\s+/', $school->name))->reject(fn ($w) => in_array(mb_strtoupper($w), ['GOVERNMENT', 'GOVT', 'SECONDARY', 'SCHOOL', 'DAY', 'JUNIOR', 'SENIOR', 'COLLEGE', 'GSS', 'GDSS', 'GJSS'], true))->values()->all();

        return $banks->saveForOwner($school, $data, $words ?: [$school->name], true, $r->user());
    }
}
