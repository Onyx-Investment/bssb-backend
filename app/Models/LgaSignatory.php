<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LgaSignatory extends Model
{
    protected $fillable = ['lga_id', 'name', 'title', 'tenure_start', 'tenure_end', 'specimen_signature_path', 'stamp_path'];

    protected $hidden = ['specimen_signature_path', 'stamp_path'];

    protected function casts(): array
    {
        return [
            'tenure_start' => 'date',
            'tenure_end' => 'date',
        ];
    }

    public function lga(): BelongsTo
    {
        return $this->belongsTo(Lga::class);
    }
}
