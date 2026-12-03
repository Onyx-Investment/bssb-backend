<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student's portal access fee for one session (paid through Paystack, or waived by a senior officer). */
class PortalFee extends Model
{
    public const STATUSES = ['pending' => 'Started, not paid', 'paid' => 'Paid', 'failed' => 'Failed', 'waived' => 'Waived'];

    protected $fillable = ['student_id', 'scholarship_programme_id', 'amount', 'reference', 'status', 'channel', 'gateway_response', 'paid_at', 'waived_by', 'waiver_reason'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(ScholarshipProgramme::class, 'scholarship_programme_id');
    }

    public function waiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by');
    }
}
