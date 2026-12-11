<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Document;
use App\Models\FaceCapture;
use App\Models\Student;
use App\Models\User;
use App\Services\ApplicationService;
use App\Services\DocumentCheckService;
use App\Services\DocumentService;
use App\Services\DuplicateService;
use App\Support\Audit;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Verification queue and the case view officers work in. */
class CaseController extends Controller
{
    public function __construct(private ApplicationService $apps, private DocumentService $docs, private DuplicateService $dups, private DocumentCheckService $links) {}

    /**
     * Who does this fingerprint belong to? Scans one finger at the Screening page and pulls up the student
     * (1:N search of the enrolled fingerprints). Only students with a submitted application, in the officer's LGAs.
     */
    public function identify(Request $r, \App\Services\Biometrics\FingerprintMatcher $matcher)
    {
        $data = $r->validate(['template' => 'required|string|max:200000']);
        $res = $matcher->identify($data['template']);
        Audit::log('screening.identify', null, ['checked' => $res['checked'], 'matches' => count($res['matches'])]);
        \Illuminate\Support\Facades\Log::info('Fingerprint identify (Screening)', ['checked' => $res['checked'], 'unreadable' => $res['unreadable'] ?? false, 'top' => array_slice($res['top'] ?? $res['matches'], 0, 5)]);
        if (! $res['checked']) {
            return ['checked' => false, 'message' => 'Fingerprint matching is not available right now. Search by name or reference instead.', 'students' => []];
        }
        $scores = collect($res['matches'])
            ->reject(fn ($m) => \App\Services\SecondaryScreeningService::isSecondarySubject((int) $m['student_id']))
            ->mapWithKeys(fn ($m) => [(int) $m['student_id'] => $m['score']]);
        $students = \App\Support\StudentCard::with(Student::query()->whereIn('id', $scores->keys())->inLgas($r->user()->scopedLgaIds()))
            ->whereHas('applications', fn ($a) => $a->where('status', '!=', 'draft'))
            ->get()
            ->sortByDesc(fn ($s) => $scores[$s->id])->values()
            ->map(fn ($s) => \App\Support\StudentCard::make($s) + ['score' => $scores[$s->id]]);

        return ['checked' => true, 'message' => $students->isEmpty() ? (($res['unreadable'] ?? false) ? 'The fingerprint could not be read clearly. Wipe the reader and the finger, then scan again.' : 'No student with a submitted application matches this fingerprint.') : null, 'students' => $students];
    }

