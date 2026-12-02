<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentBankAccount extends Model
{
    protected $fillable = ['student_id', 'bank_code', 'bank_name', 'account_number', 'account_last4', 'account_number_hash', 'account_name', 'resolved_name', 'name_check', 'checked_at', 'captured_by'];

    protected $hidden = ['account_number', 'account_number_hash'];

    protected function casts(): array
    {
        return ['account_number' => 'encrypted', 'checked_at' => 'datetime'];
    }

    public static function hashNumber(string $n): string
    {
        return hash_hmac('sha256', $n, config('app.key'));
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public const NAME_CHECK_LABELS = [
        'matched' => 'Name confirmed by the bank',
        'partial' => 'Only part of the name matches',
        'mismatch' => 'Name does not match the student',
        'unconfirmed' => 'Not confirmed with the bank',
    ];

    /** What screens show: bank, the last four digits and the bank's name check. */
    public function summary(): array
    {
        return [
            'bank_code' => $this->bank_code, 'bank_name' => $this->bank_name, 'account_name' => $this->account_name,
            'account_masked' => '******'.$this->account_last4, 'resolved_name' => $this->resolved_name,
            'name_check' => $this->name_check ?? 'unconfirmed', 'name_check_label' => self::NAME_CHECK_LABELS[$this->name_check ?? 'unconfirmed'],
            'updated_at' => $this->updated_at,
        ];
    }
}
