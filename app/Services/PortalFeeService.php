<?php

namespace App\Services;

use App\Models\PortalFee;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Models\User;
use App\Services\Banking\Paystack;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Portal access fee. When the super admin switches it on, a student pays once per session (programme)
 * through Paystack Checkout before using the portal. A payment counts only after Paystack confirms it
 * (on return to the portal, or by webhook) for the full amount. Senior officers can waive it.
 */
class PortalFeeService
{
    public function __construct(private Paystack $paystack) {}

    public static function settings(): array
    {
        $s = (array) Settings::get('portal_fee', []);

        return [
            'enabled' => (bool) ($s['enabled'] ?? false),
            'amount' => (float) ($s['amount'] ?? 0),
            'description' => (string) ($s['description'] ?? 'Portal access fee'),
            'enabled_at' => $s['enabled_at'] ?? null,
        ];
    }

    public static function save(bool $enabled, float $amount, string $description): array
    {
        $old = self::settings();
        // When it is switched on: students who had already submitted their application before then are not asked to pay.
        $enabledAt = $enabled ? ($old['enabled'] ? $old['enabled_at'] : now()->toIso8601String()) : null;
        Settings::put('portal_fee', ['enabled' => $enabled, 'amount' => round($amount, 2), 'description' => $description, 'enabled_at' => $enabledAt]);

        return self::settings();
    }

    /** The current tertiary programme: the fee is per session. */
    private function programme(): ?ScholarshipProgramme
    {
        return ScholarshipProgramme::active('tertiary');
    }

    /** Whether this student must still pay before using the portal. */
    public function required(Student $s): bool
    {
        $cfg = self::settings();
        if (! $cfg['enabled'] || $cfg['amount'] <= 0 || ! ($p = $this->programme())) {
            return false;
        }

        if ($cfg['enabled_at'] && \App\Models\Application::where('student_id', $s->id)->where('scholarship_programme_id', $p->id)
            ->whereNotNull('submitted_at')->where('submitted_at', '<', $cfg['enabled_at'])->exists()) {
            return false; // applied before the fee was introduced
        }

        return ! PortalFee::where('student_id', $s->id)->where('scholarship_programme_id', $p->id)->whereIn('status', ['paid', 'waived'])->exists();
    }

    public function status(Student $s): array
    {
        $cfg = self::settings();
        $p = $this->programme();
        $done = $p ? PortalFee::where('student_id', $s->id)->where('scholarship_programme_id', $p->id)->whereIn('status', ['paid', 'waived'])->latest('id')->first() : null;

        return [
            'required' => $this->required($s),
            'enabled' => $cfg['enabled'],
            'amount' => $cfg['amount'],
            'description' => $cfg['description'],
            'session' => $p?->session,
            'paid' => $done ? ['status' => $done->status, 'reference' => $done->reference, 'amount' => (float) $done->amount, 'paid_at' => $done->paid_at] : null,
        ];
    }

    /** Starts a Paystack checkout and returns the page the student is sent to. */
    public function initialize(Student $s): array
    {
        if (! $this->required($s)) {
            throw ValidationException::withMessages(['fee' => 'There is nothing to pay.']);
        }
        if (! $this->paystack->configured()) {
            throw ValidationException::withMessages(['fee' => 'Online payment is not available at the moment. Please try again later.']);
        }
        $cfg = self::settings();
        $p = $this->programme();
        $fee = PortalFee::create([
            'student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'amount' => $cfg['amount'],
            'reference' => 'bsgfee-'.$s->id.'-'.Str::lower(Str::random(12)), 'status' => 'pending',
        ]);
        $email = $s->email ?: 'student'.$s->id.'@'.(parse_url(config('app.url'), PHP_URL_HOST) ?: 'bsguss.local');
        $res = $this->paystack->initializeTransaction([
            'email' => $email,
            'amount' => (int) round($cfg['amount'] * 100),
            'reference' => $fee->reference,
            'currency' => 'NGN',
            'callback_url' => rtrim(config('bsguss.student_portal_url'), '/').'/pay/callback',
            'metadata' => ['purpose' => 'portal_fee', 'student_id' => $s->id, 'session' => $p->session,
                'custom_fields' => [['display_name' => 'Student', 'variable_name' => 'student', 'value' => $s->full_name], ['display_name' => 'Phone', 'variable_name' => 'phone', 'value' => $s->phone]]],
        ]);
        if (! $res['ok']) {
            // Paystack never opened a payment page for this reference, so there is nothing to keep.
            $fee->delete();
            throw ValidationException::withMessages(['fee' => 'Could not start the payment: '.$res['message']]);
        }
        Audit::log('portal_fee.started', $fee, ['amount' => (float) $fee->amount]);

        return ['authorization_url' => $res['authorization_url'], 'reference' => $fee->reference];
    }

