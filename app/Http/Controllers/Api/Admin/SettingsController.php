<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\DocumentType;
use App\Models\Institution;
use App\Models\LgaSignatory;
use App\Models\ScholarshipProgramme;
use App\Models\StaffScope;
use App\Models\User;
use App\Models\VerificationCentre;
use App\Services\EligibilityService;
use App\Support\Audit;
use App\Support\Normalizer;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/** Configuration screens: signatories, centres, document types, institutions, programmes, staff. */
class SettingsController extends Controller
{
    // ----- LGA signatory register -----
    public function signatories(Request $r)
    {
        return LgaSignatory::with('lga:id,name')->when($r->lga_id, fn ($q) => $q->where('lga_id', $r->lga_id))
            ->orderBy('lga_id')->orderByDesc('tenure_start')->get()
            ->map(fn ($s) => $s->toArray() + [
                'signature_url' => $s->specimen_signature_path ? \App\Support\FileUrl::temporary('files.signatory', now()->addMinutes(10), ['signatory' => $s->id, 'kind' => 'signature']) : null,
                'stamp_url' => $s->stamp_path ? \App\Support\FileUrl::temporary('files.signatory', now()->addMinutes(10), ['signatory' => $s->id, 'kind' => 'stamp']) : null,
            ]);
    }

    public function saveSignatory(Request $r, ?LgaSignatory $signatory = null)
    {
        $data = $r->validate([
            'lga_id' => 'required|exists:lgas,id',
            'name' => 'required|string|max:120',
            'title' => 'nullable|string|max:80',
            'tenure_start' => 'required|date',
            'tenure_end' => 'nullable|date|after:tenure_start',
            'signature' => 'nullable|image|max:1024',
            'stamp' => 'nullable|image|max:1024',
        ]);
        $signatory ??= new LgaSignatory;
        $signatory->fill(collect($data)->except(['signature', 'stamp'])->all());
        $signatory->title ??= 'Executive Chairman';
        if ($r->hasFile('signature')) {
            $signatory->specimen_signature_path = $r->file('signature')->store('signatories', 'local');
        }
        if ($r->hasFile('stamp')) {
            $signatory->stamp_path = $r->file('stamp')->store('signatories', 'local');
        }
        $signatory->save();
        Audit::log('settings.signatory_saved', $signatory);

        return $signatory;
    }

    // ----- Verification centres -----
    public function centres()
    {
        return VerificationCentre::with('lga:id,name')->orderBy('name')->get();
    }

    public function saveCentre(Request $r, ?VerificationCentre $centre = null)
    {
        $data = $r->validate([
            'name' => 'required|string|max:150',
            'lga_id' => 'nullable|exists:lgas,id',
            'address' => 'nullable|string|max:300',
            'daily_capacity' => 'required|integer|min:2|max:2000',
            'active' => 'boolean',
        ]);
        $centre = $centre ? tap($centre)->update($data) : VerificationCentre::create($data);
        Audit::log('settings.centre_saved', $centre);

        return $centre;
    }

    // ----- Document types -----
    public function documentTypes()
    {
        return DocumentType::orderBy('sort_order')->get();
    }

