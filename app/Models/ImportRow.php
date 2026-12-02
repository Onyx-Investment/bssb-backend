<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportRow extends Model
{
    protected $fillable = ['import_batch_id', 'secondary_pupil_id', 'row_number', 'raw', 'normalised', 'status', 'errors', 'warnings', 'duplicate_of_student_id', 'duplicate_of_row', 'student_id', 'excluded'];

    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'normalised' => 'array',
            'errors' => 'array',
            'warnings' => 'array',
            'excluded' => 'boolean',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'duplicate_of_student_id');
    }
}
