<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SenatorialDistrict extends Model
{
    protected $fillable = ['name'];

    public function lgas(): HasMany
    {
        return $this->hasMany(Lga::class);
    }
}
