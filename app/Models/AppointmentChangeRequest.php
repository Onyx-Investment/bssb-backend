<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student's request to move their screening to another centre, or to another date or time. */
class AppointmentChangeRequest extends Model
{
    protected $fillable = [
        'student_id', 'appointment_id', 'type', 'from_centre_id', 'from_date', 'from_slot',
        'verification_centre_id', 'appointment_date', 'slot', 'reason', 'status', 'decided_by', 'decided_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'appointment_date' => 'date',
            'decided_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function centre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'verification_centre_id');
    }

    public function fromCentre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'from_centre_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** For the student portal and the officer list. */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'status' => $this->status,
            'reason' => $this->reason,
            'from' => ['centre' => $this->fromCentre?->name, 'date' => $this->from_date->toDateString(), 'slot' => $this->from_slot],
            'to' => ['centre_id' => $this->verification_centre_id, 'centre' => $this->centre?->name, 'date' => $this->appointment_date->toDateString(), 'slot' => $this->slot],
            'decision_note' => $this->decision_note,
            'decided_at' => $this->decided_at,
            'created_at' => $this->created_at,
        ];
    }
}
