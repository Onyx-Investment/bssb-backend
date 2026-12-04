<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Lga;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Services\Biometrics\FingerprintMatcher;
use App\Services\Biometrics\NullFingerprintMatcher;
use Tests\TestCase;

class ScreeningIdentifyTest extends TestCase
{
    public function test_fingerprint_pulls_up_the_student_on_the_screening_page(): void
    {
        $student = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Print', 'first_name' => 'Match', 'date_of_birth' => '2006-01-01', 'gender' => 'female', 'lga_id' => Lga::where('code', 'NIN')->value('id')]);
        $app = Application::create(['student_id' => $student->id, 'scholarship_programme_id' => ScholarshipProgramme::active('tertiary')->id, 'reference' => 'TEST/FP/1', 'status' => 'submitted', 'submitted_at' => now()]);

        // No matcher service: the officer is told to search instead.
        $this->asStaff('verifier@bsguss.local')->postJson('/api/v1/admin/cases/identify', ['template' => 'abc'])
            ->assertOk()->assertJsonPath('checked', false);

        $this->app->instance(FingerprintMatcher::class, new class extends NullFingerprintMatcher
        {
            public static int $id = 0;

            public function identify(string $probeTemplate): array
            {
                return ['checked' => true, 'matches' => $probeTemplate === 'known' ? [['student_id' => self::$id, 'score' => 88.5]] : []];
            }
        });
        $this->app->make(FingerprintMatcher::class)::$id = $app->student_id;

        $res = $this->postJson('/api/v1/admin/cases/identify', ['template' => 'known'])->assertOk();
        $this->assertTrue($res->json('checked'));
        $this->assertSame($app->student_id, $res->json('students.0.id'));
        $this->assertSame($app->id, $res->json('students.0.application.id'));
        $this->assertEquals(88.5, $res->json('students.0.score'));

        $this->postJson('/api/v1/admin/cases/identify', ['template' => 'stranger'])->assertOk()->assertJsonCount(0, 'students');
        $this->asStaff('biometrics@bsguss.local')->postJson('/api/v1/admin/cases/identify', ['template' => 'known'])->assertForbidden();
    }
}
