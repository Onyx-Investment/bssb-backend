<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportBatch extends Model
{
    protected $fillable = ['kind', 'source_name', 'original_filename', 'file_path', 'headers', 'column_map', 'status', 'total_rows', 'processed_rows', 'valid_rows', 'warning_rows', 'error_rows', 'duplicate_rows', 'committed_rows', 'failure_message', 'uploaded_by', 'commit_requested_by', 'committed_by', 'committed_at', 'rolled_back_by', 'rolled_back_at'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'column_map' => 'array',
            'committed_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function committer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }
}
