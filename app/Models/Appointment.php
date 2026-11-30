<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    protected $fillable = ['student_id', 'verification_centre_id', 'appointment_date', 'slot', 'status', 'qr_token', 'checked_in_at', 'checked_in_by'];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date',
            'checked_in_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function centre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'verification_centre_id');
    }
}
