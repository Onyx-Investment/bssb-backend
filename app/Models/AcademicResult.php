<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A continuing scholar's latest result, given for one session (for_session): the student can be paid in that
 * session once it is verified and meets the minimum CGPA, or a supervisor has decided they continue anyway.
 */
class AcademicResult extends Model
{
    protected $fillable = [
        'student_id', 'application_id', 'institution_id', 'for_session', 'school_id_number', 'current_level', 'result_session',
        'cgpa', 'scale', 'document_id', 'status', 'meets_minimum', 'minimum', 'decision', 'note',
        'verified_by', 'verified_at', 'decided_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'cgpa' => 'decimal:2',
            'scale' => 'decimal:1',
            'minimum' => 'decimal:2',
            'meets_minimum' => 'boolean',
            'verified_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo { return $this->belongsTo(Student::class); }
    public function application(): BelongsTo { return $this->belongsTo(Application::class); }
    public function institution(): BelongsTo { return $this->belongsTo(Institution::class); }
    public function document(): BelongsTo { return $this->belongsTo(Document::class); }
    public function verifier(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
    public function decider(): BelongsTo { return $this->belongsTo(User::class, 'decided_by'); }

    /** good | below_minimum (waiting for a decision) | continue | discontinued | submitted | rejected */
    public function standing(): string
    {
        if ($this->status !== 'verified') {
            return $this->status;
        }
        if ($this->meets_minimum) {
            return 'good';
        }

        return match ($this->decision) {
            'continue' => 'continue',
            'discontinue' => 'discontinued',
            default => 'below_minimum',
        };
    }

    /** Whether this result lets the student be paid in its session. */
    public function allowsPayment(): bool
    {
        return in_array($this->standing(), ['good', 'continue'], true);
    }

    public function summary(): array
    {
        return [
            'id' => $this->id,
            'for_session' => $this->for_session,
            'school_id_number' => $this->school_id_number,
            'current_level' => $this->current_level,
            'result_session' => $this->result_session,
            'cgpa' => (float) $this->cgpa,
            'scale' => (float) $this->scale,
            'minimum' => $this->minimum !== null ? (float) $this->minimum : null,
            'status' => $this->status,
            'standing' => $this->standing(),
            'decision' => $this->decision,
            'note' => $this->note,
            'document_id' => $this->document_id,
            'verified_at' => $this->verified_at,
            'decided_at' => $this->decided_at,
            'created_at' => $this->created_at,
        ];
    }
}
