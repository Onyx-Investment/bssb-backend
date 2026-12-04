<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecondaryFingerprint extends Model
{
    protected $fillable = ['secondary_screening_id', 'finger', 'template', 'template_2', 'quality', 'scanner_model', 'scanner_serial'];

    protected $hidden = ['template', 'template_2'];

    public function screening(): BelongsTo
    {
        return $this->belongsTo(SecondaryScreening::class, 'secondary_screening_id');
    }
}
