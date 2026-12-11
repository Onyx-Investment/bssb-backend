<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\SecondaryPupil;
use App\Models\Student;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stopping a student's payments by hand, in two steps: an officer asks, a different supervisor approves
 * (the super admin may approve their own). Once stopped, the student is left out of new payment rounds, their unpaid payments
 * that are not yet in a bank schedule are put on hold, and finance cannot verify or release them until a
 * supervisor resumes. Payments already in a bank schedule are reported so the schedule can be cancelled.
 */
class PaymentStopService
{
    public const NOTE_PREFIX = 'Payment stopped: ';

    /**
     * What every screen shows: a stop in force ("stopped") or one waiting for a second officer ("requested"),
     * or null when the student is being paid normally.
     */
    public static function of(?Model $who): ?array
    {
        if (! $who) {
            return null;
        }
        $name = fn (string $rel) => $who->relationLoaded($rel) ? $who->{$rel}?->name : null;
        if ($who->payment_stopped_at) {
            return [
                'state' => 'stopped',
                'stopped_at' => $who->payment_stopped_at?->toIso8601String(),
                'reason' => $who->payment_stop_reason,
                'by' => $name('paymentStopper'),
                'approved_by' => $name('paymentStopApprover'),
            ];
        }
        if ($who->payment_stop_requested_at) {
            return [
                'state' => 'requested',
                'stopped_at' => null,
                'requested_at' => $who->payment_stop_requested_at?->toIso8601String(),
                'reason' => $who->payment_stop_request_reason,
                'by' => $name('paymentStopRequester'),
                'requested_by_id' => $who->payment_stop_requested_by,
            ];
        }

        return null;
    }

    /** Relations that name the people involved, for eager loading. */
    public const PEOPLE = ['paymentStopper:id,name', 'paymentStopApprover:id,name', 'paymentStopRequester:id,name'];

    /** First step: an officer asks for the stop. Nothing changes for the student until a supervisor approves. */
    public function request(Student|SecondaryPupil $who, string $reason, User $by): void
    {
        if ($who->payment_stopped_at) {
            throw ValidationException::withMessages(['payment' => 'Payments for this student are already stopped.']);
        }
        if ($who->payment_stop_requested_at) {
            throw ValidationException::withMessages(['payment' => 'A stop for this student is already waiting for approval.']);
        }
        $who->forceFill(['payment_stop_requested_at' => now(), 'payment_stop_request_reason' => $reason, 'payment_stop_requested_by' => $by->id])->save();
        Audit::log('payments.stop_requested', $who, ['reason' => $reason]);
    }

    /**
     * Second step: a different supervisor approves, and the stop takes effect.
     *
     * @return array{held: int, in_schedule: int}
     */
    public function approve(Student|SecondaryPupil $who, User $by): array
    {
        if (! $who->payment_stop_requested_at) {
            throw ValidationException::withMessages(['payment' => 'There is no stop waiting for approval for this student.']);
        }
        if ($who->payment_stop_requested_by === $by->id && ! $by->canApproveOwn()) {
            throw ValidationException::withMessages(['payment' => 'You asked for this stop, so another supervisor must approve it.']);
        }
        $requester = User::find($who->payment_stop_requested_by) ?? $by;
        $reason = (string) $who->payment_stop_request_reason;
        $res = $this->stop($who, $reason, $requester, $by);
        Audit::log('payments.stop_approved', $who, ['requested_by' => $requester->id, 'self_approved' => $requester->id === $by->id]);

        return $res;
    }

    public function reject(Student|SecondaryPupil $who, string $note, User $by): void
    {
        if (! $who->payment_stop_requested_at) {
            throw ValidationException::withMessages(['payment' => 'There is no stop waiting for approval for this student.']);
        }
        $reason = $who->payment_stop_request_reason;
        $who->forceFill(['payment_stop_requested_at' => null, 'payment_stop_request_reason' => null, 'payment_stop_requested_by' => null])->save();
        Audit::log('payments.stop_rejected', $who, ['reason' => $reason, 'note' => $note]);
    }

    /** @return array{held: int, in_schedule: int} */
    private function stop(Student|SecondaryPupil $who, string $reason, User $by, User $approver): array
    {
        if ($who->payment_stopped_at) {
            throw ValidationException::withMessages(['payment' => 'Payments for this student are already stopped.']);
        }
        $held = 0;
        DB::transaction(function () use ($who, $reason, $by, $approver, &$held) {
            $who->forceFill([
                'payment_stopped_at' => now(), 'payment_stop_reason' => $reason, 'payment_stopped_by' => $by->id, 'payment_stop_approved_by' => $approver->id,
                'payment_stop_requested_at' => null, 'payment_stop_request_reason' => null, 'payment_stop_requested_by' => null,
            ])->save();
            $held = $this->payments($who)->whereIn('status', ['pending', 'verified', 'failed'])->whereNull('payment_schedule_id')
                ->update(['status' => 'held', 'note' => mb_substr(self::NOTE_PREFIX.$reason, 0, 500)]);
        });
        $inSchedule = $this->payments($who)->where('status', 'scheduled')->count();
        Audit::log('payments.stopped', $who, ['reason' => $reason, 'held' => $held, 'in_schedule' => $inSchedule]);

        return ['held' => $held, 'in_schedule' => $inSchedule];
    }

    /** @return array{released: int} */
    public function resume(Student|SecondaryPupil $who, string $note, User $by): array
    {
        if (! $who->payment_stopped_at) {
            throw ValidationException::withMessages(['payment' => 'Payments for this student are not stopped.']);
        }
        $released = 0;
        DB::transaction(function () use ($who, &$released) {
            $who->forceFill(['payment_stopped_at' => null, 'payment_stop_reason' => null, 'payment_stopped_by' => null, 'payment_stop_approved_by' => null])->save();
            // Only payments this stop held go back; holds for other reasons (award ended, finance) stay.
            $released = $this->payments($who)->where('status', 'held')->where('note', 'like', self::NOTE_PREFIX.'%')
                ->update(['status' => 'pending', 'note' => null, 'verified_at' => null, 'verified_by' => null, 'verification_method' => null]);
        });
        Audit::log('payments.resumed', $who, ['note' => $note, 'released' => $released]);

        return ['released' => $released];
    }

    /** Refuses a step on a payment whose student is stopped. */
    public static function guard(Payment $payment): void
    {
        $who = $payment->secondary_pupil_id ? $payment->pupil : $payment->student;
        if ($who?->payment_stopped_at) {
            throw ValidationException::withMessages(['payment' => 'Payments for '.$payment->payeeName().' are stopped ('.$who->payment_stop_reason.'). A supervisor must resume them first (Payment stoppages).']);
        }
    }

    private function payments(Student|SecondaryPupil $who)
    {
        return $who instanceof SecondaryPupil
            ? Payment::where('secondary_pupil_id', $who->id)
            : Payment::where('student_id', $who->id)->whereNull('secondary_pupil_id');
    }
}
