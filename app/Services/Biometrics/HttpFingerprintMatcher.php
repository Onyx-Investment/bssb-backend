<?php

namespace App\Services\Biometrics;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Client for the fingerprint matcher service (SourceAFIS wrapped in a small HTTP API).
 * Contract:
 *   POST   /subjects/{id}           {templates: {finger: base64}}   -> {matches: [{subject_id, score, finger}]}
 *   A template is either a base64 ISO/IEC 19794-2 template (SecuGen) or "png:<base64>", a fingerprint image
 *   from a DigitalPersona reader, from which the matcher extracts its own template.
 *   POST   /subjects/{id}/verify    {template: base64}              -> {score}
 *   POST   /identify                {template: base64}              -> {matches: [{subject_id, score}]}  (1:N, best first)
 *   DELETE /subjects/{id}
 *   GET    /health                                                  -> {ok: true}
 */
class HttpFingerprintMatcher implements FingerprintMatcher
{
    private function client()
    {
        return Http::baseUrl(config('bsguss.fingerprint.url'))
            ->withToken((string) config('bsguss.fingerprint.token'))
            ->timeout(60)
            ->acceptJson();
    }

    public function enrolAndSearch(int $studentId, array $templates): array
    {
        try {
            $res = $this->client()->post("/subjects/{$studentId}", ['templates' => $templates])->throw()->json();
            $threshold = config('bsguss.fingerprint.match_threshold');
            $matches = collect($res['matches'] ?? [])
                ->filter(fn ($m) => (int) $m['subject_id'] !== $studentId && (float) $m['score'] >= $threshold)
                ->map(fn ($m) => ['student_id' => (int) $m['subject_id'], 'score' => (float) $m['score'], 'finger' => $m['finger'] ?? null])
                ->values()->all();

            return ['checked' => true, 'matches' => $matches];
        } catch (Throwable $e) {
            Log::warning('Fingerprint service enrol failed: '.$e->getMessage());

            return ['checked' => false, 'matches' => []];
        }
    }

    public function verify(int $studentId, string $probeTemplate): ?float
    {
        try {
            return (float) $this->client()->post("/subjects/{$studentId}/verify", ['template' => $probeTemplate])->throw()->json('score');
        } catch (Throwable $e) {
            Log::warning('Fingerprint service verify failed: '.$e->getMessage());

            return null;
        }
    }

    public function identify(string $probeTemplate): array
    {
        try {
            $res = $this->client()->post('/identify', ['template' => $probeTemplate])->throw()->json();
            $threshold = config('bsguss.fingerprint.match_threshold');

            return ['checked' => true, 'matches' => collect($res['matches'] ?? [])
                ->filter(fn ($m) => (float) $m['score'] >= $threshold)
                ->map(fn ($m) => ['student_id' => (int) $m['subject_id'], 'score' => (float) $m['score']])
                ->sortByDesc('score')->values()->all()];
        } catch (Throwable $e) {
            Log::warning('Fingerprint service identify failed: '.$e->getMessage());

            return ['checked' => false, 'matches' => []];
        }
    }

    public function remove(int $studentId): void
    {
        try {
            $this->client()->delete("/subjects/{$studentId}");
        } catch (Throwable) {
        }
    }

    public function available(): bool
    {
        try {
            return (bool) $this->client()->timeout(3)->get('/health')->json('ok');
        } catch (Throwable) {
            return false;
        }
    }
}
