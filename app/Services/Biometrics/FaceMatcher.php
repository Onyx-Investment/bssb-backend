<?php

namespace App\Services\Biometrics;

interface FaceMatcher
{
    /**
     * Server-side liveness on the capture and challenge frames.
     *
     * @param  string  $imagePath  absolute path of final frame
     * @param  string[]  $framePaths  absolute paths of challenge frames
     * @param  string[]  $challenge  the actions the student was asked to perform
     * @return array{passed: ?bool, score: ?float, embedding: ?array, faces: ?int, message: ?string}
     */
    public function analyse(string $imagePath, array $framePaths, array $challenge): array;

    /** Cosine similarity 0..1 between two face images (or null when the service is unavailable). */
    public function compare(string $imageA, string $imageB): ?float;

    public function available(): bool;
}
