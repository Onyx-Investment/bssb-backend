<?php

namespace App\Services\Banking;

use App\Jobs\SendPaystackTransfers;
use App\Models\Payment;
use App\Models\PaymentSchedule;
use App\Models\User;
use App\Services\FinanceService;
use App\Support\Audit;
use App\Support\Integrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pays an approved bank schedule straight into each beneficiary's account through Paystack Transfers.
 *
 * Safety:
 *  - only a schedule approved by a second officer can be paid, and only once;
 *  - the Paystack balance must cover the whole schedule before anything is sent;
 *  - each payment gets a fixed reference per attempt, saved before it is sent, so Paystack refuses a repeat;
 *  - a payment whose result is not known stays "sending" until Paystack confirms it (webhook or Check status);
 *  - a failed or reversed transfer returns the payment for checking, as a bank return does.
 */
class PaystackTransferService
{
    public const BATCH = 100;

    public function __construct(private Paystack $paystack, private FinanceService $finance) {}

    /** Checks, then queues the transfers. */
    public function start(PaymentSchedule $s, User $by): array
    {
        if (! Integrations::transfersEnabled()) {
            throw ValidationException::withMessages(['schedule' => 'Paying through Paystack is switched off. The super admin can switch it on in Settings → SMS and Paystack.']);
        }
        if (! $this->paystack->configured()) {
            throw ValidationException::withMessages(['schedule' => 'No Paystack secret key is set.']);
        }
        if (! in_array($s->status, ['approved', 'paying'], true)) {
            throw ValidationException::withMessages(['schedule' => 'Only an approved schedule can be paid.']);
        }
        if ($s->status === 'approved' && $s->method === 'paystack') {
            throw ValidationException::withMessages(['schedule' => 'This schedule is already being paid through Paystack.']);
        }
        $toSend = $s->payments()->where('status', 'scheduled')->with(['student.bankAccount', 'pupil.ownAccount', 'school'])->get();
        if ($toSend->isEmpty()) {
            throw ValidationException::withMessages(['schedule' => 'There is nothing left to send in this schedule.']);
        }
        $missing = $toSend->filter(fn (Payment $p) => ! $p->account())->count();
        if ($missing) {
            throw ValidationException::withMessages(['schedule' => "{$missing} ".($missing === 1 ? 'payment has' : 'payments have').' no bank account. Cancel the schedule, fix the accounts and prepare it again.']);
        }
        $total = (float) $toSend->sum('amount');
        $fees = (float) $toSend->sum(fn (Payment $p) => self::fee((float) $p->amount));
        $balance = $this->paystack->balance();
        if ($balance === null) {
            throw ValidationException::withMessages(['schedule' => 'The Paystack balance could not be read. Check the key and the connection, then try again.']);
        }
        if ($balance < $total + $fees) {
            throw ValidationException::withMessages(['schedule' => 'The Paystack balance (₦'.number_format($balance, 2).') is less than this schedule plus Paystack\'s transfer fees (₦'.number_format($total, 2).' + about ₦'.number_format($fees, 2).'). Fund the Paystack balance first.']);
        }

        $s->update(['status' => 'paying', 'method' => 'paystack', 'transfer_started_by' => $s->transfer_started_by ?? $by->id, 'transfer_started_at' => $s->transfer_started_at ?? now()]);
        Audit::log('finance.paystack_started', $s, ['count' => $toSend->count(), 'total' => $total, 'balance' => $balance]);
        SendPaystackTransfers::dispatch($s->id);

        return ['count' => $toSend->count(), 'total' => $total, 'fees' => $fees, 'balance' => $balance];
    }

    /** Paystack's fee for one transfer in naira (paid from the balance on top of the amount). */
    public static function fee(float $amount): float
    {
        return $amount <= 5000 ? 10.0 : ($amount <= 50000 ? 25.0 : 50.0);
    }

    /**
     * Sends the schedule's remaining payments in batches. Runs in the queue, or from "Check status" when no queue
     * worker is running ($maxBatches limits how much one request sends). One sender at a time per schedule.
     */
    public function send(PaymentSchedule $s, ?int $maxBatches = null): void
    {
        if ($s->status !== 'paying') {
            return;
        }
        $lock = Cache::lock("paystack-send-{$s->id}", 900);
        if (! $lock->get()) {
            return; // already being sent (the queue job or another check)
        }
        try {
            $this->sendBatches($s, $maxBatches);
        } finally {
            $lock->release();
        }
    }

