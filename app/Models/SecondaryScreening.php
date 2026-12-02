<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Screening of a secondary school student at a verification centre: live photo and fingerprints. */
class SecondaryScreening extends Model
{
    protected $fillable = ['secondary_pupil_id', 'verification_centre_id', 'photo_path', 'liveness_passed', 'liveness_score', 'photo_match_score', 'photo_band', 'photo_taken_at',
        'status', 'exceptions', 'dedup_result', 'duplicate_note', 'duplicate_cleared_by', 'officer_id', 'enrolled_at'];

    protected $hidden = ['photo_path'];

    protected function casts(): array
    {
        return ['exceptions' => 'array', 'dedup_result' => 'array', 'liveness_passed' => 'boolean', 'photo_taken_at' => 'datetime', 'enrolled_at' => 'datetime'];
    }

    public function pupil(): BelongsTo
    {
        return $this->belongsTo(SecondaryPupil::class, 'secondary_pupil_id');
    }

    public function fingerprints(): HasMany
    {
        return $this->hasMany(SecondaryFingerprint::class);
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'officer_id');
    }

    /** Fingerprints done, no duplicate left open and every exception approved. */
    public function complete(): bool
    {
        return in_array($this->status, ['enrolled', 'enrolled_with_exception'], true)
            && collect($this->exceptions ?? [])->every(fn ($e) => ! empty($e['approved_at']))
            && $this->photo_band !== 'flag';
    }
}
