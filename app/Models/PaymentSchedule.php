<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentSchedule extends Model
{
    protected $fillable = ['payment_round_id', 'reference', 'status', 'count', 'total', 'prepared_by', 'approved_by', 'approved_at', 'bank_reference', 'paid_at', 'method', 'transfer_started_by', 'transfer_started_at'];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'paid_at' => 'datetime', 'transfer_started_at' => 'datetime', 'total' => 'float'];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(PaymentRound::class, 'payment_round_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function transferStarter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transfer_started_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
