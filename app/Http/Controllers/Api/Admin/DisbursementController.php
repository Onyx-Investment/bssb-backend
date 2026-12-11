<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Student;
use App\Services\Biometrics\EnrolmentService;
use App\Services\Biometrics\FingerprintMatcher;
use App\Services\FinanceService;
use App\Support\Audit;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Disbursement desk: find the awarded student by thumbprint (1:N) or by search, confirm identity
 * (fingerprint 1:1, or by photo when no fingerprints were captured), capture the bank account and verify the payment.
 */
class DisbursementController extends Controller
{
    public function __construct(private FinanceService $finance, private FingerprintMatcher $matcher, private EnrolmentService $enrolment) {}

    private function awarded()
    {
        return Student::query()->whereHas('payments');
    }

    public function identify(Request $r)
    {
        $data = $r->validate(['template' => 'required|string|max:200000']);
        $res = $this->matcher->identify($data['template']);
        Audit::log('disbursement.identify', null, ['checked' => $res['checked'], 'matches' => count($res['matches'])]);
        if (! $res['checked']) {
            return ['checked' => false, 'message' => 'Fingerprint matching is not available right now. Search for the student instead.', 'students' => []];
        }
        $ids = collect($res['matches'])->pluck('student_id')->reject(fn ($id) => \App\Services\SecondaryScreeningService::isSecondarySubject((int) $id))->values();
        $students = $this->awarded()->whereIn('id', $ids)->with('lga:id,name')->get()
            ->sortBy(fn ($s) => $ids->search($s->id))->values()
            ->map(fn ($s) => $this->row($s) + ['score' => collect($res['matches'])->firstWhere('student_id', $s->id)['score'] ?? null]);

        return ['checked' => true, 'message' => $students->isEmpty() ? (($res['unreadable'] ?? false) ? 'The fingerprint could not be read clearly. Wipe the reader and the finger, then scan again.' : 'No awarded student matches this fingerprint.') : null, 'students' => $students];
    }

    public function search(Request $r)
    {
        $r->validate(['q' => 'required|string|min:2']);

        return $this->awarded()->search($r->q)->with('lga:id,name')->limit(20)->get()->map(fn ($s) => $this->row($s));
    }

    private function row(Student $s): array
    {
        return ['id' => $s->id, 'full_name' => $s->full_name, 'lga' => $s->lga?->name, 'date_of_birth' => $s->date_of_birth?->toDateString()];
    }

    public function show(Student $student)
    {
        Audit::access('student', $student->id, 'disbursement');
        $student->load(['lga:id,name', 'enrolment.templates:id,biometric_enrolment_id,finger', 'bankAccount', 'scholarshipAdmission.institution:id,name,acronym,category', 'scholarshipAdmission.course:id,name']);
        $adm = $student->scholarshipAdmission;

        return [
            'student' => [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'gender' => $student->gender,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'lga' => $student->lga?->name,
                'phone' => $student->phone,
                'institution' => $adm?->institution?->name,
                'course' => $adm?->course?->name ?? $adm?->department,
                'payment_stop' => \App\Services\PaymentStopService::of($student->loadMissing(\App\Services\PaymentStopService::PEOPLE)),
            ],
            'photos' => StudentPresenter::photos($student),
            'fingerprints' => [
                'enrolled' => in_array($student->enrolment?->status, ['enrolled', 'enrolled_with_exception'], true),
                'fingers' => $student->enrolment?->templates->pluck('finger') ?? [],
                'matcher_available' => $this->matcher->available(),
            ],
            'bank' => $student->bankAccount?->summary(),
            'require_presence' => \App\Support\DisbursementSettings::requirePresence(),
            'payments' => $student->payments()->with(['round:id,name,status', 'verifier:id,name'])->latest()->get()->map(fn (Payment $p) => [
                'id' => $p->id, 'round' => $p->round->name, 'round_status' => $p->round->status, 'amount' => $p->amount, 'status' => $p->status,
                'verification_method' => $p->verification_method, 'verified_by' => $p->verifier?->name, 'verified_at' => $p->verified_at, 'paid_at' => $p->paid_at, 'note' => $p->note,
            ]),
            'banks' => app(\App\Services\Banking\BankDirectory::class)->options(),
        ];
    }

    public function saveBank(Request $r, Student $student)
    {
        $data = $r->validate(['bank_code' => 'required|string|max:20', 'account_number' => 'required|string|max:20']);

        return app(\App\Services\Banking\BankAccountService::class)->saveForStudent($student, $data, $r->user())->summary();
    }

    /**
     * method=fingerprint: a fresh print, matched 1:1 against the student's enrolled prints.
     * method=manual: only when no fingerprints were captured, or by a supervisor; a note on how identity was confirmed is required.
     */
    public function verify(Request $r, Payment $payment)
    {
        $data = $r->validate(['method' => 'required|in:fingerprint,manual', 'template' => 'required_if:method,fingerprint|nullable|string|max:200000', 'note' => 'required_if:method,manual|nullable|string|max:500']);
        $student = $payment->student;
        $enrolled = in_array($student->enrolment?->status, ['enrolled', 'enrolled_with_exception'], true);

        if ($data['method'] === 'fingerprint') {
            $v = $this->enrolment->verify($student, $data['template'], 'disbursement', $r->user());
            if (! $v->matched) {
                throw ValidationException::withMessages(['template' => 'The fingerprint does not match this student. Try another finger, or ask a supervisor.']);
            }
            $note = 'Fingerprint matched (score '.round($v->score, 1).')';
        } else {
            if ($enrolled && ! $r->user()->hasAnyRole(['supervisor', 'super_admin'])) {
                throw ValidationException::withMessages(['method' => 'This student has fingerprints on file, so confirm with a fingerprint. Only a supervisor can confirm another way.']);
            }
            $note = $data['note'];
        }

        return $this->finance->verify($payment, $data['method'], $note, $r->user());
    }
}
