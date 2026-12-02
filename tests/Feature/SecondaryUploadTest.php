<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\SecondaryPupil;
use App\Models\SecondarySchool;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class SecondaryUploadTest extends TestCase
{
    public function test_upload_secondary_students_with_checks_approval_and_rollback(): void
    {
        $lines = [
            'Surname,First Name,Sex,Class,School,School LGA,LGA,Parent Name,Parent Phone,Income,Reason,Fees,Pay To',
            'Usman,Zara,F,JSS 2,"Government Day Secondary School Demo",Bauchi,Bauchi,Hadiza Usman,08031112233,25000,widow,45000,school',
            'Garba,Ali,M,SSS3,GSS Kofar Wambai,Bauchi,Ganjuwa,Garba Musa,08035556677,none,orphan; large family,,parent',
            'Idris,Musa,M,Primary 5,GSS Kofar Wambai,Bauchi,Bauchi,Idris Bala,08030000000,,,,',
            'Usman,Zara,F,JSS2,"Government Day Secondary School Demo",Bauchi,Bauchi,Hadiza Usman,08031112233,25000,widow,45000,school',
            'Okafor,Chidi,M,SS1,GSS Kofar Wambai,Bauchi,Enugu,Ngozi Okafor,08032223344,,,,',
        ];
        $file = UploadedFile::fake()->createWithContent('ss-list.csv', implode("\n", $lines));

        $this->asStaff('import@bsguss.local');
        $b = $this->postJson('/api/v1/admin/imports', ['file' => $file, 'source_name' => 'Bauchi LGA secondary list', 'kind' => 'secondary'])->assertCreated()->json();
        $this->assertSame('secondary', $b['kind']);
        $this->assertSame(['surname', 'first_name', 'gender', 'class_level', 'school', 'school_lga', 'lga', 'guardian_name', 'guardian_phone', 'household_income', 'reasons', 'annual_fee', 'pay_to'],
            array_keys($b['column_map']), 'every column is matched automatically');
        $this->getJson('/api/v1/admin/imports?kind=secondary')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/admin/imports?kind=register')->assertJsonPath('total', 0);
        $this->getJson('/api/v1/admin/imports/fields?kind=secondary')->assertJsonPath('fields.class_level.required', true);

        $this->putJson("/api/v1/admin/imports/{$b['id']}/mapping", ['column_map' => $b['column_map']])->assertOk();
        $batch = ImportBatch::find($b['id']);
        $this->assertSame('validated', $batch->status);
        $this->assertSame(2, $batch->error_rows, 'Primary 5 is not a secondary class; Enugu is not a Bauchi LGA');
        $this->assertSame(1, $batch->duplicate_rows, 'row 5 repeats row 2');
        $this->assertSame(2, $batch->valid_rows + $batch->warning_rows);
        $garba = $batch->rows()->where('row_number', 3)->first();
        $this->assertSame('SS3', $garba->normalised['class_level']);
        $this->assertSame(['orphan', 'large_household'], $garba->normalised['indigence_reasons']);
        $this->assertSame('none', $garba->normalised['household_income']);
        $this->assertStringContainsString('New school', $garba->warnings['school']);

        // Fix the class inline.
        $idris = $batch->rows()->where('row_number', 4)->first();
        $this->patchJson("/api/v1/admin/imports/{$b['id']}/rows/{$idris->id}", ['raw' => ['Class' => 'JSS1']])->assertOk();
        $this->assertNotSame('error', $idris->fresh()->status);

        $this->postJson("/api/v1/admin/imports/{$b['id']}/commit")->assertOk();
        $this->postJson("/api/v1/admin/imports/{$b['id']}/approve")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/imports/{$b['id']}/approve")->assertOk();
        $this->assertSame('committed', $batch->fresh()->status);

        $pupils = SecondaryPupil::where('import_batch_id', $b['id'])->get();
        $this->assertCount(3, $pupils);
        $this->assertTrue($pupils->every(fn ($p) => $p->status === 'nominated'), 'uploaded students wait for screening and approval');
        $zara = $pupils->firstWhere('first_name', 'Zara');
        $this->assertSame('JSS2', $zara->class_level);
        $this->assertSame('school', $zara->pay_to);
        $this->assertSame(['single_parent'], $zara->indigence_reasons);
        $this->assertEquals(45000, $zara->annual_fee);
        $this->assertSame('guardian', $pupils->firstWhere('first_name', 'Ali')->pay_to);
        $this->assertSame(1, SecondarySchool::where('name', 'GSS Kofar Wambai')->count(), 'the new school was added once');

        $this->getJson("/api/v1/admin/imports/{$b['id']}")->assertJsonPath('can_rollback', true);
        $this->postJson("/api/v1/admin/imports/{$b['id']}/rollback")->assertOk();
        $this->assertSame(0, SecondaryPupil::where('import_batch_id', $b['id'])->count());
    }
}
