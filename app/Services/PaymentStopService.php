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
 * Stopping a student's payments by hand: the student is left out of new payment rounds, their unpaid payments
 * that are not yet in a bank schedule are put on hold, and finance cannot verify or release them until a
 * supervisor resumes. Payments already in a bank schedule are reported so the schedule can be cancelled.
 */
class PaymentStopService
{
    public const NOTE_PREFIX = 'Payment stopped: ';

    /** What every screen shows about a stop, or null when the student is being paid. */
    public static function of(?Model $who): ?array
    {
        if (! $who || ! $who->payment_stopped_at) {
            return null;
        }

        return [
            'stopped_at' => $who->payment_stopped_at?->toIso8601String(),
            'reason' => $who->payment_stop_reason,
            'by' => $who->relationLoaded('paymentStopper') ? $who->paymentStopper?->name : null,
        ];
    }

    /** @return array{held: int, in_schedule: int} */
    public function stop(Student|SecondaryPupil $who, string $reason, User $by): array
    {
        if ($who->payment_stopped_at) {
            throw ValidationException::withMessages(['payment' => 'Payments for this student are already stopped.']);
        }
        $held = 0;
        DB::transaction(function () use ($who, $reason, $by, &$held) {
            $who->forceFill(['payment_stopped_at' => now(), 'payment_stop_reason' => $reason, 'payment_stopped_by' => $by->id])->save();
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
            $who->forceFill(['payment_stopped_at' => null, 'payment_stop_reason' => null, 'payment_stopped_by' => null])->save();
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
