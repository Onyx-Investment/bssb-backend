<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Models\FaceSession;
use App\Services\ApplicationService;
use App\Services\Biometrics\FaceCaptureService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FaceController extends Controller
{
    public function __construct(protected FaceCaptureService $faces, protected ApplicationService $apps) {}

    protected function student(Request $r): \App\Models\Student
    {
        return $r->user()->student;
    }

    protected function officer(Request $r): ?\App\Models\User
    {
        return null;
    }

    public function session(Request $r)
    {
        $s = $this->student($r);
        $app = $this->apps->draftFor($s, $this->officer($r));
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['status' => 'Your application is locked.']);
        }
        $session = $this->faces->startSession($s, 'application');

        return ['token' => $session->token, 'challenge' => $session->challenge, 'expires_at' => $session->expires_at];
    }

    public function capture(Request $r)
    {
        $r->validate([
            'token' => 'required|string',
            'image' => 'required|string',
            'frames' => 'array|max:6',
            'frames.*' => 'string',
            'signals' => 'required|array',
            'signals.completed' => 'array',
            'signals.faces' => 'integer',
        ]);
        $s = $this->student($r);
        $session = FaceSession::where('token', $r->token)->where('student_id', $s->id)->firstOrFail();
        $capture = $this->faces->capture($session, $r->image, $r->input('frames', []), $r->input('signals'), $this->officer($r), [
            'user_agent' => substr((string) $r->userAgent(), 0, 250),
        ]);

        if ($capture->liveness_passed === false) {
            throw ValidationException::withMessages(['image' => 'We could not confirm the liveness check. Follow the prompts on screen and try again.']);
        }
        $this->apps->draftFor($s, $this->officer($r))->markStep('photo');

        return ['captured_at' => $capture->created_at, 'liveness_passed' => true];
    }
}
