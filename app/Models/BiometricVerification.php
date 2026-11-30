<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BiometricVerification extends Model
{
    protected $fillable = ['student_id', 'type', 'purpose', 'score', 'matched', 'officer_id'];

    protected function casts(): array
    {
        return [
            'matched' => 'boolean',
            'score' => 'float',
        ];
    }
}