    public function index(Request $r)
    {
        $user = $r->user();
        $q = Application::query()
            ->with(['student:id,surname,first_name,other_names,lga_id,gender,source,payment_stopped_at,payment_stop_reason,payment_stop_requested_at,payment_stop_request_reason,payment_stop_requested_by', 'student.lga:id,name', 'assignedOfficer:id,name', 'checks:id,application_id,type,status'])
            ->whereHas('student', fn ($s) => $s->inLgas($user->scopedLgaIds()))
            ->where('status', '!=', 'draft')
            ->when($r->status, fn ($q) => $q->where('status', $r->status))
            ->when($r->lga_id, fn ($q) => $q->whereHas('student', fn ($s) => $s->where('lga_id', $r->lga_id)))
            ->when($r->source, fn ($q) => $q->whereHas('student', fn ($s) => $s->where('source', $r->source)))
            ->when($r->boolean('mine'), fn ($q) => $q->where('assigned_officer_id', $user->id))
            ->when($r->check && $r->check_status, fn ($q) => $q->whereHas('checks', fn ($c) => $c->where('type', $r->check)->where('status', $r->check_status)))
            ->when($r->face_band, fn ($q) => $q->whereHas('student.faceCaptures', fn ($f) => $f->where('is_current', true)->where('match_band', $r->face_band)))
            ->when($r->institution_id, fn ($q) => $q->whereHas('student.admissionRecords', fn ($a) => $a->where('institution_id', $r->institution_id)))
            ->when($r->q, fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', "%{$r->q}%")->orWhereHas('student', fn ($s) => $s->search($r->q))))
            ->orderBy(in_array($r->sort, ['submitted_at', 'reference', 'status', 'updated_at'], true) ? $r->sort : 'submitted_at', $r->dir === 'desc' ? 'desc' : 'asc');

        $page = $q->paginate(min((int) $r->input('per_page', 25), 100));
        $page->getCollection()->transform(fn (Application $a) => [
            'id' => $a->id,
            'reference' => $a->reference,
            'status' => $a->status,
            'full_name' => $a->student->full_name,
            'payment_stop' => \App\Services\PaymentStopService::of($a->student),
            'lga' => $a->student->lga?->name,
            'gender' => $a->student->gender,
            'source' => $a->student->source,
            'channel' => $a->channel,
            'assigned_officer' => $a->assignedOfficer?->name,
            'submitted_at' => $a->submitted_at,
            'checks' => $a->checks->pluck('status', 'type'),
        ]);

        return $page;
    }

    public function show(Request $r, Application $application)
    {
        $s = $application->student;
        $this->authorizeLga($r, $s->lga_id);
        $application->load(['checks.officer:id,name', 'history.user:id,name', 'programme', 'assignedOfficer:id,name', 'appeals']);
        Audit::access('application', $application->id);

        $sign = fn (string $route, array $params) => \App\Support\FileUrl::temporary($route, now()->addMinutes(10), $params);
        $photos = StudentPresenter::photos($s);

        $documents = StudentPresenter::documents($s, true);
        foreach ($documents as &$d) {
            if ($d['type_code'] === 'LGA_INDIGENE_LETTER') {
                $ctx = $this->docs->indigeneLetterContext(Document::find($d['id']));
                $d['indigene'] = ['flags' => $ctx['flags']];
            }
        }

        $enrolment = $s->enrolment()->with(['templates:id,biometric_enrolment_id,finger,quality,scanner_model', 'exceptions', 'officer:id,name', 'centre:id,name'])->first();

        return [
            'application' => [
                'id' => $application->id,
                'reference' => $application->reference,
                'status' => $application->status,
                'submitted_at' => $application->submitted_at,
                'channel' => $application->channel,
                'applicant_type' => $application->applicant_type,
                'scholar' => \App\Support\ContinuingScholars::state($application),
                'abroad' => $s->scholarshipAdmission?->institution?->country,
                'assisted_by' => $application->assistedBy?->name,
                'eligibility_result' => $application->eligibility_result,
                'assigned_officer' => $application->assignedOfficer?->only(['id', 'name']),
                'programme' => $application->programme->only(['name', 'session']),
                'appeals' => $application->appeals,
                'accept_blockers' => $this->apps->acceptBlockers($application),
            ],
            'checks' => collect(\App\Support\Checks::for($application))->map(function ($label, $type) use ($application, $r) {
                $c = $application->checks->firstWhere('type', $type);

                return [
                    'type' => $type, 'label' => $label, 'status' => $c->status ?? 'pending', 'reason' => $c->reason ?? null, 'officer' => $c?->officer?->name, 'decided_at' => $c->decided_at ?? null,
                    'can_decide' => DocumentCheckService::canDecide($r->user(), $type),
                    // The documents this check is made of (accepting them all verifies the check).
                    'documents' => $this->links->documentsFor($application, $type)->map(fn ($d) => [
                        'id' => $d['document']?->id, 'name' => $d['name'], 'required' => $d['required'], 'status' => $d['document']->status ?? 'missing',
                    ])->all(),
                ];
            })->values(),
            'profile' => StudentPresenter::profile($s),
            // Existing (continuing) students: their current result, confirmed on the Results page or here.
            'result' => ($res = \App\Models\AcademicResult::with('verifier:id,name')->where('student_id', $s->id)->where('for_session', $application->programme->session)->first())
                ? $res->summary() + [
                    'document_url' => $res->document?->signedUrl(),
                    'verified_by' => $res->verifier?->name,
                    'expected_minimum' => \App\Support\AcademicStanding::minimumOn($s->scholarshipAdmission?->institution, (float) $res->scale),
                    'kind' => \App\Support\AcademicStanding::KINDS[\App\Support\AcademicStanding::kindOf($s->scholarshipAdmission?->institution)],
                ] : null,
            'legacy_extra' => $s->legacy_extra,
            'payment_stop' => \App\Services\PaymentStopService::of($s->loadMissing(\App\Services\PaymentStopService::PEOPLE)),
            'documents' => $documents,
            'photos' => $photos,
            'enrolment' => $enrolment,
            'duplicates' => $this->dups->openFlagsFor($s->id)->load('student:id,surname,first_name,date_of_birth', 'otherStudent:id,surname,first_name,date_of_birth'),
            'corrections' => $s->corrections()->latest()->get(),
            'history' => $application->history->map(fn ($h) => ['from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason, 'by' => $h->user?->name, 'at' => $h->created_at]),
            'consent' => $s->consents()->latest()->first(),
            'bank' => $s->bankAccount?->summary(),
        ];
    }

    /** The officer adds or corrects the student's bank account during verification. */
    public function saveBank(Request $r, Application $application)
    {
        $this->authorizeLga($r, $application->student->lga_id);
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);
        $check = $application->checks()->where('type', 'bank')->first();
        if ($check?->status === 'verified') {
            throw ValidationException::withMessages(['bank' => 'The Bank account check is already verified. Set it back to pending to change the account.']);
        }
        app(\App\Services\Banking\BankAccountService::class)->saveForStudent($application->student, $data, $r->user());

        return $this->show($r, $application->fresh());
    }

    /**
     * A student already in school says they are already on the scholarship: the officer confirms it (they continue
     * without competing) or rejects it (they compete for a new award on their CGPA).
     */
    public function scholarClaim(Request $r, Application $application)
    {
        abort_unless($application->applicant_type === 'existing', 422, 'This student is not applying as already in school.');
        abort_unless(\App\Support\ContinuingScholars::claimsOpen(), 422, \App\Support\ContinuingScholars::everyoneCompetes()
            ? 'Everyone competes for places this session (Settings), so claims to be on the scholarship are not used.'
            : 'Students cannot claim to be on the scholarship (Settings).');
        $data = $r->validate(['decision' => 'required|in:confirmed,rejected', 'note' => 'nullable|string|max:500']);
        if (in_array($application->status, ['selected', 'awarded'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['decision' => 'The student has already been selected or awarded.']);
        }
        $application->update(['scholar_claim' => $data['decision'], 'scholar_claim_by' => $r->user()->id, 'scholar_claim_at' => now()]);
        Audit::log('application.scholar_claim', $application, $data);
        // Continuing or not changes the eligibility rules (CGPA minimum), so look again.
        app(\App\Services\ApplicationService::class)->recompute($application->fresh(), $r->user());

        return \App\Support\ContinuingScholars::state($application->fresh());
    }

    public function setCheck(Request $r, Application $application, string $type)
    {
        $this->authorizeLga($r, $application->student->lga_id);
        $data = $r->validate([
            'status' => 'required|in:verified,rejected,needs_correction,pending',
            'reason' => 'nullable|string|max:1000',
        ]);
        abort_unless(DocumentCheckService::canDecide($r->user(), $type), 403, 'Your role cannot decide this check.');
        if ($type === 'bank' && $data['status'] === 'verified') {
            $acc = $application->student->bankAccount;
            if (! $acc) {
                throw ValidationException::withMessages(['status' => 'Add the student\'s bank account before verifying this check.']);
            }
            if ($acc->name_check === 'mismatch' && ! ($data['reason'] ?? null)) {
                throw ValidationException::withMessages(['reason' => 'The bank name does not match the student. Give a reason to verify it anyway.']);
            }
        }
        $accepted = 0;
        if ($data['status'] === 'verified') {
            // Verifying a check also accepts its documents nobody has reviewed yet.
            $accepted = $this->links->beforeCheckVerified($application, $type, $r->user());
        }
        if ($data['status'] === 'pending') {
            $this->apps->setCheckSystem($application, $type, 'pending', $data['reason'] ?? null, $r->user());
        } else {
            $this->apps->setCheck($application, $type, $data['status'], $data['reason'] ?? null, $r->user());
        }

        return $this->show($r, $application->fresh()) + ['accepted_documents' => $accepted];
    }

    public function reviewDocument(Request $r, Document $document)
    {
        $this->authorizeLga($r, $document->student->lga_id);
        $data = $r->validate(['status' => 'required|in:verified,rejected,needs_correction', 'reason' => 'required_unless:status,verified|nullable|string|max:1000']);
        $document->update(['status' => $data['status'], 'review_reason' => $data['reason'] ?? null, 'reviewed_by' => $r->user()->id, 'reviewed_at' => now()]);
        Audit::log('document.'.$data['status'], $document, ['reason' => $data['reason'] ?? null]);

        // Keep the document's verification check in step (only if this officer may decide it).
        $link = $this->links->afterDocumentReview($document->fresh(['type', 'student', 'application']), $r->user());
        $app = $document->application ?? $document->student->latestApplication;
        if (! $app) {
            return ['document' => $document, 'link' => $link];
        }

        return $this->show($r, $app->fresh()) + ['document' => $document->fresh(), 'link' => $link];
    }

    public function reviewFace(Request $r, FaceCapture $capture)
    {
        $this->authorizeLga($r, $capture->student->lga_id);
        $data = $r->validate(['decision' => 'required|in:pass,flag']);
        $capture->update(['match_band' => $data['decision']]);
        Audit::log('face.reviewed', $capture, $data);

        return $capture->only(['id', 'match_band']);
    }

    public function assign(Request $r, Application $application)
    {
        $data = $r->validate(['officer_id' => ['required', Rule::exists('users', 'id')->where('type', 'staff')]]);
        $application->update(['assigned_officer_id' => $data['officer_id']]);
        Audit::log('application.assigned', $application, $data);

        return ['assigned_officer' => User::find($data['officer_id'])->only(['id', 'name'])];
    }

    public function accept(Request $r, Application $application)
    {
        $this->authorizeLga($r, $application->student->lga_id);
        $data = $r->validate(['note' => 'nullable|string|max:1000']);
        $this->apps->accept($application, $r->user(), $data['note'] ?? null);

        return $this->show($r, $application->fresh());
    }

    public function reject(Request $r, Application $application)
    {
        $data = $r->validate(['reason' => 'required|string|max:1000']);
        $this->apps->reject($application, $data['reason'], $r->user());

        return $this->show($r, $application->fresh());
    }

    public function decideAppeal(Request $r, Application $application)
    {
        $data = $r->validate(['decision' => 'required|in:upheld,dismissed', 'note' => 'required|string|max:1000']);
        $appeal = $application->appeals()->where('status', 'open')->firstOrFail();
        $appeal->update(['status' => $data['decision'], 'decision_note' => $data['note'], 'decided_by' => $r->user()->id]);
        if ($data['decision'] === 'upheld') {
            $application->transition('under_verification', 'Appeal upheld: '.$data['note'], $r->user());
            $application->checks()->whereIn('status', ['rejected'])->update(['status' => 'pending', 'reason' => null]);
        } else {
            $application->transition('rejected', 'Appeal dismissed: '.$data['note'], $r->user());
        }
        Audit::log('appeal.'.$data['decision'], $appeal);

        return $this->show($r, $application->fresh());
    }

    public function officers()
    {
        return User::role(['verification_officer', 'indigene_officer'])->where('is_active', true)->orderBy('name')->get(['id', 'name']);
    }

    private function authorizeLga(Request $r, ?int $lgaId): void
    {
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($lgaId, $lgas), 403, 'This case is outside your LGA.');
    }
}
