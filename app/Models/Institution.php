<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Institution extends Model
{
    protected $fillable = ['name', 'acronym', 'type', 'category', 'state', 'country', 'country_code', 'website', 'approved'];

    /** Outside Nigeria: country is set only for universities abroad. */
    public function isAbroad(): bool
    {
        return (bool) $this->country;
    }

    protected function casts(): array
    {
        return [
            'approved' => 'boolean',
        ];
    }

    public function courses(): HasMany
    {
        return $this->hasMany(Course::class);
    }
}
