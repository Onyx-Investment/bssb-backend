<?php

namespace App\Models;

use App\Models\Concerns\HasBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A secondary school student's own bank account (used when the money is paid to the student). */
class SecondaryStudentAccount extends Model
{
    use HasBankAccount;

    protected $fillable = ['secondary_pupil_id', 'bank_code', 'bank_name', 'account_number', 'account_last4', 'account_number_hash', 'account_name', 'resolved_name', 'name_check', 'account_checked_at'];

    public function pupil(): BelongsTo
    {
        return $this->belongsTo(SecondaryPupil::class, 'secondary_pupil_id');
    }
}