    private function sendBatches(PaymentSchedule $s, ?int $maxBatches): void
    {
        $s->loadMissing('round');
        $batches = 0;
        $s->payments()->where('status', 'scheduled')->with(['student.bankAccount', 'pupil.ownAccount', 'school'])->orderBy('id')
            ->chunkById(self::BATCH, function ($payments) use ($s, $maxBatches, &$batches) {
                if ($maxBatches !== null && $batches++ >= $maxBatches) {
                    return false;
                }
                $items = [];
                foreach ($payments as $p) {
                    $acc = $p->account();
                    $recipient = $acc ? $this->recipientFor($acc) : ['ok' => false, 'message' => 'No bank account.'];
                    if (! $recipient['ok']) {
                        $this->fail($p, 'Could not register the account with Paystack: '.$recipient['message'], false);

                        continue;
                    }
                    // The reference is saved before sending: if this request is lost, the same reference is used again and Paystack will not pay twice.
                    $ref = $p->transfer_reference ?: strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s->reference).'-'.$p->id.'-'.($p->transfer_attempts + 1));
                    $p->update(['status' => 'sending', 'transfer_reference' => $ref, 'transfer_status' => 'queued', 'transfer_message' => null]);
                    $items[] = ['amount' => (int) round($p->amount * 100), 'reference' => $ref, 'reason' => $this->finance->narration($p, $s), 'recipient' => $recipient['recipient_code']];
                }
                if (! $items) {
                    return;
                }
                $res = $this->paystack->bulkTransfer($items);
                $refs = array_column($items, 'reference');
                if (! $res['ok']) {
                    if ($res['sent'] === false) {
                        // Paystack turned the request down (for example, low balance): nothing was sent; the payments wait to be sent again.
                        Payment::whereIn('transfer_reference', $refs)->update(['status' => 'scheduled', 'transfer_status' => null, 'transfer_message' => 'Not sent: '.$res['message']]);
                    } else {
                        Payment::whereIn('transfer_reference', $refs)->update(['transfer_status' => 'unknown', 'transfer_message' => $res['message'].' Use "Check status".']);
                    }
                    Audit::log('finance.paystack_batch_failed', $s, ['message' => $res['message'], 'count' => count($items)]);

                    return;
                }
                foreach ($res['items'] as $item) {
                    if ($p = Payment::where('transfer_reference', $item['reference'] ?? '')->first()) {
                        $this->apply($p, (string) ($item['status'] ?? 'pending'), $item['transfer_code'] ?? null, $item['reason'] ?? null);
                    }
                }
            });
        $this->finishIfDone($s->fresh());
    }

    /**
     * Settles a schedule being paid without waiting for the webhook or the queue: sends payments still waiting
     * (a batch at a time, so the request stays short), then asks Paystack how each sent transfer ended.
     */
    public function check(PaymentSchedule $s): array
    {
        $counts = ['checked' => 0, 'not_sent' => 0, 'unreachable' => 0, 'sent_now' => 0];
        // Only transfers sent before this check are asked about: one sent a moment ago may not show at Paystack yet.
        $alreadySending = $s->payments()->where('status', 'sending')->pluck('id');
        if ($s->status === 'paying' && $s->payments()->where('status', 'scheduled')->exists()) {
            $before = $s->payments()->where('status', 'scheduled')->count();
            $this->send($s, 2);
            $counts['sent_now'] = max(0, $before - $s->payments()->where('status', 'scheduled')->count());
        }
        foreach ($s->payments()->where('status', 'sending')->whereIn('id', $alreadySending)->get() as $p) {
            $r = $this->paystack->verifyTransfer($p->transfer_reference);
            $counts['checked']++;
            if ($r === null) {
                $counts['unreachable']++;
            } elseif (! $r['found']) {
                // Never reached Paystack: send again with the same reference.
                $p->update(['status' => 'scheduled', 'transfer_status' => null, 'transfer_message' => 'Not received by Paystack; will be sent again.']);
                $counts['not_sent']++;
            } else {
                $this->apply($p, $r['status'], $r['transfer_code'], $r['reason']);
            }
        }
        $s = $s->fresh();
        if ($counts['not_sent'] && $s->status === 'paying') {
            SendPaystackTransfers::dispatch($s->id);
        }
        $this->finishIfDone($s);
        $s = $s->fresh();

        // Where the schedule stands now, for the finance page.
        return $counts + [
            'status' => $s->status,
            'paid' => $s->payments()->where('status', 'paid')->count(),
            'paid_total' => (float) $s->payments()->where('status', 'paid')->sum('amount'),
            'sending' => $s->payments()->where('status', 'sending')->count(),
            'waiting' => $s->payments()->where('status', 'scheduled')->count(),
            // Transfers that failed leave the schedule (returned for checking); count them by their audit trail.
            'returned' => \App\Models\AuditLog::where('action', 'finance.paystack_failed')->where('data->schedule', $s->id)->count(),
        ];
    }

    /** A webhook event: transfer.success, transfer.failed or transfer.reversed. */
    public function handleEvent(string $event, array $data): void
    {
        $p = Payment::where('transfer_reference', $data['reference'] ?? '')->first();
        if (! $p || ! str_starts_with($event, 'transfer.')) {
            return;
        }
        $scheduleId = $p->payment_schedule_id;
        $this->apply($p, substr($event, 9), $data['transfer_code'] ?? null, $data['reason'] ?? ($data['failures'] ?? null));
        if ($s = PaymentSchedule::find($scheduleId)) {
            $this->finishIfDone($s);
        }
    }

    /** Records what Paystack says about one payment. */
    public function apply(Payment $p, string $status, ?string $code, $reason = null): void
    {
        $status = strtolower($status);
        $message = is_string($reason) ? $reason : null;
        if ($status === 'success') {
            if ($p->status !== 'paid') {
                $p->update(['status' => 'paid', 'paid_at' => now(), 'transfer_status' => 'success', 'transfer_code' => $code ?? $p->transfer_code, 'transfer_message' => null]);
                Audit::log('finance.paystack_paid', $p, ['reference' => $p->transfer_reference]);
            }
        } elseif (in_array($status, ['failed', 'reversed', 'abandoned', 'rejected'], true)) {
            if ($status === 'reversed' && $p->status === 'paid') {
                $p->update(['status' => 'failed', 'paid_at' => null]);
            }
            $this->fail($p, 'Paystack: transfer '.$status.($message ? " ({$message})" : ''), true, $status, $code);
        } elseif ($status === 'otp') {
            $p->update(['transfer_status' => 'otp', 'transfer_code' => $code, 'transfer_message' => 'Paystack asked for an OTP. Turn off OTP for transfers in the Paystack dashboard (Settings → Preferences), then use "Check status".']);
        } else {
            $p->update(['transfer_status' => $status ?: 'pending', 'transfer_code' => $code ?? $p->transfer_code]);
        }
    }

    /** A payment that was not paid goes back for checking, like a bank return, keeping its schedule for the record. */
    private function fail(Payment $p, string $message, bool $attempted, string $status = 'failed', ?string $code = null): void
    {
        $scheduleId = $p->payment_schedule_id;
        DB::transaction(function () use ($p, $message, $attempted, $status, $code) {
            $p->update([
                'status' => 'failed', 'note' => mb_substr($message, 0, 500), 'transfer_status' => $status, 'transfer_code' => $code ?? $p->transfer_code,
                'transfer_message' => mb_substr($message, 0, 500), 'transfer_attempts' => $p->transfer_attempts + ($attempted ? 1 : 0),
                'transfer_reference' => $attempted ? null : $p->transfer_reference, 'payment_schedule_id' => null,
            ]);
        });
        Audit::log('finance.paystack_failed', $p, ['message' => $message, 'schedule' => $scheduleId]);
        if ($s = PaymentSchedule::find($scheduleId)) {
            $this->finishIfDone($s);
        }
    }

    /** When nothing is waiting any more, the schedule is paid (returned payments have left it). */
    public function finishIfDone(PaymentSchedule $s): void
    {
        if ($s->status !== 'paying' || $s->payments()->whereIn('status', ['scheduled', 'sending'])->exists()) {
            return;
        }
        $paid = $s->payments()->where('status', 'paid');
        $s->update(['status' => 'paid', 'paid_at' => now(), 'bank_reference' => 'Paystack transfers', 'count' => $paid->count(), 'total' => $paid->sum('amount')]);
        Audit::log('finance.schedule_paid', $s, ['method' => 'paystack', 'paid' => $s->count]);
    }

    /** The Paystack recipient for an account, created once and reused. */
    private function recipientFor(array $acc): array
    {
        $key = hash('sha256', $acc['bank_code'].'|'.$acc['account_number']);
        if ($code = DB::table('paystack_recipients')->where('account_key', $key)->value('recipient_code')) {
            return ['ok' => true, 'recipient_code' => $code];
        }
        $r = $this->paystack->createRecipient((string) $acc['account_name'], (string) $acc['account_number'], (string) $acc['bank_code']);
        if ($r['ok']) {
            DB::table('paystack_recipients')->insert(['account_key' => $key, 'recipient_code' => $r['recipient_code'], 'account_name' => $acc['account_name'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return $r;
    }
}
