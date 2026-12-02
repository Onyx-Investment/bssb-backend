<?php

namespace App\Services\Biometrics;

use App\Models\FaceCapture;
use App\Models\FaceSession;
use App\Models\Student;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FaceCaptureService
{
    public function __construct(private FaceMatcher $matcher) {}

    public function startSession(Student $student, string $context): FaceSession
    {
        $limit = config('bsguss.face.max_attempts_per_hour');
        if (FaceSession::where('student_id', $student->id)->where('created_at', '>', now()->subHour())->count() >= $limit) {
            throw ValidationException::withMessages(['face' => 'Too many attempts. Please wait an hour and try again.']);
        }
        $actions = self::challenge();

        return FaceSession::create([
            'student_id' => $student->id,
            'context' => $context,
            'token' => Str::random(48),
            'challenge' => $actions,
            'expires_at' => now()->addMinutes(config('bsguss.face.session_ttl_minutes')),
        ]);
    }

    /**
     * @param  string  $image  base64 JPEG (data URL allowed) of the final, front-facing frame
     * @param  string[]  $frames  base64 JPEG frames taken while each challenge action was performed
     * @param  array  $signals  what the browser detected, e.g. {"completed":["blink","turn_left"],"faces":1}
     */
    public function capture(FaceSession $session, string $image, array $frames, array $signals, ?User $officer = null, array $device = []): FaceCapture
    {
        if ($session->used_at || $session->expires_at->isPast()) {
            throw ValidationException::withMessages(['face' => 'This capture session has expired. Start again.']);
        }
        $student = $session->student;
        $dir = "faces/{$student->id}/".now()->format('YmdHis').'_'.Str::random(6);
        $imagePath = $this->storeBase64($image, "$dir/final.jpg");
        $framePaths = [];
        foreach (array_slice($frames, 0, 6) as $i => $f) {
            $framePaths[] = $this->storeBase64($f, "$dir/frame_$i.jpg");
        }

        $disk = Storage::disk('local');
        $analysis = $this->matcher->analyse($disk->path($imagePath), array_map(fn ($p) => $disk->path($p), $framePaths), $session->challenge);

        $livenessPassed = self::livenessResult($session->challenge ?? [], $signals, $analysis['passed']);

        $scores = [
            'match_passport_score' => $student->passport_photo_path && $disk->exists($student->passport_photo_path)
                ? $this->matcher->compare($disk->path($imagePath), $disk->path($student->passport_photo_path)) : null,
            'match_legacy_score' => $student->legacy_photo_path && $disk->exists($student->legacy_photo_path)
                ? $this->matcher->compare($disk->path($imagePath), $disk->path($student->legacy_photo_path)) : null,
            'match_reference_score' => null,
        ];
        if ($session->context !== 'application') {
            $ref = $student->currentFace('application')->first();
            if ($ref && $disk->exists($ref->image_path)) {
                $scores['match_reference_score'] = $this->matcher->compare($disk->path($imagePath), $disk->path($ref->image_path));
            }
        }

        FaceCapture::where('student_id', $student->id)->where('context', $session->context)->update(['is_current' => false]);
        $capture = FaceCapture::create([
            'student_id' => $student->id,
            'face_session_id' => $session->id,
            'context' => $session->context,
            'image_path' => $imagePath,
            'frame_paths' => $framePaths,
            'client_signals' => $signals,
            'liveness_passed' => $livenessPassed,
            'liveness_score' => $analysis['score'],
            'embedding' => $analysis['embedding'],
            'match_band' => $this->band($scores, $livenessPassed),
            'is_current' => true,
            'captured_by' => $officer?->id,
            'device_info' => $device ?: null,
        ] + $scores);

        $session->update(['used_at' => now()]);
        Audit::log('face.captured', $capture, ['context' => $session->context, 'band' => $capture->match_band]);

        return $capture;
    }

    /** The liveness actions for a new capture: none when liveness is switched off (plain webcam photo). */
    public static function challenge(): array
    {
        return config('bsguss.face.liveness')
            ? collect(config('bsguss.face.challenge_actions'))->shuffle()->take(config('bsguss.face.challenge_length'))->values()->all()
            : [];
    }

    /** True or false when a challenge was set; null (not checked) for a plain photo. */
    public static function livenessResult(array $challenge, array $signals, ?bool $serverPassed): ?bool
    {
        if (! $challenge) {
            return null;
        }
        $clientOk = empty(array_diff($challenge, $signals['completed'] ?? [])) && (($signals['faces'] ?? 1) === 1);

        // Both the browser challenge and (when deployed) the server liveness model must agree.
        return $serverPassed === null ? $clientOk : ($serverPassed && $clientOk);
    }

    /** pass = auto-pass, review = officer review, flag = possible impersonation, unavailable = no scores yet. */
    public function band(array $scores, ?bool $livenessPassed): string
    {
        if ($livenessPassed === false) {
            return 'flag';
        }
        $vals = array_filter($scores, fn ($v) => $v !== null);
        if (! $vals) {
            return 'unavailable';
        }
        $min = min($vals); // the weakest comparison decides
        $cfg = config('bsguss.face');

        return $min >= $cfg['pass_threshold'] ? 'pass' : ($min >= $cfg['review_threshold'] ? 'review' : 'flag');
    }

    private function storeBase64(string $data, string $path): string
    {
        if (str_contains($data, ',')) {
            $data = substr($data, strpos($data, ',') + 1);
        }
        $bin = base64_decode($data, true);
        if ($bin === false || strlen($bin) < 1000 || strlen($bin) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['image' => 'The photo could not be read. Please try again.']);
        }
        $info = @getimagesizefromstring($bin);
        if (! $info || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw ValidationException::withMessages(['image' => 'The photo must be a JPEG or PNG image.']);
        }
        Storage::disk('local')->put($path, $bin);

        return $path;
    }
}
