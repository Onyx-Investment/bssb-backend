<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\URL;

class Document extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'student_id', 'application_id', 'document_type_id', 'path', 'original_name', 'mime', 'size', 'sha256',
        'metadata', 'status', 'review_reason', 'reviewed_by', 'reviewed_at',
    ];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo { return $this->belongsTo(Student::class); }
    public function application(): BelongsTo { return $this->belongsTo(Application::class); }
    public function type(): BelongsTo { return $this->belongsTo(DocumentType::class, 'document_type_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }

    /** Short-lived signed URL. Callers must log access via AccessLogger before handing it out. */
    public function signedUrl(): string
    {
        return \App\Support\FileUrl::temporary(
            'files.document',
            now()->addMinutes(config('bsguss.documents.signed_url_minutes')),
            ['document' => $this->id]
        );
    }
}
