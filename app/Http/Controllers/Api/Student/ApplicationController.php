<?php

namespace App\Http\Controllers\Api\Student;

use App\Rules\ExamNumber;
use App\Rules\JambRegNo;
use App\Rules\NigerianPhone;
use App\Rules\PersonName;
use App\Rules\PlaceName;
use App\Http\Controllers\Controller;
use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\Course;
use App\Models\GuardianConsent;
use App\Models\Institution;
use App\Models\JambRecord;
use App\Models\Student;
use App\Models\Ward;
use App\Services\ApplicationService;
use App\Services\OtpService;
use App\Support\Normalizer;
use App\Support\Settings;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApplicationController extends Controller
{
    public function __construct(protected ApplicationService $service, protected OtpService $otp) {}

    /** Null for students applying themselves; the officer when an application is filled at a centre. */
    protected function officer(Request $r): ?\App\Models\User
    {
        return null;
    }

    protected function draft(Request $r, Student $s): Application
    {
        return $this->service->draftFor($s, $this->officer($r));
    }

    protected function student(Request $r): Student
    {
        $s = $r->user()->student;
        abort_unless($s, 403, 'No student record linked to this account.');

        return $s;
    }

    protected function editable(Request $r): array
    {
        $s = $this->student($r);
        $app = $this->draft($r, $s);
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Your application has been submitted and can no longer be edited.']);
        }

        return [$s, $app];
    }

    /** Everything the portal needs in one call: profile, application, checks, documents, photo, appointment. */
    public function show(Request $r)
    {
        $s = $this->student($r);
        $app = $this->draft($r, $s)->load(['checks', 'history', 'programme']);
        $face = $s->currentFace('application')->first();
        $appointment = $s->appointments()->whereIn('status', ['booked', 'checked_in'])->with('centre:id,name,address')->latest()->first();

        return [
            'profile' => StudentPresenter::profile($s),
            'application' => [
                'id' => $app->id,
                'reference' => $app->reference,
                'status' => $app->status,
                'editable' => $app->isEditable(),
                'completed_steps' => $app->completed_steps ?? [],
                'submitted_at' => $app->submitted_at,
                'programme' => $app->programme->only(['name', 'session', 'closes_at']),
                'checks' => $app->checks->map(fn ($c) => [
                    'type' => $c->type,
                    'label' => config('bsguss.checks')[$c->type] ?? $c->type,
                    'status' => $c->status,
                    // Students only see reasons for corrections, not internal rejection notes.
                    'reason' => $c->status === 'needs_correction' ? $c->reason : null,
                ]),
                'history' => $app->history->map->only(['to_status', 'reason', 'created_at']),
                'missing' => $app->isEditable() ? $this->service->missing($app) : [],
            ],
            'documents' => StudentPresenter::documents($s, true),
            'document_types' => $this->service->documentTypesFor($s, $app->programme)
                ->map->only(['id', 'code', 'name', 'description', 'required', 'metadata_schema']),
            'photo' => $face ? ['captured_at' => $face->created_at, 'liveness_passed' => $face->liveness_passed] : null,
            'consent' => $s->consents()->latest()->first()?->only(['guardian_name', 'relationship', 'phone', 'otp_verified_at']),
            'consent_required' => \App\Support\ConsentSettings::appliesTo($s),
            'payment_in_person' => \App\Support\DisbursementSettings::requirePresence(),
            'appointment' => $appointment ? [
                'id' => $appointment->id,
                'centre_id' => $appointment->verification_centre_id,
                'centre' => $appointment->centre->name,
                'address' => $appointment->centre->address,
                'date' => $appointment->appointment_date->toDateString(),
                'slot' => $appointment->slot,
                'status' => $appointment->status,
                'qr_token' => $appointment->qr_token,
            ] : null,
            // The latest request to change this booking (pending, or the last decision on it).
            'appointment_change' => $appointment
                ? \App\Models\AppointmentChangeRequest::with(['centre', 'fromCentre'])->where('appointment_id', $appointment->id)->where('status', '!=', 'cancelled')->latest('id')->first()?->summary()
                : null,
            'biometrics' => $s->enrolment?->only(['status', 'enrolled_at']),
            'bank' => $s->bankAccount?->summary(),
            'bank_editable' => $this->bankEditable($app),
        ];
    }

    /** The account can be added or changed while the application is open, or until the officer verifies the Bank account check. */
    protected function bankEditable(Application $app): bool
    {
        if ($app->isEditable()) {
            return true;
        }
        $check = $app->checks->firstWhere('type', 'bank');

        return in_array($app->status, ['submitted', 'under_verification', 'needs_correction', 'verified', 'eligible', 'ineligible', 'selected', 'reserve', 'awarded'], true)
            && $check?->status !== 'verified';
    }

    /** Looks the account up with the bank as the student types it, before saving. */
    public function lookupBank(Request $r)
    {
        $s = $this->student($r);
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);

        return app(\App\Services\Banking\BankAccountService::class)->preview($data['account_number'], $data['bank_code'], [$s->surname, $s->first_name, $s->other_names], $this->officer($r) === null, $s);
    }

    public function saveBank(Request $r)
    {
        $s = $this->student($r);
        $app = $this->draft($r, $s)->load('checks');
        if (! $this->bankEditable($app)) {
            throw ValidationException::withMessages(['bank' => 'Your bank account has been verified. Ask the Board if it needs to change.']);
        }
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);
        $acc = app(\App\Services\Banking\BankAccountService::class)->saveForStudent($s, $data, $this->officer($r));
        if ($app->isEditable()) {
            $app->markStep('bank');
        }
        if (in_array($acc->name_check, ['mismatch', 'partial'], true)) {
            // Saved, but the officer will look closely at it.
            return $this->show($r) + ['bank_warning' => "The bank says this account belongs to {$acc->resolved_name}. Use an account in your own name, or the payment may be refused."];
        }

        return $this->show($r);
    }

    public function savePersonal(Request $r)
    {
        [$s, $app] = $this->editable($r);
        $data = $r->validate([
            'surname' => ['required', 'string', 'max:80', new PersonName],
            'first_name' => ['required', 'string', 'max:80', new PersonName],
            'other_names' => ['nullable', 'string', 'max:120', new PersonName],
            'date_of_birth' => ['required', 'date', 'before_or_equal:-'.config('bsguss.min_applicant_age').' years', 'after:-40 years'],
            'gender' => 'required|in:male,female',
            'nin' => 'nullable|digits:11',
            'email' => 'nullable|email|max:120',
            'lga_id' => 'required|exists:lgas,id',
            'ward_id' => 'nullable|exists:wards,id',
            'ward_name' => ['nullable', 'string', 'max:120', new PlaceName],
            'community' => ['required', 'string', 'max:120', new PlaceName],
            'residential_address' => 'required|string|max:500',
            'school_name' => ['nullable', 'string', 'max:200', new PlaceName],
            'school_graduation_year' => 'nullable|integer|min:2000|max:'.(date('Y') + 1),
            'guardian.name' => ['required', 'string', 'max:120', new PersonName],
            'guardian.relationship' => 'required|in:father,mother,guardian,sibling,other',
            'guardian.phone' => ['required', new NigerianPhone],
            'guardian.email' => 'nullable|email',
            'guardian.occupation' => ['nullable', 'string', 'max:120', new PlaceName],
            'guardian.address' => 'nullable|string|max:500',
        ], ['date_of_birth.before_or_equal' => 'The student must be at least '.config('bsguss.min_applicant_age').' years old.', 'date_of_birth.after' => 'Check the date of birth: the student cannot be over 40.']);
        $lgaHasWards = Ward::where('lga_id', $data['lga_id'])->exists();
        // Pick from the ward list; a ward that is not on the list can be typed in instead.
        if (empty($data['ward_id']) && empty(trim($data['ward_name'] ?? ''))) {
            throw ValidationException::withMessages([$lgaHasWards ? 'ward_id' : 'ward_name' => $lgaHasWards ? 'Select your ward, or type it if it is not listed.' : 'Enter your ward.']);
        }
        if (! empty($data['ward_id']) && Ward::whereKey($data['ward_id'])->value('lga_id') != $data['lga_id']) {
            throw ValidationException::withMessages(['ward_id' => 'The ward is not in the selected LGA.']);
        }
        $gPhone = Normalizer::phone($data['guardian']['phone']);
        if (! $gPhone) {
            throw ValidationException::withMessages(['guardian.phone' => 'Enter a valid Nigerian mobile number.']);
        }

        $fields = [
            'surname' => Normalizer::name($data['surname']),
            'first_name' => Normalizer::name($data['first_name']),
            'other_names' => Normalizer::name($data['other_names'] ?? null),
            'date_of_birth' => $data['date_of_birth'],
            'gender' => $data['gender'],
            'email' => $data['email'] ?? $s->email,
            'lga_id' => $data['lga_id'],
            'ward_id' => $data['ward_id'] ?? null,
            'ward_name' => empty($data['ward_id']) ? Normalizer::name($data['ward_name'] ?? null) : null,
            'community' => Normalizer::name($data['community']),
            'residential_address' => $data['residential_address'],
            'school_name' => Normalizer::name($data['school_name'] ?? null),
            'school_graduation_year' => $data['school_graduation_year'] ?? null,
        ];
        if (! empty($data['nin'])) {
            $fields['nin'] = $data['nin'];
        }
        // At a centre the officer records the student's phone (it is their login number once they claim the record).
        if ($this->officer($r) && ! $s->user_id && $r->filled('phone')) {
            $phone = Normalizer::phone($r->phone);
            if (! $phone) {
                throw ValidationException::withMessages(['phone' => 'Enter a valid Nigerian mobile number.']);
            }
            $fields['phone'] = $phone;
        }
        // Imported values can only change through a correction request.
        foreach ($s->locked_fields ?? [] as $locked) {
            unset($fields[$locked]);
        }

        DB::transaction(function () use ($s, $fields, $data, $gPhone) {
            $s->update($fields);
            $s->guardians()->updateOrCreate(['student_id' => $s->id], array_merge($data['guardian'], ['phone' => $gPhone, 'name' => Normalizer::name($data['guardian']['name'])]));
        });
        $app->markStep('personal');

        return $this->show($r);
    }

    public function saveAcademic(Request $r)
    {
        [$s, $app] = $this->editable($r);
        $data = $r->validate([
            'jamb.reg_no' => ['required', new JambRegNo],
            'jamb.exam_year' => 'required|integer|min:2015|max:'.(date('Y') + 1),
            'jamb.score' => 'required|integer|min:0|max:400',
            'jamb.subjects' => 'nullable|array|max:4',
            'jamb.subjects.*.subject' => 'required|string|max:60',
            'jamb.subjects.*.score' => 'required|integer|min:0|max:100',
            'jamb.first_choice_institution_id' => ['required', $this->openInstitution()],
            'jamb.first_choice_course' => 'required|string|max:200',
            'jamb.second_choice_institution_id' => ['nullable', $this->openInstitution(), 'different:jamb.first_choice_institution_id'],
            'jamb.second_choice_course' => 'nullable|required_with:jamb.second_choice_institution_id|string|max:200',
            'ssce' => 'required|array|min:1|max:2',
            'ssce.*.exam_body' => 'required|in:WAEC,NECO,NABTEB',
            'ssce.*.exam_year' => 'required|integer|min:2015|max:'.(date('Y') + 1),
            'ssce.*.exam_number' => ['required', new ExamNumber],
            'ssce.*.exam_type' => 'required|in:internal,external',
            'ssce.*.subjects' => 'required|array|min:5|max:10',
            'ssce.*.subjects.*.subject' => 'required|string|max:60',
            'ssce.*.subjects.*.grade' => 'required|in:A1,B2,B3,C4,C5,C6,D7,E8,F9,AR,ABS',
        ]);
        // No subject twice in the same exam (ignoring case and spacing). Each sitting is checked on its own.
        $dupes = [];
        foreach ($data['ssce'] as $i => $sitting) {
            $seen = [];
            foreach ($sitting['subjects'] as $k => $sub) {
                $name = mb_strtoupper(preg_replace('/\s+/', ' ', trim($sub['subject'])));
                if (isset($seen[$name])) {
                    $dupes["ssce.$i.subjects.$k.subject"] = "{$sub['subject']} is already listed in this exam.";
                }
                $seen[$name] = true;
            }
        }
        $seen = [];
        foreach ($data['jamb']['subjects'] ?? [] as $k => $sub) {
            $name = mb_strtoupper(preg_replace('/\s+/', ' ', trim($sub['subject'])));
            if (isset($seen[$name])) {
                $dupes["jamb.subjects.$k.subject"] = "{$sub['subject']} is already listed.";
            }
            $seen[$name] = true;
        }
        if ($dupes) {
            throw ValidationException::withMessages($dupes);
        }

        $reg = Normalizer::examNumber($data['jamb']['reg_no']);
        $taken = JambRecord::where('reg_no', $reg)->where('student_id', '!=', $s->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['jamb.reg_no' => 'This JAMB number belongs to another record. If it is yours, contact a verification centre.']);
        }

        DB::transaction(function () use ($s, $data, $reg) {
            $existing = $s->jambRecords()->first();
            $jamb = array_merge($data['jamb'], [
                'reg_no' => $reg,
                'first_choice_institution' => Institution::find($data['jamb']['first_choice_institution_id'])?->name,
                'second_choice_institution' => isset($data['jamb']['second_choice_institution_id']) ? Institution::find($data['jamb']['second_choice_institution_id'])?->name : null,
                'second_choice_institution_id' => $data['jamb']['second_choice_institution_id'] ?? null,
                'second_choice_course' => $data['jamb']['second_choice_course'] ?? null,
            ]);
            if ($existing && $s->source === Student::SOURCE_LEGACY && $existing->reg_no !== $reg) {
                throw ValidationException::withMessages(['jamb.reg_no' => 'Your JAMB number came from the register. Raise a correction request to change it.']);
            }
            $existing ? $existing->update($jamb) : $s->jambRecords()->create($jamb);

            $s->ssceRecords()->delete();
            foreach ($data['ssce'] as $sitting) {
                $sitting['exam_number'] = Normalizer::examNumber($sitting['exam_number']);
                $sitting['subjects'] = array_map(fn ($x) => ['subject' => mb_strtoupper(trim($x['subject'])), 'grade' => $x['grade']], $sitting['subjects']);
                $s->ssceRecords()->create($sitting);
            }
        });
        $app->markStep('academic');

        return $this->show($r);
    }

    public function saveAdmission(Request $r)
    {
        [$s, $app] = $this->editable($r);
        $data = $r->validate([
            'institution_id' => ['required', $this->openInstitution()],
            'course_id' => ['nullable', Rule::exists('courses', 'id')->where('approved', true)],
            'course_name' => 'nullable|string|max:200',
            'admission_session' => ['required', 'regex:/^\d{4}\/\d{4}$/'],
            'admission_type' => 'required|in:UTME,DE,other',
            'jamb_admission_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\/\-]+$/'],
            'acceptance_status' => 'required|in:accepted,pending',
        ], ['admission_session.regex' => 'Write the session as two years with a slash, for example 2026/2027.', 'jamb_admission_number.regex' => 'The admission number can only contain letters, digits, / and -.']);
        // Pick from the approved courses where the Board has listed them; otherwise type the course in.
        $listed = Course::where('institution_id', $data['institution_id'])->where('approved', true)->exists();
        if ($listed) {
            $course = ! empty($data['course_id']) ? Course::find($data['course_id']) : null;
            if (! $course) {
                throw ValidationException::withMessages(['course_id' => 'Choose the course of admission.']);
            }
            if ($course->institution_id != $data['institution_id']) {
                throw ValidationException::withMessages(['course_id' => 'This course is not offered by the selected institution.']);
            }
            $data['faculty'] = $course->faculty;
            $data['department'] = $course->department;
        } else {
            if (empty(trim($data['course_name'] ?? ''))) {
                throw ValidationException::withMessages(['course_name' => 'Type the course of admission.']);
            }
            $data['course_id'] = null;
            $data['faculty'] = null;
            $data['department'] = trim($data['course_name']);
        }
        unset($data['course_name']);
        AdmissionRecord::updateOrCreate(['student_id' => $s->id, 'is_scholarship_admission' => true], $data);
        $app->markStep('admission');

        return $this->show($r);
    }

    public function consentStart(Request $r)
    {
        [$s] = $this->editable($r);
        $data = $r->validate([
            'guardian_name' => 'required|string|max:120',
            'relationship' => 'required|in:father,mother,guardian,sibling,other',
            'phone' => 'required|string',
        ]);
        $phone = Normalizer::phone($data['phone']);
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid Nigerian mobile number.']);
        }
        if ($phone === $s->phone) {
            throw ValidationException::withMessages(['phone' => 'Use your parent or guardian\'s phone, not your own.']);
        }
        GuardianConsent::create([
            'student_id' => $s->id,
            'guardian_name' => Normalizer::name($data['guardian_name']),
            'relationship' => $data['relationship'],
            'phone' => $phone,
            'scope' => ['photo', 'biometrics', 'data'],
        ]);
        $this->otp->send($phone, 'consent');

        return ['message' => 'A code has been sent to your parent or guardian.'];
    }

    public function consentVerify(Request $r)
    {
        [$s, $app] = $this->editable($r);
        $r->validate(['code' => 'required|digits:6']);
        $consent = $s->consents()->whereNull('otp_verified_at')->latest()->firstOrFail();
        $this->otp->verify($consent->phone, 'consent', $r->code);
        $consent->update(['otp_verified_at' => now()]);
        $app->markStep('consent');

        return $this->show($r);
    }

    public function submit(Request $r)
    {
        [, $app] = $this->editable($r);
        $r->validate([
            'confirm_accurate' => 'accepted',
            'accept_terms' => 'accepted',
            'consent_biometrics' => 'accepted',
        ]);
        $this->service->submit($app->load('programme', 'student'), $r->only(['confirm_accurate', 'accept_terms', 'consent_biometrics']));

        return $this->show($r);
    }

    /** Data for the printable acknowledgement slip. */
    public function slip(Request $r)
    {
        $s = $this->student($r);
        $app = Application::where('student_id', $s->id)->latest()->firstOrFail();
        abort_if($app->status === 'draft', 422, 'Submit your application first.');
        $face = $s->currentFace('application')->first();
        $appointment = $s->appointments()->whereIn('status', ['booked', 'checked_in', 'completed'])->with('centre')->latest()->first();
        $admission = $s->scholarshipAdmission()->with(['institution', 'course'])->first();

        return [
            'reference' => $app->reference,
            'status' => $app->status,
            'submitted_at' => $app->submitted_at,
            'full_name' => $s->full_name,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'gender' => $s->gender,
            'lga' => $s->lga?->name,
            'phone' => $s->phone,
            'jamb_reg_no' => $s->jambRecords()->value('reg_no'),
            'institution' => $admission?->institution?->name,
            'course' => $admission?->course?->name,
            // The passport photograph first; else the online live photo, else the register photo.
            'photo_url' => match (true) {
                (bool) $s->passport_photo_path => \Illuminate\Support\Facades\URL::temporarySignedRoute('files.passport', now()->addMinutes(10), ['student' => $s->id]),
                (bool) $face => \Illuminate\Support\Facades\URL::temporarySignedRoute('files.face', now()->addMinutes(10), ['capture' => $face->id]),
                (bool) $s->legacy_photo_path => \Illuminate\Support\Facades\URL::temporarySignedRoute('files.legacy', now()->addMinutes(10), ['student' => $s->id]),
                default => null,
            },
            'appointment' => $appointment ? [
                'centre' => $appointment->centre->name,
                'address' => $appointment->centre->address,
                'date' => $appointment->appointment_date->toDateString(),
                'slot' => $appointment->slot,
                'qr_token' => $appointment->qr_token,
            ] : null,
            'programme' => $app->programme->name,
        ];
    }

    /** An approved institution of a kind the scheme currently covers. */
    protected function openInstitution(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            $i = Institution::find($value);
            if (! $i || ! $i->approved) {
                $fail('Choose an institution from the list.');
            } elseif (! in_array($i->category, Settings::enabledCategories(), true)) {
                $fail('The scholarship does not currently cover '.strtolower(Settings::CATEGORIES[$i->category]).'.');
            }
        };
    }
}
