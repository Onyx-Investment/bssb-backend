<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\FaceCapture;
use App\Models\LgaSignatory;
use App\Models\Student;
use Illuminate\Support\Facades\Storage;

/**
 * Streams private files. Every route here sits behind the "signed" middleware, so links only
 * work for a few minutes. Access is logged when the signed URL is issued.
 */
class FileController extends Controller
{
    private function stream(?string $path, string $name = 'file')
    {
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, $name, [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function document(Document $document)
    {
        return $this->stream($document->path, $document->original_name);
    }

    public function face(FaceCapture $capture)
    {
        return $this->stream($capture->image_path, 'photo.jpg');
    }

    public function legacyPhoto(Student $student)
    {
        return $this->stream($student->legacy_photo_path, 'legacy.jpg');
    }

    public function passport(Student $student)
    {
        return $this->stream($student->passport_photo_path, 'passport.jpg');
    }

    public function signatory(LgaSignatory $signatory, string $kind)
    {
        return $this->stream($kind === 'stamp' ? $signatory->stamp_path : $signatory->specimen_signature_path, $kind.'.png');
    }

    public function pupilDocument(\App\Models\SecondaryPupilDocument $document)
    {
        return $this->stream($document->path, $document->original_name);
    }

    public function secondaryScreening(\App\Models\SecondaryPupil $pupil)
    {
        return $this->stream($pupil->screening?->photo_path, 'screening.jpg');
    }
}
