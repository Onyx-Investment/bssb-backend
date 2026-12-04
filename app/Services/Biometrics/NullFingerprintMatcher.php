<?php

namespace App\Services\Biometrics;

/** Placeholder until the SourceAFIS matcher service is deployed. Dedup is recorded as "not checked". */
class NullFingerprintMatcher implements FingerprintMatcher
{
    public function enrolAndSearch(int $studentId, array $templates): array
    {
        return ['checked' => false, 'matches' => []];
    }

    public function verify(int $studentId, string $probeTemplate): ?float
    {
        return null;
    }

    public function identify(string $probeTemplate): array
    {
        return ['checked' => false, 'matches' => []];
    }

    public function compare(string $a, string $b): ?float
    {
        return null;
    }

    public function remove(int $studentId): void {}

    public function available(): bool
    {
        return false;
    }
}
