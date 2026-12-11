<?php

namespace App\Models;

use App\Support\Hasher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use SoftDeletes;

    public const SOURCE_LEGACY = 'legacy_import';
    public const SOURCE_SELF = 'self_registered';

    protected $fillable = ['payment_stopped_at', 'payment_stop_reason', 'payment_stopped_by', 'payment_stop_requested_at', 'payment_stop_request_reason', 'payment_stop_requested_by', 'payment_stop_approved_by', 
        'user_id', 'source', 'import_batch_id', 'record_status', 'surname', 'first_name', 'other_names',
        'date_of_birth', 'gender', 'nin', 'phone', 'email', 'state_of_origin', 'lga_id', 'ward_id', 'ward_name', 'community',
        'residential_address', 'school_name', 'school_graduation_year', 'legacy_photo_path', 'passport_photo_path',
        'legacy_extra', 'locked_fields', 'claimed_at',
    ];

    protected $hidden = ['nin', 'nin_hash', 'legacy_photo_path', 'passport_photo_path'];

    protected $appends = ['full_name', 'nin_masked', 'age'];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'payment_stopped_at' => 'datetime',
            'payment_stop_requested_at' => 'datetime',
            'nin' => 'encrypted',
            'legacy_extra' => 'array',
            'locked_fields' => 'array',
            'claimed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Student $s) {
            if ($s->isDirty('nin')) {
                $s->nin_hash = $s->nin ? Hasher::make(preg_replace('/\D/', '', $s->nin)) : null;
            }
        });
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->surname} {$this->first_name} {$this->other_names}");
    }

    public function getNinMaskedAttribute(): ?string
    {
        return $this->nin ? str_repeat('*', 7).substr($this->nin, -4) : null;
    }

    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }

    public function isLocked(string $field): bool
    {
        return in_array($field, $this->locked_fields ?? [], true);
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function lga(): BelongsTo { return $this->belongsTo(Lga::class); }
    public function ward(): BelongsTo { return $this->belongsTo(Ward::class); }
    public function importBatch(): BelongsTo { return $this->belongsTo(ImportBatch::class); }
    public function guardians(): HasMany { return $this->hasMany(Guardian::class); }
    public function jambRecords(): HasMany { return $this->hasMany(JambRecord::class); }
    public function ssceRecords(): HasMany { return $this->hasMany(SsceRecord::class); }
    public function admissionRecords(): HasMany { return $this->hasMany(AdmissionRecord::class); }
    public function applications(): HasMany { return $this->hasMany(Application::class); }
    public function documents(): HasMany { return $this->hasMany(Document::class); }
    public function faceCaptures(): HasMany { return $this->hasMany(FaceCapture::class); }
    public function appointments(): HasMany { return $this->hasMany(Appointment::class); }
    public function enrolment(): HasOne { return $this->hasOne(BiometricEnrolment::class); }
    public function corrections(): HasMany { return $this->hasMany(CorrectionRequest::class); }

    public function bankAccount(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(StudentBankAccount::class); }

    public function payments(): HasMany { return $this->hasMany(Payment::class); }
    public function academicResults(): HasMany { return $this->hasMany(AcademicResult::class); }
    public function consents(): HasMany { return $this->hasMany(GuardianConsent::class); }
    public function claims(): HasMany { return $this->hasMany(RecordClaim::class); }

    public function duplicateFlags(): HasMany
    {
        return $this->hasMany(DuplicateFlag::class);
    }

    public function latestApplication(): HasOne
    {
        return $this->hasOne(Application::class)->latestOfMany();
    }

    public function scholarshipAdmission(): HasOne
    {
        // Constraints go inside ofMany() so they apply before "latest" is picked.
        return $this->hasOne(AdmissionRecord::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('is_scholarship_admission', true));
    }

    /** Whether the student's institution of admission is abroad (looked up, so a partly loaded institution cannot hide it). */
    public function studiesAbroad(): bool
    {
        $id = AdmissionRecord::where('student_id', $this->id)->where('is_scholarship_admission', true)->latest('id')->value('institution_id');

        return $id && Institution::whereKey($id)->whereNotNull('country')->exists();
    }

    public function currentFace(string $context = 'application'): HasOne
    {
        return $this->hasOne(FaceCapture::class)->ofMany(['id' => 'max'], fn ($q) => $q->where('context', $context)->where('is_current', true));
    }

    public function scopeInLgas(Builder $q, ?array $lgaIds): Builder
    {
        return $lgaIds === null ? $q : $q->whereIn('lga_id', $lgaIds);
    }

    /**
     * Search by name, phone, JAMB number or SSCE exam number. Exam numbers are resolved to ids
     * first through their indexes, which keeps this fast on large registers in MySQL.
     */
    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }
        $upper = mb_strtoupper($term);
        $digits = preg_replace('/\D/', '', $term);
        $examKey = preg_replace('/\s+/', '', $upper);
        $ids = JambRecord::where('reg_no', $examKey)->pluck('student_id')
            ->merge(SsceRecord::where('exam_number', $examKey)->pluck('student_id'))
            ->unique()->values()->all();

        return $q->where(function (Builder $w) use ($upper, $digits, $ids) {
            $w->whereRaw("upper(concat_ws(' ', surname, first_name, other_names)) like ?", ['%'.$upper.'%']);
            if (strlen($digits) >= 4) {
                $w->orWhere('phone', 'like', '%'.$digits.'%');
            }
            if ($ids) {
                $w->orWhereIn('id', $ids);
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
