<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appeal extends Model
{
    protected $fillable = ['application_id', 'grounds', 'status', 'decision_note', 'decided_by'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
