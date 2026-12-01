<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentBankAccount extends Model
{
    protected $fillable = ['student_id', 'bank_code', 'bank_name', 'account_number', 'account_last4', 'account_number_hash', 'account_name', 'captured_by'];

    protected $hidden = ['account_number', 'account_number_hash'];

    protected function casts(): array
    {
        return ['account_number' => 'encrypted'];
    }

    public static function hashNumber(string $n): string
    {
        return hash_hmac('sha256', $n, config('app.key'));
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** What staff screens show: bank and the last four digits only. */
    public function summary(): array
    {
        return ['bank_code' => $this->bank_code, 'bank_name' => $this->bank_name, 'account_name' => $this->account_name, 'account_masked' => '******'.$this->account_last4, 'updated_at' => $this->updated_at];
    }
}
