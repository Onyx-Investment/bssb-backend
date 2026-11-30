<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BiometricException extends Model
{
    protected $fillable = ['biometric_enrolment_id', 'finger', 'reason', 'note', 'evidence_path', 'recorded_by', 'approved_by', 'approved_at'];

    protected $hidden = ['evidence_path'];

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(BiometricEnrolment::class, 'biometric_enrolment_id');
    }
}
