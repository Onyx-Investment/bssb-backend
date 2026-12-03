<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PortalFee;
use App\Models\Student;
use App\Services\PortalFeeService;
use App\Support\Audit;
use Illuminate\Http\Request;

/** Portal access fees: every payment with totals, a check with Paystack, and waivers. */
class PortalFeeController extends Controller
{
    public function __construct(private PortalFeeService $fees) {}

    public function index(Request $r)
    {
        $q = PortalFee::query()->with(['student:id,surname,first_name,other_names,phone,lga_id', 'student.lga:id,name', 'programme:id,session', 'waiver:id,name'])
            ->when($r->status, fn ($q, $v) => $q->where('status', $v))
            ->when($r->q, fn ($q, $v) => $q->where(fn ($w) => $w->where('reference', 'like', "%$v%")
                ->orWhereHas('student', fn ($s) => $s->where('surname', 'like', "%$v%")->orWhere('first_name', 'like', "%$v%")->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $v).'%'))))
            ->latest('id');
        $totals = PortalFee::selectRaw('status, count(*) c, coalesce(sum(amount),0) t')->groupBy('status')->get()->keyBy('status');

        return [
            'settings' => PortalFeeService::settings(),
            'totals' => collect(PortalFee::STATUSES)->map(fn ($label, $k) => ['label' => $label, 'count' => (int) ($totals[$k]->c ?? 0), 'amount' => (float) ($totals[$k]->t ?? 0)]),
            'fees' => $q->paginate(50)->through(fn (PortalFee $f) => $f->only(['id', 'reference', 'status', 'amount', 'channel', 'gateway_response', 'paid_at', 'created_at', 'waiver_reason']) + [
                'status_label' => PortalFee::STATUSES[$f->status],
                'student' => $f->student ? ['id' => $f->student->id, 'name' => $f->student->full_name, 'phone' => $f->student->phone, 'lga' => $f->student->lga?->name] : null,
                'session' => $f->programme?->session,
                'waived_by' => $f->waiver?->name,
            ]),
        ];
    }

    /** Ask Paystack again about a payment that is still pending. */
    public function check(PortalFee $fee)
    {
        return $this->fees->verify($fee->reference)->only(['id', 'status', 'gateway_response']);
    }

    public function waive(Request $r)
    {
        $data = $r->validate([
            'student_id' => 'required_without:phone|nullable|integer|exists:students,id',
            'phone' => 'required_without:student_id|nullable|string|max:20',
            'reason' => 'required|string|min:5|max:500',
        ], ['reason.required' => 'Say why the fee is waived.', 'phone.required_without' => 'Enter the student\'s phone number.']);
        $student = ! empty($data['student_id']) ? Student::findOrFail($data['student_id'])
            : Student::where('phone', \App\Support\Normalizer::phone($data['phone']))->first();
        if (! $student) {
            throw \Illuminate\Validation\ValidationException::withMessages(['phone' => 'No student has this phone number.']);
        }
        $fee = $this->fees->waive($student, $r->user(), $data['reason']);

        return $fee->only(['id', 'status', 'reference']) + ['student' => $student->full_name];
    }

    public function saveSettings(Request $r)
    {
        $data = $r->validate([
            'enabled' => 'required|boolean',
            'amount' => 'required_if:enabled,true|nullable|numeric|min:100|max:1000000',
            'description' => 'nullable|string|max:120',
        ], ['amount.required_if' => 'Set the amount before switching the fee on.', 'amount.min' => 'The fee must be at least ₦100.']);
        if ($data['enabled'] && ! app(\App\Services\Banking\Paystack::class)->configured()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['enabled' => 'Save a Paystack secret key first (Settings → SMS and Paystack).']);
        }
        $old = PortalFeeService::settings();
        $new = PortalFeeService::save($data['enabled'], (float) ($data['amount'] ?? $old['amount']), trim($data['description'] ?? '') ?: 'Portal access fee');
        Audit::log('settings.portal_fee', null, ['from' => $old, 'to' => $new]);

        return $new;
    }
}
