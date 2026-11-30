<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JambRecord extends Model
{
    protected $fillable = ['student_id', 'reg_no', 'exam_year', 'score', 'subjects', 'first_choice_institution', 'first_choice_institution_id', 'first_choice_course',
        'second_choice_institution', 'second_choice_institution_id', 'second_choice_course'];

    protected function casts(): array
    {
        return [
            'subjects' => 'array',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function firstChoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Institution::class, 'first_choice_institution_id');
    }

    public function secondChoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Institution::class, 'second_choice_institution_id');
    }
}
