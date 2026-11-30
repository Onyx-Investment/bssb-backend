<?php

namespace App\Services\Biometrics;

interface FingerprintMatcher
{
    /**
     * Adds an enrolled student's templates to the matcher's gallery and searches it (1:N).
     *
     * @param  array<string,string>  $templates  finger => base64 ISO template
     * @return array{checked: bool, matches: array<int, array{student_id:int, score:float, finger:string}>}
     */
    public function enrolAndSearch(int $studentId, array $templates): array;

    /** 1:1 verification of a fresh template against the student's enrolled templates. */
    public function verify(int $studentId, string $probeTemplate): ?float;

    public function remove(int $studentId): void;

    public function available(): bool;
}
