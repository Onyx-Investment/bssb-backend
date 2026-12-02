<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = ['payment_round_id', 'payee', 'purpose', 'student_id', 'secondary_pupil_id', 'secondary_school_id', 'application_id', 'payment_schedule_id', 'amount', 'status', 'verification_method',
        'verification_note', 'verified_by', 'verified_at', 'note', 'paid_at',
        'transfer_reference', 'transfer_code', 'transfer_status', 'transfer_message', 'transfer_attempts'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'verified_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(PaymentRound::class, 'payment_round_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function pupil(): BelongsTo
    {
        return $this->belongsTo(SecondaryPupil::class, 'secondary_pupil_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(SecondarySchool::class, 'secondary_school_id');
    }

    /** Who the money goes to: the student, the pupil's school or the pupil's guardian. */
    public function payeeName(): string
    {
        return match ($this->payee) {
            'school' => $this->school?->name ?? '',
            'guardian' => $this->pupil?->guardian_name ?? '',
            'self' => $this->pupil?->full_name ?? '',
            default => $this->student?->full_name ?? '',
        };
    }

    /** The bank account the money is paid into, as [bank_code, bank_name, account_number, account_name, summary]. */
    public function account(): ?array
    {
        $owner = match ($this->payee) {
            'school' => $this->school,
            'guardian' => $this->pupil,
            'self' => $this->pupil?->ownAccount,
            default => $this->student?->bankAccount,
        };
        if (! $owner || ! $owner->account_last4) {
            return null;
        }

        return [
            'bank_code' => $owner->bank_code, 'bank_name' => $owner->bank_name, 'account_number' => $owner->account_number,
            'account_name' => $owner->account_name, 'summary' => $owner instanceof StudentBankAccount ? $owner->summary() : $owner->bankSummary(),
        ];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PaymentSchedule::class, 'payment_schedule_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
