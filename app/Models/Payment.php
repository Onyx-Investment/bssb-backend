<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = ['payment_round_id', 'student_id', 'application_id', 'payment_schedule_id', 'amount', 'status', 'verification_method',
        'verification_note', 'verified_by', 'verified_at', 'note', 'paid_at'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'verified_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(PaymentRound::class, 'payment_round_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PaymentSchedule::class, 'payment_schedule_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
