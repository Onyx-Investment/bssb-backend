<?php

namespace App\Models\Concerns;

use App\Models\StudentBankAccount;

/** Bank columns kept on the owner's own row (schools and pupils' guardians). account_number is encrypted. */
trait HasBankAccount
{
    public function initializeHasBankAccount(): void
    {
        $this->mergeCasts(['account_number' => 'encrypted', 'account_checked_at' => 'datetime']);
        $this->makeHidden(['account_number', 'account_number_hash']);
    }

    public function hasBankAccount(): bool
    {
        return (bool) $this->account_last4;
    }

    public function bankSummary(): ?array
    {
        if (! $this->hasBankAccount()) {
            return null;
        }
        $check = $this->name_check ?? 'unconfirmed';

        return [
            'bank_code' => $this->bank_code, 'bank_name' => $this->bank_name, 'account_name' => $this->account_name,
            'account_masked' => '******'.$this->account_last4, 'resolved_name' => $this->resolved_name,
            'name_check' => $check, 'name_check_label' => StudentBankAccount::NAME_CHECK_LABELS[$check] ?? $check,
            'updated_at' => $this->account_checked_at,
        ];
    }
}
