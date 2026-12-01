<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRound extends Model
{
    protected $fillable = ['scholarship_programme_id', 'name', 'amount_mode', 'flat_amount', 'category_amounts', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['category_amounts' => 'array', 'flat_amount' => 'float'];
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

    /** The amount for one student under this round's amount mode (per-student rounds start at 0 until set). */
    public function amountFor(?string $category): float
    {
        return match ($this->amount_mode) {
            'flat' => (float) $this->flat_amount,
            'by_category' => (float) ($this->category_amounts[$category ?? ''] ?? 0),
            default => 0.0,
        };
    }
}
