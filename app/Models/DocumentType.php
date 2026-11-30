<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentType extends Model
{
    protected $fillable = ['scholarship_programme_id', 'code', 'name', 'description', 'required', 'condition', 'metadata_schema', 'verified_by_check', 'sort_order', 'active'];

    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'active' => 'boolean',
            'condition' => 'array',
            'metadata_schema' => 'array',
        ];
    }
}
