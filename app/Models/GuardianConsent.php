<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuardianConsent extends Model
{
    protected $fillable = ['student_id', 'guardian_name', 'relationship', 'phone', 'scope', 'otp_verified_at', 'attested_by', 'consent_document_id'];

    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'otp_verified_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'consent_document_id');
    }
}
