<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Student;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    private function csv(array $rows): UploadedFile
    {
        $lines = ['S/N,Surname,First Name,Sex,DOB,LGA,Ward,Phone No,JAMB Reg No,JAMB Score,Exam Body,Exam No'];
        foreach ($rows as $i => $r) {
            $lines[] = ($i + 1).','.implode(',', $r);
        }

        return UploadedFile::fake()->createWithContent('register.csv', implode("\n", $lines));
    }

    public function test_full_import_pipeline_with_validation_duplicates_commit_and_claim(): void
    {
        $file = $this->csv([
            ['MUSA', 'Aisha', 'F', '03/04/2008', 'Bauchi', 'Ward 1', '08031234567', '20261234567AB', '250', 'WAEC', '4101234001'],
            ['BELLO', 'Ibrahim', 'Male', '2007-11-20', 'T/Balewa', '', '0803 999 8877', '20261234568AC', '210', 'NECO', '4101234002'],
            ['YAKUBU', 'Fatima', 'F', '15-Jan-2008', 'Katugum', '', '', '20261234569AD', '199', 'WAEC', '4101234003'],   // LGA typo, no phone
            ['ADAMU', 'Sani', 'M', 'not a date', 'Bauchi', '', '08030000000', '', '', '', ''],                            // bad DOB
            ['GARBA', 'Usman', 'M', '01/01/2008', 'Lagos Island', '', '08030000001', '20261234570AE', '220', 'WAEC', '4101234005'], // not a Bauchi LGA
            ['MUSA', 'Aisha', 'F', '03/04/2008', 'Bauchi', 'Ward 1', '08031234567', '20261234567AB', '250', 'WAEC', '4101234001'],  // repeat of row 1
        ]);

        $this->asStaff('import@bsguss.local');
        $res = $this->postJson('/api/v1/admin/imports', ['file' => $file, 'source_name' => '2026 SS3 register'])->assertCreated();
        $batchId = $res->json('id');
        $suggested = $res->json('column_map');
        $this->assertSame('Surname', $suggested['surname']);
        $this->assertSame('DOB', $suggested['date_of_birth']);
        $this->assertSame('JAMB Reg No', $suggested['jamb_reg_no']);

        $this->putJson("/api/v1/admin/imports/{$batchId}/mapping", ['column_map' => $suggested])->assertOk();
        $batch = ImportBatch::find($batchId);
        $this->assertSame('validated', $batch->status);
        $this->assertSame(6, $batch->total_rows);
        $this->assertSame(2, $batch->error_rows, 'bad DOB and non-Bauchi LGA are errors');
        $this->assertSame(1, $batch->duplicate_rows, 'row 6 repeats row 1');
        $this->assertSame(3, $batch->valid_rows + $batch->warning_rows);

        $yakubu = $batch->rows()->where('row_number', 4)->first();
        $this->assertSame('KAT', \App\Models\Lga::find($yakubu->normalised['lga_id'])->code, 'Katugum fuzzy-matches Katagum');
        $this->assertSame('2008-01-15', $yakubu->normalised['date_of_birth']);
        $this->assertArrayHasKey('phone', $yakubu->warnings);

        // Officer fixes the bad DOB inline
        $adamu = $batch->rows()->where('row_number', 5)->first();
        $this->patchJson("/api/v1/admin/imports/{$batchId}/rows/{$adamu->id}", ['raw' => ['DOB' => '12/12/2007']])->assertOk();
        $this->assertSame('warning', $adamu->fresh()->status);

        // Commit needs a second person
        $this->postJson("/api/v1/admin/imports/{$batchId}/commit")->assertOk();
        $this->postJson("/api/v1/admin/imports/{$batchId}/approve")->assertForbidden();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/imports/{$batchId}/approve")->assertOk();
        $this->assertSame('committed', $batch->fresh()->status);
        $this->assertSame(4, Student::where('import_batch_id', $batchId)->count());

        $aisha = Student::where('surname', 'MUSA')->first();
        $this->assertSame('+2348031234567', $aisha->phone);
        $this->assertContains('date_of_birth', $aisha->locked_fields);

        // Re-importing the same person in a later file is flagged against the existing record
        $file2 = $this->csv([['MUSA', 'Aisha', 'F', '03/04/2008', 'Bauchi', '', '08031234567', '20261234567AB', '250', 'WAEC', '4101234001']]);
        $this->asStaff('import@bsguss.local');
        $b2 = $this->postJson('/api/v1/admin/imports', ['file' => $file2, 'source_name' => 'second file'])->json();
        $this->putJson("/api/v1/admin/imports/{$b2['id']}/mapping", ['column_map' => $b2['column_map']])->assertOk();
        $row = ImportBatch::find($b2['id'])->rows()->first();
        $this->assertSame('duplicate', $row->status);
        $this->assertSame($aisha->id, $row->duplicate_of_student_id);

        // The student claims her record online
        $this->app['auth']->forgetGuards();
        $lookup = ['exam_number' => '20261234567ab', 'date_of_birth' => '2008-04-03', 'surname' => 'musa'];
        $this->postJson('/api/v1/claim/lookup', $lookup)->assertOk()->assertJsonPath('needs_assisted_claim', false);
        $token = $this->postJson('/api/v1/claim/verify', $lookup + ['code' => self::OTP])->assertOk()->json('claim_token');
        $auth = $this->postJson('/api/v1/claim/complete', ['claim_token' => $token, 'password' => 'Secret123', 'password_confirmation' => 'Secret123'])
            ->assertCreated()->json('token');
        $this->assertSame('claimed', $aisha->fresh()->record_status);

        $show = $this->withToken($auth)->getJson('/api/v1/student/application')->assertOk();
        $this->assertSame('MUSA', $show->json('profile.surname'));
        $this->assertSame('20261234567AB', $show->json('profile.jamb_records.0.reg_no'));

        // Rollback is blocked once a record is claimed
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/imports/{$batchId}/rollback")->assertUnprocessable();

        // A new registrant using the same JAMB number is sent to the claim flow (409), not given a second record
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register/start', ['phone' => '08091112222', 'jamb_reg_no' => '20261234568AC'])->assertStatus(409)->assertJsonPath('redirect', 'claim');
    }

    public function test_assisted_claim_for_record_without_phone(): void
    {
        $s = Student::create(['source' => 'legacy_import', 'record_status' => 'unclaimed', 'surname' => 'YAKUBU', 'first_name' => 'FATIMA',
            'date_of_birth' => '2008-01-15', 'lga_id' => \App\Models\Lga::where('code', 'BAU')->value('id'), 'locked_fields' => ['surname']]);
        $s->jambRecords()->create(['reg_no' => '20269999999ZZ']);

        $this->postJson('/api/v1/claim/lookup', ['exam_number' => '20269999999ZZ', 'date_of_birth' => '2008-01-15', 'surname' => 'Yakubu'])
            ->assertOk()->assertJsonPath('needs_assisted_claim', true);

        $this->asStaff('verifier@bsguss.local')->postJson("/api/v1/admin/register/{$s->id}/assisted-claim", [
            'phone' => '08075556666', 'password' => 'Temp12345', 'documents_checked' => true,
        ])->assertOk();
        $this->assertSame('claimed', $s->fresh()->record_status);
        $this->assertSame('assisted', $s->claims()->first()->method);
    }
}
