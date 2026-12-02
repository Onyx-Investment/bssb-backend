<?php

namespace App\Models;

use App\Models\Concerns\HasBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecondarySchool extends Model
{
    use HasBankAccount;

    public const OWNERSHIP = ['public' => 'Public', 'private' => 'Private', 'community' => 'Community'];

    protected $fillable = ['name', 'lga_id', 'address', 'ownership', 'principal_name', 'phone', 'email', 'bank_code', 'bank_name', 'account_number',
        'account_last4', 'account_number_hash', 'account_name', 'resolved_name', 'name_check', 'account_checked_at', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    public function pupils(): HasMany
    {
        return $this->hasMany(SecondaryPupil::class);
    }
}
