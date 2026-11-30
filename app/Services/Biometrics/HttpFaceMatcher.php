<?php

namespace App\Services\Biometrics;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Client for the self-hosted face service (see face-service/ in the repo).
 * Contract:
 *   POST /analyse  multipart: image, frames[], challenge (json)  -> {liveness_passed, liveness_score, faces, embedding}
 *   POST /compare  multipart: image_a, image_b                      -> {similarity}
 *   GET  /health                                                    -> {ok: true}
 */
class HttpFaceMatcher implements FaceMatcher
{
    private function client()
    {
        return Http::baseUrl(config('bsguss.face.url'))
            ->withToken((string) config('bsguss.face.token'))
            ->timeout(30)
            ->acceptJson();
    }

    public function analyse(string $imagePath, array $framePaths, array $challenge): array
    {
        try {
            $req = $this->client()->attach('image', file_get_contents($imagePath), 'image.jpg');
            foreach ($framePaths as $i => $p) {
                $req = $req->attach('frames', file_get_contents($p), "frame_$i.jpg");
            }
            $res = $req->post('/analyse', ['challenge' => json_encode($challenge)])->throw()->json();

            return [
                'passed' => (bool) ($res['liveness_passed'] ?? false),
                'score' => isset($res['liveness_score']) ? (float) $res['liveness_score'] : null,
                'embedding' => $res['embedding'] ?? null,
                'faces' => $res['faces'] ?? null,
                'message' => $res['message'] ?? null,
            ];
        } catch (Throwable $e) {
            Log::warning('Face service analyse failed: '.$e->getMessage());

            return ['passed' => null, 'score' => null, 'embedding' => null, 'faces' => null, 'message' => 'Face service error'];
        }
    }

    public function compare(string $imageA, string $imageB): ?float
    {
        try {
            $res = $this->client()
                ->attach('image_a', file_get_contents($imageA), 'a.jpg')
                ->attach('image_b', file_get_contents($imageB), 'b.jpg')
                ->post('/compare')->throw()->json();

            return isset($res['similarity']) ? (float) $res['similarity'] : null;
        } catch (Throwable $e) {
            Log::warning('Face service compare failed: '.$e->getMessage());

            return null;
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
