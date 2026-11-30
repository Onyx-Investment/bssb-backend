<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FaceCapture extends Model
{
    protected $fillable = ['student_id', 'face_session_id', 'context', 'image_path', 'frame_paths', 'client_signals', 'liveness_passed', 'liveness_score', 'embedding', 'match_passport_score', 'match_legacy_score', 'match_reference_score', 'match_band', 'is_current', 'captured_by', 'device_info'];

    protected $hidden = ['embedding', 'image_path', 'frame_paths'];

    protected function casts(): array
    {
        return [
            'frame_paths' => 'array',
            'client_signals' => 'array',
            'liveness_passed' => 'boolean',
            'embedding' => 'encrypted:array',
            'is_current' => 'boolean',
            'device_info' => 'array',
            'liveness_score' => 'float',
            'match_passport_score' => 'float',
            'match_legacy_score' => 'float',
            'match_reference_score' => 'float',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function capturedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'captured_by');
    }
}
