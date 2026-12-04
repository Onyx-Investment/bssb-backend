<?php

use App\Models\DocumentType;
use Illuminate\Database\Migrations\Migration;

/**
 * "Issuing authority" on the birth certificate becomes a dropdown of common authorities that still
 * accepts typed text. Values already saved on documents are kept as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DocumentType::where('code', 'BIRTH_CERT')->get() as $type) {
            $schema = $type->metadata_schema ?? [];
            foreach ($schema as $i => $field) {
                if (($field['key'] ?? null) === 'issuing_authority') {
                    $schema[$i] = array_merge($field, [
                        'label' => 'Issuing authority',
                        'type' => 'choice',
                        'options' => DocumentType::BIRTH_CERT_AUTHORITIES,
                    ]);
                }
            }
            $type->update(['metadata_schema' => $schema]);
        }
    }

    public function down(): void
    {
        foreach (DocumentType::where('code', 'BIRTH_CERT')->get() as $type) {
            $schema = $type->metadata_schema ?? [];
            foreach ($schema as $i => $field) {
                if (($field['key'] ?? null) === 'issuing_authority') {
                    unset($field['options']);
                    $schema[$i] = array_merge($field, ['label' => 'Issuing authority (e.g. NPC, hospital)', 'type' => 'text']);
                }
            }
            $type->update(['metadata_schema' => $schema]);
        }
    }
};
