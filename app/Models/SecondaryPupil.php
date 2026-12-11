<?php

namespace App\Models;

use App\Models\Concerns\HasBankAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A secondary school student from an indigent home, on the Governor's secondary school scholarship. (Table name kept from the first version.) */
class SecondaryPupil extends Model
{
    use HasBankAccount;

    public const CLASSES = ['JSS1', 'JSS2', 'JSS3', 'SS1', 'SS2', 'SS3'];

    public const INCOME = ['none' => 'No regular income', 'below_30k' => 'Below ₦30,000 a month', '30k_70k' => '₦30,000 – ₦70,000 a month', 'above_70k' => 'Above ₦70,000 a month'];

    public const REASONS = [
        'orphan' => 'Orphan (both parents deceased)',
        'single_parent' => 'Lost one parent / single parent',
        'unemployed' => 'Parent or guardian has no regular work',
        'disability' => 'Parent, guardian or student has a disability',
        'large_household' => 'Large household on a small income',
        'displaced' => 'Displaced family (IDP)',
        'other' => 'Other (explain in the note)',
    ];

    public const STATUSES = ['nominated' => 'Waiting for screening and approval', 'approved' => 'Approved', 'rejected' => 'Not approved', 'withdrawn' => 'Withdrawn'];

    /** Verification checks every secondary school student goes through before approval. "screening" is set by the screening itself. */
    public const CHECKS = [
        'identity' => 'Identity (birth certificate or school ID)',
        'school' => 'School enrolment and class',
        'household' => 'Household need',
        'screening' => 'Screening (live photo and fingerprints)',
        'account' => 'Payment account',
    ];

    /** Who the student's money goes to. A student with no setting follows the payment round. */
    public const PAY_TO = [
        'school' => 'The school',
        'guardian' => 'Parent or guardian',
        'student' => "The student's own account (parent or guardian if the student has none)",
    ];

    protected $fillable = ['payment_stopped_at', 'payment_stop_reason', 'payment_stopped_by', 'payment_stop_requested_at', 'payment_stop_request_reason', 'payment_stop_requested_by', 'payment_stop_approved_by', 'reference', 'scholarship_programme_id', 'secondary_school_id', 'class_level', 'admission_number', 'surname', 'first_name', 'other_names',
        'gender', 'date_of_birth', 'lga_id', 'ward_name', 'community', 'address', 'photo_path', 'guardian_name', 'guardian_relationship', 'guardian_phone',
        'guardian_occupation', 'household_size', 'household_income', 'indigence_reasons', 'indigence_note', 'annual_fee', 'bank_code', 'bank_name',
        'account_number', 'account_last4', 'account_number_hash', 'account_name', 'resolved_name', 'name_check', 'account_checked_at',
        'pay_to', 'checks', 'import_batch_id', 'class_session', 'final_session', 'final_session_note', 'final_session_set_by', 'final_session_set_at', 'status', 'decision_note', 'nominated_by', 'approved_by', 'approved_at'];

    protected $hidden = ['photo_path'];

    protected $appends = ['full_name'];

    protected static function booted(): void
    {
        // The class is recorded for a session, so the student's class in later sessions (and their last session, SS3) can be worked out.
        static::saving(function (self $p) {
            if ($p->isDirty('class_level') || ! $p->class_session) {
                $p->class_session = ScholarshipProgramme::active('secondary')?->session ?? $p->programme?->session ?? $p->class_session;
            }
        });
    }

    protected function casts(): array
    {
        return ['checks' => 'array', 'date_of_birth' => 'date', 'indigence_reasons' => 'array', 'annual_fee' => 'float', 'approved_at' => 'datetime', 'household_size' => 'integer', 'final_session_set_at' => 'datetime', 'payment_stopped_at' => 'datetime', 'payment_stop_requested_at' => 'datetime'];
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->surname} {$this->first_name} {$this->other_names}");
    }

    /** junior (JSS) or senior (SS), used for amounts set by level. */
    public function getLevelGroupAttribute(): string
    {
        return str_starts_with($this->class_level, 'JSS') ? 'junior' : 'senior';
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(SecondarySchool::class, 'secondary_school_id');
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    public function finalSetter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'final_session_set_by');
    }

    public function programme(): BelongsTo
    {
        return $this->belongsTo(ScholarshipProgramme::class, 'scholarship_programme_id');
    }

    public function ownAccount(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SecondaryStudentAccount::class);
    }

    public function screening(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SecondaryScreening::class);
    }

    /** Each check with its status; checks not yet decided are pending. */
    public function checkList(): array
    {
        $saved = $this->checks ?? [];

        return collect(self::CHECKS)->map(fn ($label, $type) => ['type' => $type, 'label' => $label] + ($saved[$type] ?? ['status' => 'pending']))->values()->all();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SecondaryPupilDocument::class);
    }

    public function nominator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'nominated_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }

        return $q->where(function ($w) use ($term) {
            foreach (preg_split('/\s+/', $term) as $part) {
                $w->where(fn ($x) => $x->where('surname', 'like', "%$part%")->orWhere('first_name', 'like', "%$part%")
                    ->orWhere('other_names', 'like', "%$part%")->orWhere('reference', 'like', "%$part%")->orWhere('guardian_phone', 'like', "%$part%")
                    ->orWhere('guardian_name', 'like', "%$part%"));
            }
        });
    }

    public function paymentStopper(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_stopped_by');
    }

    public function paymentStopRequester(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_stop_requested_by');
    }

    public function paymentStopApprover(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_stop_approved_by');
    }
}
