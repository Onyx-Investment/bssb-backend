<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecondaryPupilDocument extends Model
{
    public const KINDS = [
        'indigence_letter' => 'Letter confirming need (ward or district head, or LGA social welfare)',
        'school_letter' => 'Letter from the school confirming the student is enrolled',
        'passport' => 'Passport photograph of the student',
        'other' => 'Other supporting document',
    ];

    protected $fillable = ['secondary_pupil_id', 'kind', 'path', 'original_name', 'mime', 'size', 'uploaded_by'];

    protected $hidden = ['path'];

    public function pupil(): BelongsTo
    {
        return $this->belongsTo(SecondaryPupil::class, 'secondary_pupil_id');
    }
}
