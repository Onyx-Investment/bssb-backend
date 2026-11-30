<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffScope extends Model
{
    protected $fillable = ['user_id', 'lga_id', 'verification_centre_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }

    public function centre(): BelongsTo
    {
        return $this->belongsTo(VerificationCentre::class, 'verification_centre_id');
    }
}
