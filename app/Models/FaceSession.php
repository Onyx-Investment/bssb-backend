<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaceSession extends Model
{
    protected $fillable = ['student_id', 'context', 'token', 'challenge', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return [
            'challenge' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