    public function saveDocumentType(Request $r, ?DocumentType $type = null)
    {
        $data = $r->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9_]+$/', Rule::unique('document_types', 'code')->ignore($type?->id)],
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
            'required' => 'boolean',
            'active' => 'boolean',
            'sort_order' => 'integer',
            'verified_by_check' => 'nullable|in:'.implode(',', array_keys(\App\Support\Checks::labels())),
            'condition' => 'nullable|array',
            'metadata_schema' => 'nullable|array',
            'metadata_schema.*.key' => 'required|string|max:40',
            'metadata_schema.*.label' => 'required|string|max:80',
            'metadata_schema.*.type' => 'required|in:text,date,number,lga,choice',
            'metadata_schema.*.options' => 'nullable|array',
            'metadata_schema.*.options.*' => 'string|max:120',
            'metadata_schema.*.required' => 'boolean',
        ]);
        $type = $type ? tap($type)->update($data) : DocumentType::create($data);
        Audit::log('settings.document_type_saved', $type);

        return $type;
    }

    // ----- Institutions and courses -----
    public function institutions(Request $r)
    {
        if ($r->boolean('abroad')) {
            return Institution::whereNotNull('country')
                ->when($r->country, fn ($q) => $q->where('country_code', $r->country))
                ->when($r->approved !== null && $r->approved !== '', fn ($q) => $q->where('approved', $r->boolean('approved')))
                ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$r->q}%")->orWhere('country', 'like', "{$r->q}%")))
                ->orderByDesc('approved')->orderBy('country')->orderBy('name')
                ->paginate(50, ['id', 'name', 'country', 'country_code', 'website', 'approved']);
        }

        return Institution::withCount('courses')->whereNull('country')
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$r->q}%")->orWhere('acronym', 'like', "%{$r->q}%")->orWhere('state', 'like', "%{$r->q}%")))
            ->when($r->category, fn ($q) => $q->where('category', $r->category))
            ->when($r->type, fn ($q) => $q->where('type', $r->type))
            ->orderBy('name')->paginate(50);
    }

    /** Which kinds of institution the scheme covers, with how many of each are on the list. */
    public function institutionCategories()
    {
        $on = Settings::enabledCategories();
        $counts = Institution::where('approved', true)->whereNull('country')->selectRaw('category, count(*) c')->groupBy('category')->pluck('c', 'category');

        return collect(Settings::CATEGORIES)->map(fn ($label, $key) => [
            'key' => $key, 'label' => $label, 'enabled' => in_array($key, $on, true), 'count' => (int) ($counts[$key] ?? 0),
        ])->values();
    }

    public function saveInstitutionCategories(Request $r)
    {
        $data = $r->validate(['categories' => 'required|array', 'categories.*' => 'boolean']);
        // Start from the full current state of every kind, so a kind already off stays off.
        $current = collect(Settings::CATEGORIES)->mapWithKeys(fn ($l, $k) => [$k => in_array($k, Settings::enabledCategories(), true)])->all();
        $value = array_map('boolval', array_intersect_key($data['categories'], Settings::CATEGORIES)) + $current;
        if (! array_filter($value)) {
            throw ValidationException::withMessages(['categories' => 'At least one kind of institution must stay on.']);
        }
        Settings::put('institution_categories', $value);
        Audit::log('settings.institution_categories', null, $value);

        return $this->institutionCategories();
    }

    /** Universities abroad: the Board's approved list (used when Studying abroad is set to "approved list"). */
    public function abroadCountries()
    {
        return Institution::whereNotNull('country')
            ->selectRaw('country_code as code, max(country) as name, count(*) as total, sum(approved) as approved')
            ->groupBy('country_code')->orderBy('name')->get()
            ->map(fn ($c) => ['code' => $c->code, 'name' => $c->name, 'total' => (int) $c->total, 'approved' => (int) $c->approved]);
    }

    public function approveAbroad(Request $r)
    {
        $data = $r->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'approved' => 'required|boolean']);
        $n = Institution::whereNotNull('country')->whereIn('id', $data['ids'])->update(['approved' => $data['approved'], 'updated_at' => now()]);
        Audit::log($data['approved'] ? 'settings.abroad_approved' : 'settings.abroad_unapproved', null, ['ids' => $data['ids'], 'count' => $n]);

        return ['updated' => $n] + \App\Support\AbroadSettings::settings();
    }

    /** A university abroad that is not on the world list, added by the Board (approved). */
    public function addAbroad(Request $r)
    {
        $data = $r->validate([
            'name' => ['required', 'string', 'max:190', Rule::unique('institutions', 'name')],
            'country' => 'required|string|max:80',
            'country_code' => 'required|alpha|size:2',
            'website' => 'nullable|url|max:200',
        ]);
        $i = Institution::create($data + ['country_code' => strtoupper($data['country_code']), 'type' => 'foreign', 'category' => 'university', 'approved' => true]);
        Audit::log('settings.abroad_added', $i);

        return $i;
    }

    public function saveAbroadMode(Request $r)
    {
        $data = $r->validate(['mode' => 'required|in:'.implode(',', \App\Support\AbroadSettings::MODES)]);
        $old = \App\Support\AbroadSettings::mode();
        $new = \App\Support\AbroadSettings::save($data['mode']);
        Audit::log('settings.abroad_mode', null, ['old' => $old, 'new' => $data['mode']]);

        return $new;
    }

    public function saveContinuingScholars(Request $r)
    {
        $data = $r->validate(['automatic' => 'required|boolean', 'self_declared' => 'required|boolean', 'compete' => 'sometimes|boolean']);
        $old = \App\Support\ContinuingScholars::settings();
        $new = \App\Support\ContinuingScholars::save($data['automatic'], $data['self_declared'], $data['compete'] ?? null);
        Audit::log('settings.continuing_scholars', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveAcademicStanding(Request $r)
    {
        $rules = ['required' => 'required|boolean'];
        foreach (array_keys(\App\Support\AcademicStanding::KINDS) as $k) {
            $rules["minimums.$k.min"] = 'required|numeric|min:0|max:10';
            $rules["minimums.$k.scale"] = 'required|numeric|in:4,5,7,10';
        }
        $data = $r->validate($rules);
        foreach ($data['minimums'] as $k => $v) {
            if ((float) $v['min'] > (float) $v['scale']) {
                throw ValidationException::withMessages(["minimums.$k.min" => 'The minimum cannot be higher than the grading scale.']);
            }
        }
        $old = \App\Support\AcademicStanding::settings();
        $new = \App\Support\AcademicStanding::save($data['required'], $data['minimums']);
        Audit::log('settings.academic_standing', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveInstitution(Request $r, ?Institution $institution = null)
    {
        abort_if($institution?->country, 422, 'Universities abroad are approved on the Universities abroad list.');
        $data = $r->validate([
            'name' => ['required', 'string', 'max:200', Rule::unique('institutions', 'name')->ignore($institution?->id)],
            'acronym' => 'nullable|string|max:20',
            'type' => 'required|in:federal,state,private',
            'category' => 'required|in:university,polytechnic,college_of_education',
            'state' => 'nullable|string|max:60',
            'approved' => 'boolean',
        ]);
        $institution = $institution ? tap($institution)->update($data) : Institution::create($data);
        Audit::log('settings.institution_saved', $institution);

        return $institution;
    }

    public function courses(Institution $institution)
    {
        return $institution->courses()->orderBy('name')->get();
    }

    public function saveCourse(Request $r, Institution $institution, ?Course $course = null)
    {
        $data = $r->validate([
            'name' => 'required|string|max:200',
            'faculty' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:150',
            'duration_years' => 'required|integer|min:1|max:7',
            'approved' => 'boolean',
        ]);
        $data['institution_id'] = $institution->id;
        $course = $course ? tap($course)->update($data) : Course::create($data);

        return $course;
    }

    // ----- Programme -----
    public function programmes()
    {
        return ScholarshipProgramme::latest('year')->get()->map(fn ($p) => $p->toArray() + ['effective_rules' => array_merge(EligibilityService::defaultRules(), $p->eligibility_rules ?? [])]);
    }

    public function saveProgramme(Request $r, ?ScholarshipProgramme $programme = null)
    {
        $data = $r->validate([
            'name' => 'required|string|max:200',
            'code' => ['required', 'string', 'max:30', Rule::unique('scholarship_programmes', 'code')->ignore($programme?->id)],
            'year' => 'required|integer|min:2024|max:2100',
            'session' => 'required|string|max:20',
            'level' => 'nullable|in:tertiary,secondary',
            'budget' => 'nullable|numeric|min:0|max:999999999999',
            'opens_at' => 'nullable|date',
            'closes_at' => 'nullable|date|after:opens_at',
            'is_active' => 'boolean',
            'eligibility_rules' => 'nullable|array',
        ]);
        // The budget changes only through approved top-ups (Dashboard → Budget).
        unset($data['budget']);
        $programme = DB::transaction(function () use ($data, $programme) {
            $data['level'] ??= $programme?->level ?? 'tertiary';
            if ($data['is_active'] ?? false) {
                // One current programme per scheme.
                ScholarshipProgramme::where('level', $data['level'])->where('id', '!=', $programme?->id)->update(['is_active' => false]);
            }

            return $programme ? tap($programme)->update($data) : ScholarshipProgramme::create($data);
        });
        Audit::log('settings.programme_saved', $programme);

        return $programme;
    }

    // ----- Software name -----
    public function saveBranding(Request $r)
    {
        $data = $r->validate([
            'name' => 'required|string|min:3|max:150',
            'short_name' => 'required|string|min:3|max:60',
            'abbreviation' => 'required|string|min:2|max:15|regex:/^[A-Za-z0-9][A-Za-z0-9 .&-]*$/',
            'organisation' => 'required|string|min:3|max:120',
        ], ['abbreviation.regex' => 'Use letters and numbers only (for example BSGUSS).']);
        $old = \App\Support\Branding::all();
        $new = \App\Support\Branding::save($data);
        Audit::log('settings.branding_saved', null, ['from' => $old, 'to' => $new]);

        return $new;
    }

    // ----- SMS and Paystack -----
    public function integrations(\App\Services\Banking\Paystack $paystack)
    {
        $secret = \App\Support\Integrations::paystackSecret();
        $public = \App\Support\Integrations::paystackPublic();
        $driver = config('bsguss.sms.driver');

        return [
            'sms' => \App\Support\Integrations::sms() + [
                'gateway' => $driver,
                'gateway_ready' => $driver !== 'termii' || (bool) config('bsguss.sms.termii.api_key'),
                'sender_id' => $driver === 'termii' ? config('bsguss.sms.termii.sender_id') : null,
                'held_last_7_days' => \App\Models\SmsLog::where('status', 'disabled')->where('created_at', '>=', now()->subDays(7))->count(),
                'sent_last_7_days' => \App\Models\SmsLog::whereIn('status', ['sent', 'logged'])->where('created_at', '>=', now()->subDays(7))->count(),
            ],
            'bank_accounts' => \App\Services\Banking\BankAccountService::settings(),
            'guardian_consent' => \App\Support\ConsentSettings::settings(),
            'disbursement' => \App\Support\DisbursementSettings::settings(),
            'awards' => \App\Support\AwardSettings::settings(),
            'modules' => \App\Support\Modules::settings(),
            'abroad' => \App\Support\AbroadSettings::settings(),
            'academic_standing' => \App\Support\AcademicStanding::settings() + ['kinds' => \App\Support\AcademicStanding::KINDS],
            'continuing_scholars' => \App\Support\ContinuingScholars::settings(),
            'portal_fee' => \App\Services\PortalFeeService::settings(),
            'paystack' => [
                'transfers_enabled' => \App\Support\Integrations::transfersEnabled(),
                'webhook_url' => url('/api/v1/webhooks/paystack'),
                'source' => \App\Support\Integrations::paystackSource(),
                'secret_masked' => \App\Support\Integrations::mask($secret),
                'public_key' => $public,
                'mode' => \App\Support\Integrations::mode($secret),
            ],
        ];
    }

    public function saveSms(Request $r)
    {
        $data = $r->validate(['enabled' => 'required|boolean', 'codes_when_disabled' => 'required|boolean']);
        $old = \App\Support\Integrations::sms();
        $new = \App\Support\Integrations::saveSms($data['enabled'], $data['codes_when_disabled']);
        Audit::log('settings.sms_saved', null, ['from' => $old, 'to' => $new]);

        return $this->integrations(app(\App\Services\Banking\Paystack::class));
    }

    public function savePaystack(Request $r, \App\Services\Banking\Paystack $paystack)
    {
        $data = $r->validate([
            'secret_key' => ['nullable', 'string', 'max:200', 'regex:/^sk_(live|test)_[A-Za-z0-9]+$/'],
            'public_key' => ['nullable', 'string', 'max:200', 'regex:/^pk_(live|test)_[A-Za-z0-9]+$/'],
            'remove_secret' => 'boolean',
        ], [
            'secret_key.regex' => 'A secret key starts with sk_live_ or sk_test_.',
            'public_key.regex' => 'A public key starts with pk_live_ or pk_test_.',
        ]);
        $secret = ! empty($data['remove_secret']) ? '' : ($data['secret_key'] ?? null);
        $check = null;
        if ($secret) {
            // A key Paystack turns down is refused; if Paystack cannot be reached, the key is saved and the admin is told to test it later.
            $check = $paystack->test($secret);
            if ($check['rejected']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['secret_key' => $check['message']]);
            }
        }
        if (! empty($data['secret_key']) && ! empty($data['public_key'])
            && \App\Support\Integrations::mode($data['secret_key']) !== \App\Support\Integrations::mode($data['public_key'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['public_key' => 'The public key and secret key must both be live or both be test keys.']);
        }
        \App\Support\Integrations::savePaystack($secret, $r->has('public_key') ? (string) ($data['public_key'] ?? '') : null);
        Audit::log('settings.paystack_saved', null, ['secret' => $secret === null ? 'unchanged' : ($secret === '' ? 'removed' : 'changed'), 'mode' => \App\Support\Integrations::mode(\App\Support\Integrations::paystackSecret())]);

        return $this->integrations($paystack) + ['check' => $check];
    }

    public function savePaystackTransfers(Request $r)
    {
        $on = (bool) $r->validate(['enabled' => 'required|boolean'])['enabled'];
        if ($on && ! \App\Support\Integrations::paystackSecret()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['enabled' => 'Save a Paystack secret key first.']);
        }
        \App\Support\Integrations::setTransfersEnabled($on);
        Audit::log('settings.paystack_transfers', null, ['enabled' => $on]);

        return $this->integrations(app(\App\Services\Banking\Paystack::class));
    }

    public function paystackBalance(\App\Services\Banking\Paystack $paystack)
    {
        abort_unless($paystack->configured(), 422, 'No Paystack secret key is set.');
        $b = $paystack->balance();
        abort_if($b === null, 422, 'The Paystack balance could not be read. Check the key and the connection.');

        return ['balance' => $b];
    }

    public function testPaystack(\App\Services\Banking\Paystack $paystack)
    {
        return $paystack->test();
    }

    // ----- Staff -----
    public function users(Request $r)
    {
        return User::where('type', User::TYPE_STAFF)->with(['roles:id,name', 'scopes.lga:id,name', 'scopes.centre:id,name'])
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$r->q}%")->orWhere('email', 'like', "%{$r->q}%")))
            ->orderBy('name')->paginate(50);
    }

    public function roles()
    {
        return Role::orderBy('name')->pluck('name');
    }

    public function saveUser(Request $r, ?User $user = null)
    {
        if ($user && ! $user->isStaff()) {
            abort(404);
        }
        $data = $r->validate([
            'name' => ['required', 'string', 'max:120', new \App\Rules\PersonName],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user?->id)],
            'phone' => ['required', new \App\Rules\NigerianPhone],
            'password' => [$user ? 'nullable' : 'required', Password::min(10)->letters()->numbers()],
            'roles' => 'required|array|min:1',
            'roles.*' => 'exists:roles,name',
            'lga_ids' => 'array',
            'lga_ids.*' => 'exists:lgas,id',
            'centre_ids' => 'array',
            'centre_ids.*' => 'exists:verification_centres,id',
            'is_active' => 'boolean',
        ]);
        $phone = Normalizer::phone($data['phone']);
        if (! $phone || User::where('phone', $phone)->where('id', '!=', $user?->id)->exists()) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid phone number not used by another account.']);
        }
        $user = DB::transaction(function () use ($data, $user, $phone) {
            $attrs = ['name' => $data['name'], 'email' => strtolower($data['email']), 'phone' => $phone, 'type' => User::TYPE_STAFF, 'is_active' => $data['is_active'] ?? true];
            if (! empty($data['password'])) {
                $attrs['password'] = $data['password'];
            }
            $user = $user ? tap($user)->update($attrs) : User::create($attrs);
            $user->syncRoles($data['roles']);
            $user->scopes()->delete();
            foreach ($data['lga_ids'] ?? [] as $id) {
                StaffScope::create(['user_id' => $user->id, 'lga_id' => $id]);
            }
            foreach ($data['centre_ids'] ?? [] as $id) {
                StaffScope::create(['user_id' => $user->id, 'verification_centre_id' => $id]);
            }
            if (! ($data['is_active'] ?? true)) {
                $user->tokens()->delete();
            }

            return $user;
        });
        Audit::log('settings.user_saved', $user, ['roles' => $data['roles']]);

        return $user->load('roles:id,name', 'scopes');
    }

    /** Whether students may save a bank account whose name does not match theirs (flagged for the officer) or are refused. */
    public function saveBankAccounts(Request $r)
    {
        $data = $r->validate(['allow_name_mismatch' => 'required|boolean']);
        $old = \App\Services\Banking\BankAccountService::settings();
        $new = \App\Services\Banking\BankAccountService::saveSettings($data['allow_name_mismatch']);
        Audit::log('settings.bank_accounts', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveGuardianConsent(Request $r)
    {
        $data = $r->validate(['required' => 'required|boolean']);
        $old = \App\Support\ConsentSettings::settings();
        $new = \App\Support\ConsentSettings::save($data['required']);
        Audit::log('settings.guardian_consent', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveDisbursement(Request $r)
    {
        $data = $r->validate(['require_presence' => 'required|boolean']);
        $old = \App\Support\DisbursementSettings::settings();
        $new = \App\Support\DisbursementSettings::save($data['require_presence']);
        Audit::log('settings.disbursement', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveAwards(Request $r)
    {
        $data = $r->validate(['second_approval' => 'required|boolean']);
        $old = \App\Support\AwardSettings::settings();
        $new = \App\Support\AwardSettings::save($data['second_approval']);
        Audit::log('settings.awards', null, ['old' => $old, 'new' => $new]);

        return $new;
    }

    public function saveModules(Request $r)
    {
        $data = $r->validate(['secondary' => 'required|boolean']);
        $old = \App\Support\Modules::settings();
        $new = \App\Support\Modules::save($data);
        Audit::log('settings.modules', null, ['old' => $old, 'new' => $new]);

        return $new;
    }
}
