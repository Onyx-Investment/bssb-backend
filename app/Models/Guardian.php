<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Guardian extends Model
{
    protected $fillable = ['student_id', 'name', 'relationship', 'phone', 'email', 'occupation', 'address'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
