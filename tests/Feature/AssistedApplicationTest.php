<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AssistedApplicationTest extends TestCase
{
    public function test_officer_fills_application_for_register_student_then_captures_fingerprints(): void
    {
        \App\Support\ConsentSettings::save(true);
        // A record from the imported register: no account, no phone.
        $s = Student::create([
            'source' => 'legacy_import', 'record_status' => 'unclaimed', 'surname' => 'BALA', 'first_name' => 'AMINA',
            'date_of_birth' => '2009-05-01', 'gender' => 'female', 'lga_id' => Lga::where('code', 'NIN')->value('id'),
            'locked_fields' => ['surname', 'first_name', 'date_of_birth', 'gender', 'lga_id'],
        ]);
        $s->jambRecords()->create(['reg_no' => '20267770001AA', 'exam_year' => 2026, 'score' => 255]);
        $base = "/api/v1/admin/assisted/{$s->id}";

        $this->asStaff('verifier@bsguss.local');
        $show = $this->getJson($base)->assertOk();
        $this->assertSame('assisted', $show->json('assisted.channel'));
        $this->assertTrue($show->json('assisted.phone_editable'));
        $this->assertContains('Phone number', array_column($show->json('application.missing'), 'item'));

        $this->putJson("$base/personal", [
            'surname' => 'CHANGED', 'first_name' => 'Amina', 'date_of_birth' => '2001-01-01', 'gender' => 'female', 'lga_id' => $s->lga_id,
            'phone' => '08091234567', 'ward_name' => 'Ningi', 'community' => 'Ningi', 'residential_address' => 'Emir Road, Ningi',
            'guardian' => ['name' => 'Bala Musa', 'relationship' => 'father', 'phone' => '08098887766'],
        ])->assertOk();
        $s->refresh();
        $this->assertSame('BALA', $s->surname, 'Register values stay locked for officers too');
        $this->assertSame('+2348091234567', $s->phone);

        $this->putJson("$base/academic", [
            'jamb' => ['reg_no' => '20267770001AA', 'exam_year' => 2026, 'score' => 255, 'first_choice_institution_id' => \App\Models\Institution::where('acronym', 'ATBU')->value('id'), 'first_choice_course' => 'Computer Science'],
            'ssce' => [['exam_body' => 'NECO', 'exam_year' => 2026, 'exam_number' => '1010101010', 'exam_type' => 'internal', 'subjects' => [
                ['subject' => 'English Language', 'grade' => 'B3'], ['subject' => 'Mathematics', 'grade' => 'B2'], ['subject' => 'Biology', 'grade' => 'C4'],
                ['subject' => 'Chemistry', 'grade' => 'C5'], ['subject' => 'Physics', 'grade' => 'C6'],
            ]]],
        ])->assertOk();
        $inst = Institution::where('acronym', 'ATBU')->first();
        $this->putJson("$base/admission", [
            'institution_id' => $inst->id, 'course_id' => Course::where('institution_id', $inst->id)->where('name', 'Nursing Science')->value('id'),
            'admission_session' => '2026/2027', 'admission_type' => 'UTME', 'acceptance_status' => 'accepted',
        ])->assertOk();

        foreach ($show->json('document_types') as $t) {
            if ($t['required']) {
                $meta = $t['code'] === 'LGA_INDIGENE_LETTER' ? ['issuing_lga_id' => $s->lga_id, 'reference_number' => 'R1', 'date_issued' => '2026-05-01']
                    : ($t['code'] === 'BIRTH_CERT' ? ['issuing_authority' => 'NPC', 'certificate_number' => 'C1', 'date_of_birth_on_certificate' => '2009-05-01'] : []);
                $this->post("$base/documents", ['document_type_id' => $t['id'], 'file' => UploadedFile::fake()->create('d.pdf', 50, 'application/pdf'), 'metadata' => $meta], ['Accept' => 'application/json'])->assertOk();
            }
        }

        $session = $this->postJson("$base/face/session")->assertOk()->json();
        $this->postJson("$base/face/capture", ['token' => $session['token'], 'image' => $this->jpeg(), 'signals' => ['completed' => $session['challenge'], 'faces' => 1]])->assertOk();
        $this->assertTrue($s->currentFace('centre')->exists(), 'Officer photo also counts as the centre photo');

        // Guardian present in person (student is 17)
        $this->postJson("$base/consent/attest", ['guardian_name' => 'Bala Musa', 'relationship' => 'father', 'phone' => '08098887766', 'guardian_present' => true])->assertOk();

        $this->postJson("$base/submit", ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertUnprocessable(); // student_present missing
        $res = $this->postJson("$base/submit", ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true, 'student_present' => true])->assertOk();
        $this->assertSame('under_verification', $res->json('application.status'));
        $this->assertNull($s->fresh()->user_id, 'No account was needed');

        // Fingerprints straight away, no separate centre photo
        $this->app['auth']->forgetGuards();
        $tpl = base64_encode(random_bytes(300));
        $this->asStaff('biometrics@bsguss.local')->postJson("/api/v1/admin/centre/students/{$s->id}/fingerprints", [
            'fingers' => collect(['L_THUMB', 'R_THUMB', 'L_INDEX', 'R_INDEX'])->map(fn ($f) => ['finger' => $f, 'template' => $tpl, 'quality' => 80])->all(),
        ])->assertOk()->assertJsonPath('status', 'enrolled');

        // Shows on the applicants page as an assisted, enrolled application
        $this->app['auth']->forgetGuards();
        $list = $this->asStaff('supervisor@bsguss.local')->getJson('/api/v1/admin/applicants?channel=assisted')->assertOk();
        $this->assertSame(1, $list->json('total'));
        $this->assertSame('enrolled', $list->json('data.0.biometrics'));
        $this->assertSame('Verification Officer Demo', $list->json('data.0.application.assisted_by'));
        $this->getJson('/api/v1/admin/applicants/summary')->assertOk()->assertJsonPath('by_channel.assisted', 1);

        // The student can still claim the record online later
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/claim/lookup', ['exam_number' => '20267770001AA', 'date_of_birth' => '2009-05-01', 'surname' => 'Bala'])
            ->assertOk()->assertJsonPath('needs_assisted_claim', false);
    }

    public function test_officer_outside_lga_cannot_fill_application(): void
    {
        $s = Student::create(['source' => 'legacy_import', 'surname' => 'X', 'first_name' => 'Y', 'lga_id' => Lga::where('code', 'NIN')->value('id')]);
        // biometric officer has no LGA scope (centre scope only) so is statewide; indigene officer is scoped to Bauchi LGA and lacks the role
        $this->asStaff('indigene@bsguss.local')->getJson("/api/v1/admin/assisted/{$s->id}")->assertForbidden();
    }
}
