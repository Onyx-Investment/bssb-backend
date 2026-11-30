<?php

namespace App\Http\Controllers\Api\Admin\Assisted;

use App\Http\Controllers\Api\Student\FaceController as StudentFaceController;
use App\Models\FaceCapture;
use Illuminate\Http\Request;

/**
 * Live photo taken by the officer. Because the student is physically at the centre, the same
 * capture also serves as the centre photo, so fingerprints can follow straight after submission.
 */
class FaceController extends StudentFaceController
{
    use ResolvesStudent;

    public function capture(Request $r)
    {
        $result = parent::capture($r);
        $s = $this->student($r);
        $online = $s->currentFace('application')->first();
        if ($online && $online->captured_by) {
            FaceCapture::where('student_id', $s->id)->where('context', 'centre')->update(['is_current' => false]);
            $centre = $online->replicate();
            $centre->context = 'centre';
            $centre->save();
        }

        return $result;
    }
}
