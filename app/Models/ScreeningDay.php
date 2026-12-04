<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One open screening day (see the screening_days migration). */
class ScreeningDay extends Model
{
    protected $fillable = ['verification_centre_id', 'date', 'times', 'updated_by'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'times' => 'array',
        ];
    }

    public function centre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'verification_centre_id');
    }
}
