<?php

namespace App\Services;

use App\Models\SecondaryFingerprint;
use App\Models\SecondaryPupil;
use App\Models\SecondaryScreening;
use App\Models\User;
use App\Services\Biometrics\FaceCaptureService;
use App\Services\Biometrics\FaceMatcher;
use App\Services\Biometrics\FingerprintMatcher;
use App\Support\Audit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Screening of secondary school students at a verification centre, as for tertiary students:
 * a webcam photo (with a liveness challenge only when that is switched on), then fingerprints, searched against everyone already enrolled.
 * Secondary students share the fingerprint matcher's gallery with tertiary students under subject id OFFSET + student id.
 */
class SecondaryScreeningService
{
    public const OFFSET = 1_000_000_000;

    public function __construct(private FaceMatcher $faces, private FingerprintMatcher $fingers, private SecondaryService $students) {}

    public static function isSecondarySubject(int $subjectId): bool
    {
        return $subjectId >= self::OFFSET;
    }

    /** @return array{token: string, challenge: string[]} */
    public function startPhoto(SecondaryPupil $pupil): array
    {
        $key = "secondary-face-attempts:{$pupil->id}";
        if (Cache::get($key, 0) >= config('bsguss.face.max_attempts_per_hour')) {
            throw ValidationException::withMessages(['face' => 'Too many attempts. Please wait an hour and try again.']);
        }
        Cache::put($key, Cache::get($key, 0) + 1, now()->addHour());
        $challenge = FaceCaptureService::challenge();
        $token = Str::random(48);
        Cache::put("secondary-face:$token", ['pupil' => $pupil->id, 'challenge' => $challenge], now()->addMinutes(config('bsguss.face.session_ttl_minutes')));

        return ['token' => $token, 'challenge' => $challenge];
    }

    public function capturePhoto(SecondaryPupil $pupil, string $token, string $image, array $frames, array $signals, User $officer, ?int $centreId): SecondaryScreening
    {
        $session = Cache::pull("secondary-face:$token");
        if (! $session || $session['pupil'] !== $pupil->id) {
            throw ValidationException::withMessages(['face' => 'This capture session has expired. Start again.']);
        }
        $dir = "secondary/{$pupil->id}/screening/".now()->format('YmdHis').'_'.Str::random(6);
        $imagePath = $this->store($image, "$dir/final.jpg");
        $framePaths = [];
        foreach (array_slice($frames, 0, 6) as $i => $f) {
            $framePaths[] = $this->store($f, "$dir/frame_$i.jpg");
        }
        $disk = Storage::disk('local');
        $analysis = $this->faces->analyse($disk->path($imagePath), array_map(fn ($p) => $disk->path($p), $framePaths), $session['challenge']);
        $liveness = FaceCaptureService::livenessResult($session['challenge'], $signals, $analysis['passed']);
        $score = $pupil->photo_path && $disk->exists($pupil->photo_path) ? $this->faces->compare($disk->path($imagePath), $disk->path($pupil->photo_path)) : null;

        $screening = SecondaryScreening::firstOrNew(['secondary_pupil_id' => $pupil->id]);
        $screening->fill([
            'verification_centre_id' => $centreId ?? $screening->verification_centre_id,
            'photo_path' => $imagePath, 'liveness_passed' => $liveness, 'liveness_score' => $analysis['score'],
            'photo_match_score' => $score, 'photo_band' => app(FaceCaptureService::class)->band(['match_passport_score' => $score], $liveness),
            'photo_taken_at' => now(), 'officer_id' => $officer->id,
        ]);
        $screening->status ??= 'photo_taken';
        $screening->save();
        Audit::log('secondary.screening_photo', $pupil, ['band' => $screening->photo_band, 'liveness' => $liveness]);
        $this->syncCheck($pupil, $officer);

        return $screening;
    }

