<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BiometricEnrolment extends Model
{
    protected $fillable = ['student_id', 'verification_centre_id', 'appointment_id', 'status', 'officer_id', 'dedup_result', 'enrolled_at'];

    protected function casts(): array
    {
        return [
            'dedup_result' => 'array',
            'enrolled_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(FingerprintTemplate::class);
    }

    public function exceptions(): HasMany
    {
        return $this->hasMany(BiometricException::class);
    }

    public function centre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'verification_centre_id');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }
}
