<?php

namespace App\Services\Biometrics;

/**
 * Used until the face service is deployed. It does not score faces; every capture goes
 * to officer review (match band "unavailable") and liveness relies on browser signals.
 */
class NullFaceMatcher implements FaceMatcher
{
    public function analyse(string $imagePath, array $framePaths, array $challenge): array
    {
        return ['passed' => null, 'score' => null, 'embedding' => null, 'faces' => null, 'message' => 'Face service not configured'];
    }

    public function compare(string $imageA, string $imageB): ?float
    {
        return null;
    }

    public function available(): bool
    {
        return false;
    }
}