    /**
     * @param  array<int, array{finger:string, template:string, quality:int, scanner_model?:string, scanner_serial?:string}>  $fingers
     * @param  array<int, array{finger:string, reason:string, note?:string}>  $exceptions
     */
    public function enrol(SecondaryPupil $pupil, array $fingers, array $exceptions, User $officer): SecondaryScreening
    {
        $screening = $pupil->screening;
        if (! $screening?->photo_path) {
            throw ValidationException::withMessages(['face' => 'Take the live photo before fingerprints.']);
        }
        $required = config('bsguss.fingerprint.required_fingers');
        $minQ = config('bsguss.fingerprint.min_quality');
        $captured = collect($fingers)->keyBy('finger');
        $excepted = collect($exceptions)->keyBy('finger');
        foreach ($captured as $f => $c) {
            if ((int) ($c['quality'] ?? 0) < $minQ) {
                throw ValidationException::withMessages(["fingers.$f" => "Quality for {$f} is below {$minQ}. Recapture it."]);
            }
        }
        $missing = array_values(array_filter($required, fn ($f) => ! $captured->has($f) && ! $excepted->has($f)));
        if ($missing) {
            throw ValidationException::withMessages(['fingers' => 'Capture or record an exception for: '.implode(', ', $missing)]);
        }

        DB::transaction(function () use ($screening, $captured, $excepted, $officer) {
            $screening->fingerprints()->delete();
            foreach ($captured as $f => $c) {
                SecondaryFingerprint::create(['secondary_screening_id' => $screening->id, 'finger' => $f, 'template' => $c['template'], 'template_2' => $c['template_2'] ?? null, 'quality' => $c['quality'],
                    'scanner_model' => $c['scanner_model'] ?? null, 'scanner_serial' => $c['scanner_serial'] ?? null]);
            }
            $screening->update(['exceptions' => $excepted->map(fn ($e, $f) => ['finger' => $f, 'reason' => $e['reason'], 'note' => $e['note'] ?? null,
                'recorded_by' => $officer->id, 'approved_by' => null, 'approved_at' => null])->values()->all(), 'officer_id' => $officer->id]);
        });

        $dedup = $this->fingers->enrolAndSearch(self::OFFSET + $pupil->id, \App\Services\Biometrics\EnrolmentService::gallery($captured));
        $matches = collect($dedup['matches'])->map(function ($m) {
            $id = (int) $m['student_id'];
            if (self::isSecondarySubject($id)) {
                $other = SecondaryPupil::find($id - self::OFFSET);

                return ['scheme' => 'secondary', 'id' => $id - self::OFFSET, 'name' => $other?->full_name, 'reference' => $other?->reference, 'score' => $m['score'], 'finger' => $m['finger']];
            }
            $other = \App\Models\Student::find($id);

            return ['scheme' => 'tertiary', 'id' => $id, 'name' => $other?->full_name, 'reference' => null, 'score' => $m['score'], 'finger' => $m['finger']];
        })->values()->all();
        $status = $matches ? 'duplicate_flagged' : ($excepted->isNotEmpty() ? 'enrolled_with_exception' : 'enrolled');
        $screening->update(['status' => $status, 'dedup_result' => ['checked' => $dedup['checked'], 'matches' => $matches], 'enrolled_at' => now(),
            'duplicate_note' => null, 'duplicate_cleared_by' => null]);
        Audit::log('secondary.screening_fingerprints', $pupil, ['status' => $status, 'dedup_checked' => $dedup['checked'], 'matches' => count($matches)]);
        $this->syncCheck($pupil, $officer);

        return $screening->fresh('fingerprints');
    }

    public function approveExceptions(SecondaryPupil $pupil, User $supervisor): int
    {
        $s = $pupil->screening ?? throw ValidationException::withMessages(['screening' => 'This student has not been screened.']);
        $n = 0;
        $s->update(['exceptions' => collect($s->exceptions ?? [])->map(function ($e) use ($supervisor, &$n) {
            if (empty($e['approved_at'])) {
                $n++;
                $e['approved_by'] = $supervisor->id;
                $e['approved_at'] = now()->toIso8601String();
            }

            return $e;
        })->all()]);
        Audit::log('secondary.screening_exceptions_approved', $pupil, ['count' => $n]);
        $this->syncCheck($pupil, $supervisor);

        return $n;
    }

    /** A supervisor has looked at the matching record and confirmed it is a different person. */
    public function clearDuplicate(SecondaryPupil $pupil, User $supervisor, string $note): void
    {
        $s = $pupil->screening;
        if ($s?->status !== 'duplicate_flagged') {
            throw ValidationException::withMessages(['screening' => 'There is no fingerprint match to clear.']);
        }
        $s->update(['status' => empty($s->exceptions) ? 'enrolled' : 'enrolled_with_exception', 'duplicate_note' => $note, 'duplicate_cleared_by' => $supervisor->id]);
        Audit::log('secondary.screening_duplicate_cleared', $pupil, ['note' => $note]);
        $this->syncCheck($pupil, $supervisor);
    }

    /** The Screening check follows the screening record. */
    public function syncCheck(SecondaryPupil $pupil, User $by): void
    {
        $s = $pupil->screening()->first();
        [$status, $reason] = match (true) {
            ! $s => ['pending', null],
            $s->photo_band === 'flag' => ['query', 'The live photo does not match the passport photograph'.($s->liveness_passed === false ? ' or failed the liveness check' : '').'. Retake it.'],
            $s->status === 'photo_taken' => ['pending', 'Fingerprints not captured yet.'],
            $s->status === 'duplicate_flagged' => ['query', 'Fingerprints match another student. A supervisor must review.'],
            ! $s->complete() => ['pending', 'Fingerprint exception waiting for supervisor approval.'],
            default => ['verified', null],
        };
        $this->students->recordCheck($pupil, 'screening', $status, $reason, $by);
    }

    private function store(string $data, string $path): string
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
