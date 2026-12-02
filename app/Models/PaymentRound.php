<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRound extends Model
{
    protected $fillable = ['scholarship_programme_id', 'name', 'amount_mode', 'flat_amount', 'category_amounts', 'allowance_amount', 'pay_to', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['category_amounts' => 'array', 'flat_amount' => 'float', 'allowance_amount' => 'float'];
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(ScholarshipProgramme::class, 'scholarship_programme_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(PaymentSchedule::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The amount for one beneficiary under this round's amount mode.
     * Category: institution type for tertiary students, junior/senior for secondary pupils.
     * Per-student mode: 0 until set for tertiary; the pupil's recorded school fee for secondary.
     */
    public function amountFor(?string $category, ?float $ownFee = null): float
    {
        return match ($this->amount_mode) {
            'flat' => (float) $this->flat_amount,
            'by_category' => (float) ($this->category_amounts[$category ?? ''] ?? 0),
            default => (float) ($ownFee ?? 0),
        };
    }
}
