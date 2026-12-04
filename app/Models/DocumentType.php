<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentType extends Model
{
    /** Suggestions for "Issuing authority" on a birth certificate; applicants can also type their own. */
    public const BIRTH_CERT_AUTHORITIES = [
        'National Population Commission (NPC)',
        'Hospital or health centre',
        'Primary Health Care centre',
        'Local Government Council',
        'High Court (declaration of age)',
        'Magistrate Court (affidavit of age)',
    ];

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
