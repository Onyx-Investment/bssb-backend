<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Student;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class DocumentService
{
    /** Stores an upload privately with its metadata. Replaces an earlier file of the same type. */
    public function store(Student $student, DocumentType $type, UploadedFile $file, array $metadata, ?int $applicationId): Document
    {
        $metadata = $this->validateMetadata($type, $metadata);
        $hash = hash_file('sha256', $file->getRealPath());
        $path = $file->storeAs("documents/{$student->id}", $type->code.'_'.uniqid().'.'.strtolower($file->getClientOriginalExtension()), 'local');

        $student->documents()->where('document_type_id', $type->id)->get()->each->delete();

        $doc = Document::create([
            'student_id' => $student->id,
            'application_id' => $applicationId,
            'document_type_id' => $type->id,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sha256' => $hash,
            'metadata' => $metadata,
            'status' => 'pending',
        ]);

        if ($type->code === 'PASSPORT_PHOTO') {
            $student->update(['passport_photo_path' => $path]);
        }
        Audit::log('document.uploaded', $doc, ['type' => $type->code]);

        return $doc;
    }

    private function validateMetadata(DocumentType $type, array $metadata): array
    {
        $clean = [];
        $errors = [];
        foreach ($type->metadata_schema ?? [] as $field) {
            $v = $metadata[$field['key']] ?? null;
            if (($field['required'] ?? false) && ($v === null || $v === '')) {
                $errors["metadata.{$field['key']}"] = "{$field['label']} is required";

                continue;
            }
            if ($v !== null && ($field['type'] ?? 'text') === 'date' && ! strtotime($v)) {
                $errors["metadata.{$field['key']}"] = "{$field['label']} must be a date";
            }
            $clean[$field['key']] = is_string($v) ? trim($v) : $v;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * Points an officer should look at on an indigene letter before opening the file.
     * The letter stays valid whoever is chairman today, so it is not checked against a chairman register.
     */
    public function indigeneLetterContext(Document $doc): array
    {
        $m = $doc->metadata ?? [];
        $student = $doc->student;
        $flags = [];
        $lgaId = isset($m['issuing_lga_id']) ? (int) $m['issuing_lga_id'] : null;
        $issued = $m['date_issued'] ?? null;

        if ($lgaId && $student->lga_id && $lgaId !== $student->lga_id) {
            $flags[] = 'Issuing LGA differs from the student\'s LGA of origin';
        }
        if ($issued && strtotime($issued) > time()) {
            $flags[] = 'Issue date is in the future';
        }

        return ['flags' => $flags];
    }
}
