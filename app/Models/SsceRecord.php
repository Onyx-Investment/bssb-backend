<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SsceRecord extends Model
{
    protected $fillable = ['student_id', 'exam_body', 'exam_year', 'exam_number', 'exam_type', 'subjects'];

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
}
