<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FingerprintTemplate extends Model
{
    protected $fillable = ['biometric_enrolment_id', 'finger', 'template', 'template_2', 'format', 'quality', 'scanner_model', 'scanner_serial'];

    protected $hidden = ['template', 'template_2'];

    protected function casts(): array
    {
        return [
            'template' => 'encrypted',
            'template_2' => 'encrypted',
        ];
    }

    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(BiometricEnrolment::class, 'biometric_enrolment_id');
    }
}
