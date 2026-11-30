<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportMapping extends Model
{
    protected $fillable = ['name', 'source_name', 'column_map', 'created_by'];

    protected function casts(): array
    {
        return [
            'column_map' => 'array',
        ];
    }
}
