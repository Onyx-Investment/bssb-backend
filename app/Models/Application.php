<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Application extends Model
{
    public const STEPS = ['personal', 'academic', 'admission', 'documents', 'photo', 'consent'];

    public const STATUSES = [
        'draft', 'submitted', 'under_verification', 'needs_correction', 'verified', 'eligible', 'ineligible',
        'assessed', 'shortlisted', 'selected', 'reserve', 'approved', 'awarded', 'rejected', 'withdrawn', 'appealed',
    ];

    protected $fillable = [
        'student_id', 'scholarship_programme_id', 'reference', 'status', 'channel', 'applicant_type', 'scholar_claim', 'scholar_claim_by', 'scholar_claim_at', 'assisted_by', 'completed_steps', 'declarations',
        'eligibility_result', 'score', 'assigned_officer_id', 'submitted_at', 'verified_at',
        'final_session', 'final_session_note', 'final_session_set_by', 'final_session_set_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_steps' => 'array',
            'declarations' => 'array',
            'eligibility_result' => 'array',
            'submitted_at' => 'datetime',
            'verified_at' => 'datetime',
            'final_session_set_at' => 'datetime',
            'score' => 'float',
        ];
    }

    public function student(): BelongsTo { return $this->belongsTo(Student::class); }
    public function programme(): BelongsTo { return $this->belongsTo(ScholarshipProgramme::class, 'scholarship_programme_id'); }
    public function finalSetter(): BelongsTo { return $this->belongsTo(User::class, 'final_session_set_by'); }
    public function assignedOfficer(): BelongsTo { return $this->belongsTo(User::class, 'assigned_officer_id'); }
    public function assistedBy(): BelongsTo { return $this->belongsTo(User::class, 'assisted_by'); }
    public function checks(): HasMany { return $this->hasMany(VerificationCheck::class); }
    public function history(): HasMany { return $this->hasMany(ApplicationStatusHistory::class)->latest(); }
    public function documents(): HasMany { return $this->hasMany(Document::class); }
    public function appeals(): HasMany { return $this->hasMany(Appeal::class); }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'needs_correction'], true);
    }

    public function markStep(string $step): void
    {
        $steps = $this->completed_steps ?? [];
        if (! in_array($step, $steps, true)) {
            $steps[] = $step;
            $this->completed_steps = $steps;
            $this->save();
        }
    }

    public function transition(string $to, ?string $reason = null, ?User $by = null): void
    {
        $from = $this->status;
        if ($from === $to) {
            return;
        }
        $this->status = $to;
        if ($to === 'verified') {
            $this->verified_at = now();
        }
        $this->save();
        $this->history()->create([
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'user_id' => $by?->id,
        ]);
    }
}
