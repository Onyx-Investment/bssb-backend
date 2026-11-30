<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lga extends Model
{
    protected $fillable = ['senatorial_district_id', 'name', 'code'];

    public function wards(): HasMany
    {
        return $this->hasMany(Ward::class);
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(LgaAlias::class);
    }

    public function signatories(): HasMany
    {
        return $this->hasMany(LgaSignatory::class);
    }

    public function senatorialDistrict(): BelongsTo
    {
        return $this->belongsTo(SenatorialDistrict::class);
    }
}