    /** Asks Paystack whether the payment went through. Safe to call again. */
    public function verify(string $reference, ?Student $student = null): PortalFee
    {
        $fee = PortalFee::where('reference', $reference)->when($student, fn ($q) => $q->where('student_id', $student->id))->firstOrFail();
        if (in_array($fee->status, ['paid', 'waived'], true)) {
            return $fee;
        }
        $r = $this->paystack->verifyTransaction($reference);
        if ($r === null) {
            return $fee; // Paystack not reachable: stays pending; the webhook or a later check settles it.
        }
        $this->apply($fee, $r);

        return $fee->fresh();
    }

    /** A webhook charge.success for a portal fee. */
    public function handleCharge(array $data): void
    {
        $fee = PortalFee::where('reference', $data['reference'] ?? '')->first();
        if ($fee && in_array($fee->status, ['pending', 'failed'], true)) {
            // Re-check with Paystack rather than trusting the webhook body alone.
            if ($r = $this->paystack->verifyTransaction($fee->reference)) {
                $this->apply($fee, $r);
            }
        }
    }

    private function apply(PortalFee $fee, array $r): void
    {
        if (($r['status'] ?? null) === 'success' && (int) ($r['amount'] ?? 0) >= (int) round($fee->amount * 100) && strtoupper($r['currency'] ?? 'NGN') === 'NGN') {
            $fee->update(['status' => 'paid', 'paid_at' => $r['paid_at'] ?? now(), 'channel' => $r['channel'] ?? null, 'gateway_response' => mb_substr((string) ($r['gateway_response'] ?? 'Approved'), 0, 255)]);
            Audit::log('portal_fee.paid', $fee, ['amount' => (float) $fee->amount, 'channel' => $fee->channel]);
        } elseif (in_array($r['status'] ?? null, ['failed', 'reversed'], true) || (($r['status'] ?? null) === 'success')) {
            // "abandoned" / "ongoing" stay pending: the student may still finish on Paystack's page.
            // A "success" for less than the fee is not accepted.
            $fee->update(['status' => 'failed', 'gateway_response' => mb_substr((string) (($r['status'] ?? '') === 'success' ? 'Amount paid is less than the fee' : ($r['gateway_response'] ?? $r['status'])), 0, 255)]);
            Audit::log('portal_fee.failed', $fee, ['status' => $r['status'] ?? null]);
        }
    }

    public function waive(Student $s, User $by, string $reason): PortalFee
    {
        $p = $this->programme();
        abort_unless($p, 422, 'There is no current programme.');
        abort_unless($this->required($s), 422, 'This student has already paid or been waived for this session.');
        $fee = PortalFee::create([
            'student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'amount' => 0, 'reference' => 'bsgwaiver-'.$s->id.'-'.Str::lower(Str::random(8)),
            'status' => 'waived', 'paid_at' => now(), 'waived_by' => $by->id, 'waiver_reason' => $reason,
        ]);
        Audit::log('portal_fee.waived', $fee, ['student' => $s->id, 'reason' => $reason]);

        return $fee;
    }
}
