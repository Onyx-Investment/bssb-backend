<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LgaAlias extends Model
{
    protected $fillable = ['lga_id', 'alias'];

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }
}
