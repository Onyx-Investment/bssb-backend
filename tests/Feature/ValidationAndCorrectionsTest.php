<?php

namespace Tests\Feature;

use App\Models\CorrectionRequest;
use App\Models\Lga;
use Tests\TestCase;

class ValidationAndCorrectionsTest extends TestCase
{
    private function student(): string
    {
        $this->postJson('/api/v1/auth/register/start', ['phone' => '08061112222'])->assertOk();

        return $this->postJson('/api/v1/auth/register', [
            'phone' => '08061112222', 'code' => self::OTP, 'surname' => 'Garba', 'first_name' => 'Zainab',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertCreated()->json('token');
    }

    public function test_fields_refuse_the_wrong_kind_of_characters(): void
    {
        $this->postJson('/api/v1/auth/register/start', ['phone' => '0806abc2222'])->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/auth/register/start', ['phone' => '08061112222', 'jamb_reg_no' => 'ABC'])->assertJsonValidationErrors('jamb_reg_no');
        $token = $this->student();

        $lga = Lga::value('id');
        $bad = $this->withToken($token)->putJson('/api/v1/student/application/personal', [
            'surname' => 'Garba2', 'first_name' => 'Zai@nab', 'date_of_birth' => '2008-01-01', 'gender' => 'female',
            'nin' => '1234567890A', 'lga_id' => $lga, 'ward_name' => '###', 'community' => '12345', 'residential_address' => 'No 1 Road',
            'guardian' => ['name' => 'Musa 1', 'relationship' => 'father', 'phone' => '12345'],
        ])->assertUnprocessable()->json('errors');
        foreach (['surname', 'first_name', 'nin', 'ward_name', 'community', 'guardian.name', 'guardian.phone'] as $k) {
            $this->assertArrayHasKey($k, $bad, "$k should be refused");
        }
        // Names with hyphens and apostrophes are fine.
        $this->withToken($token)->putJson('/api/v1/student/application/personal', [
            'surname' => "Mu'azu-Bello", 'first_name' => 'Zainab', 'date_of_birth' => '2008-01-01', 'gender' => 'female',
            'nin' => '12345678901', 'lga_id' => $lga, 'ward_name' => 'Ward 2', 'community' => 'Kofar Wambai', 'residential_address' => 'No 1 Road',
            'guardian' => ['name' => "Garba Mu'azu", 'relationship' => 'father', 'phone' => '0806 111 3333'],
        ])->assertOk();

        $this->withToken($token)->putJson('/api/v1/student/application/academic', [
            'jamb' => ['reg_no' => 'JAMB-123', 'exam_year' => 2026, 'score' => 250],
            'ssce' => [['exam_body' => 'WAEC', 'exam_year' => 2025, 'exam_number' => 'ABCDEFG', 'exam_type' => 'internal', 'subjects' => []]],
        ])->assertJsonValidationErrors(['jamb.reg_no', 'ssce.0.exam_number']);
    }

    public function test_student_sends_several_corrections_in_one_request(): void
    {
        $token = $this->student();

        // Each new value is checked against its own field.
        $this->withToken($token)->postJson('/api/v1/student/corrections', ['reason' => 'My names were misspelt on the register.', 'changes' => [
            ['field' => 'surname', 'new_value' => 'Garb4'],
            ['field' => 'nin', 'new_value' => '1234ABC'],
            ['field' => 'lga_id', 'new_value' => 'Atlantis'],
        ]])->assertJsonValidationErrors(['changes.0.new_value', 'changes.1.new_value', 'changes.2.new_value']);
        $this->withToken($token)->postJson('/api/v1/student/corrections', ['reason' => 'Twice the same detail', 'changes' => [
            ['field' => 'surname', 'new_value' => 'Garba'], ['field' => 'surname', 'new_value' => 'Gerba'],
        ]])->assertJsonValidationErrors('changes.1.field');

        $lga = Lga::orderBy('name')->value('name');
        $this->withToken($token)->postJson('/api/v1/student/corrections', ['reason' => 'My names were misspelt on the register.', 'changes' => [
            ['field' => 'surname', 'new_value' => 'garbah'],
            ['field' => 'first_name', 'new_value' => 'Zainab'],
            ['field' => 'lga_id', 'new_value' => $lga],
            ['field' => 'nin', 'new_value' => '12345678901'],
        ]])->assertCreated()->assertJsonPath('count', 4);
        $this->assertSame('GARBAH', CorrectionRequest::where('field', 'surname')->value('new_value'));
        $this->assertSame(4, CorrectionRequest::where('reason', 'My names were misspelt on the register.')->count());

        // A detail with a pending request cannot be requested again.
        $this->withToken($token)->postJson('/api/v1/student/corrections', ['reason' => 'Another try at it', 'field' => 'surname', 'new_value' => 'Garba'])
            ->assertJsonValidationErrors('changes.0.field');
    }

    public function test_centre_desk_search_includes_the_latest_application(): void
    {
        $token = $this->student();
        $this->withToken($token)->postJson('/api/v1/student/corrections', ['reason' => 'Name was misspelt here.', 'field' => 'first_name', 'new_value' => 'Zainab']);
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->getJson('/api/v1/admin/centre/search?q=Garba')->assertOk()->assertJsonPath('0.full_name', 'GARBA ZAINAB');
    }
}
