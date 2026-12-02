<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to add money to a programme's budget, approved or turned down by a second person. */
class BudgetTopup extends Model
{
    public const STATUSES = ['pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Turned down', 'cancelled' => 'Withdrawn'];

    protected $fillable = ['scholarship_programme_id', 'kind', 'amount', 'reason', 'reference', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'budget_after'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'budget_after' => 'decimal:2', 'decided_at' => 'datetime'];
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(ScholarshipProgramme::class, 'scholarship_programme_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
