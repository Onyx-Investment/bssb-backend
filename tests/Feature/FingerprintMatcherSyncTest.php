<?php

namespace Tests\Feature;

use App\Models\BiometricEnrolment;
use App\Models\DuplicateFlag;
use App\Models\FingerprintTemplate;
use App\Models\Lga;
use App\Models\Student;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FingerprintMatcherSyncTest extends TestCase
{
    public function test_saved_fingerprints_are_loaded_into_the_matcher_and_duplicates_flagged(): void
    {
        $lga = Lga::where('code', 'NIN')->value('id');
        $ids = [];
        foreach (['One', 'Two'] as $n) {
            $s = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Sync', 'first_name' => $n, 'date_of_birth' => '2006-01-01', 'lga_id' => $lga]);
            $e = BiometricEnrolment::create(['student_id' => $s->id, 'status' => 'enrolled', 'enrolled_at' => now()]);
            FingerprintTemplate::create(['biometric_enrolment_id' => $e->id, 'finger' => 'L_THUMB', 'template' => 'png:'.base64_encode("print-$n"), 'template_2' => 'png:'.base64_encode("print-$n-again"), 'quality' => 80]);
            $ids[] = $s->id;
        }

        // Matching switched off: the command explains what to do.
        $this->artisan('bsguss:sync-fingerprints')->assertExitCode(1);

        config(['bsguss.fingerprint.driver' => 'http', 'bsguss.fingerprint.url' => 'http://matcher.test']);
        $this->app->bind(\App\Services\Biometrics\FingerprintMatcher::class, \App\Services\Biometrics\HttpFingerprintMatcher::class);
        $sent = [];
        Http::fake([
            'matcher.test/health' => Http::response(['ok' => true]),
            'matcher.test/subjects/*' => function ($request) use (&$sent, $ids) {
                $id = (int) basename($request->url());
                $sent[$id] = $request['templates'];

                // The second student's thumb matches the first.
                return Http::response(['matches' => $id === $ids[1] ? [['subject_id' => $ids[0], 'score' => 77.5, 'finger' => 'L_THUMB']] : []]);
            },
        ]);

        $this->artisan('bsguss:sync-fingerprints')->assertExitCode(0);
        $this->assertSame('png:'.base64_encode('print-One'), $sent[$ids[0]]['L_THUMB']); // decrypted before sending
        $this->assertSame('png:'.base64_encode('print-One-again'), $sent[$ids[0]]['L_THUMB#2']); // the second scan too
        $this->assertTrue(DuplicateFlag::where('student_id', $ids[0])->where('other_student_id', $ids[1])->where('match_type', 'fingerprint')->exists());

        // Running it again does not raise the flag twice.
        $this->artisan('bsguss:sync-fingerprints')->assertExitCode(0);
        $this->assertSame(1, DuplicateFlag::where('match_type', 'fingerprint')->count());
    }

    public function test_two_scans_of_a_finger_are_compared_only_when_matching_is_on(): void
    {
        $this->asStaff('biometrics@bsguss.local')->postJson('/api/v1/admin/biometrics/compare', ['a' => 'png:x', 'b' => 'png:y'])
            ->assertOk()->assertJson(['checked' => false, 'score' => null, 'threshold' => 40]);

        config(['bsguss.fingerprint.driver' => 'http', 'bsguss.fingerprint.url' => 'http://matcher.test']);
        $this->app->bind(\App\Services\Biometrics\FingerprintMatcher::class, \App\Services\Biometrics\HttpFingerprintMatcher::class);
        Http::fake(['matcher.test/compare' => Http::response(['score' => 73.8])]);
        $this->postJson('/api/v1/admin/biometrics/compare', ['a' => 'png:x', 'b' => 'png:y'])->assertOk()->assertJson(['checked' => true, 'score' => 73.8]);

        $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/biometrics/compare', ['a' => 'png:x', 'b' => 'png:y'])->assertForbidden();
    }
}
