<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionRecord extends Model
{
    protected $fillable = ['student_id', 'institution_id', 'course_id', 'faculty', 'department', 'admission_session', 'admission_type', 'jamb_admission_number', 'school_id_number', 'current_level', 'acceptance_status', 'is_scholarship_admission'];

    protected function casts(): array
    {
        return [
            'is_scholarship_admission' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
