<?php

namespace Tests\Feature;

use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\Course;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Payment;
use App\Models\ScholarshipProgramme;
use App\Models\SecondaryPupil;
use App\Models\Student;
use App\Services\GraduationService;
use App\Support\ReferenceGenerator;
use Tests\TestCase;

class GraduationTest extends TestCase
{
    private int $n = 0;

    private function award(ScholarshipProgramme $p, array $admission, string $category = 'university'): Application
    {
        $i = ++$this->n;
        $s = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Grad', 'first_name' => "Student$i", 'date_of_birth' => '2005-01-01',
            'gender' => 'female', 'phone' => '+2348071000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'state_of_origin' => 'Bauchi', 'lga_id' => Lga::value('id')]);
        AdmissionRecord::create(['student_id' => $s->id, 'institution_id' => Institution::where('category', $category)->value('id'), 'is_scholarship_admission' => true] + $admission);
        $a = Application::create(['student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'reference' => ReferenceGenerator::application($p->year), 'status' => 'eligible', 'channel' => 'online']);
        $a->transition('awarded');

        return $a->fresh();
    }

    public function test_final_session_rules(): void
    {
        $p = ScholarshipProgramme::active('tertiary'); // 2026/2027
        $uni = Institution::where('category', 'university')->value('id');
        $six = Course::create(['institution_id' => $uni, 'name' => 'Test Medicine Course', 'duration_years' => 6]);

        $listed = $this->award($p, ['course_id' => $six->id, 'admission_session' => '2024/2025']);
        $this->assertSame('2029/2030', GraduationService::forApplication($listed)['final_session']); // 2024 + 6 - 1

        $typed = $this->award($p, ['department' => 'Pharmacy', 'admission_session' => '2026/2027']);
        $this->assertSame('2030/2031', GraduationService::forApplication($typed)['final_session']); // typed name: 5 years

        $de = $this->award($p, ['department' => 'Economics', 'admission_session' => '2026/2027', 'admission_type' => 'DE']);
        $this->assertSame('2028/2029', GraduationService::forApplication($de)['final_session']); // 4 years, direct entry: 3

        $poly = $this->award($p, ['department' => 'Accountancy'], 'polytechnic'); // no session: award session 2026/2027, 2 years
        $g = GraduationService::forApplication($poly);
        $this->assertSame('2027/2028', $g['final_session']);
        $this->assertStringContainsString('session of the award', $g['basis']);
        $polyNursing = $this->award($p, ['department' => 'Nursing Science', 'admission_session' => '2026/2027'], 'polytechnic');
        $this->assertSame('2027/2028', GraduationService::forApplication($polyNursing)['final_session']); // name rules are for universities

        // Secondary: SS3 is the last class.
        $ss1 = new SecondaryPupil(['class_level' => 'SS1', 'class_session' => '2026/2027']);
        $this->assertSame('2028/2029', GraduationService::forPupil($ss1)['final_session']);
        $this->assertSame('SS3', GraduationService::classIn($ss1, '2028/2029'));
        $this->assertNull(GraduationService::classIn($ss1, '2029/2030'));

        $this->assertSame('final', GraduationService::standing(2026, '2026/2027'));
        $this->assertSame('next', GraduationService::standing(2027, '2026/2027'));
        $this->assertSame('stopped', GraduationService::standing(2025, '2026/2027'));
    }

    public function test_rounds_pay_continuing_students_and_stop_after_the_final_session(): void
    {
        // This test is about the final session; results (CGPA) for continuing students are tested in ContinuingStudentsTest.
        \App\Support\AcademicStanding::save(false, []);
        $current = ScholarshipProgramme::active('tertiary'); // 2026/2027
        $old = ScholarshipProgramme::create(['name' => 'Tertiary 2024', 'code' => 'T2024', 'level' => 'tertiary', 'year' => 2024, 'session' => '2023/2024', 'is_active' => false]);
        $older = ScholarshipProgramme::create(['name' => 'Tertiary 2023', 'code' => 'T2023', 'level' => 'tertiary', 'year' => 2023, 'session' => '2022/2023', 'is_active' => false]);

        $finalYear = $this->award($old, ['department' => 'Economics', 'admission_session' => '2023/2024']);  // final 2026/2027
        $finished = $this->award($older, ['department' => 'Economics', 'admission_session' => '2022/2023']); // final 2025/2026
        $fresh = $this->award($current, ['department' => 'Accountancy', 'admission_session' => '2026/2027'], 'polytechnic'); // final 2027/2028

        $res = $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/finance/rounds', ['name' => '2026/2027 first instalment', 'amount_mode' => 'flat', 'flat_amount' => 100000])
            ->assertCreated()->assertJsonPath('added', 2)->assertJsonPath('past_final_session', 1)->json('round');
        $this->assertEqualsCanonicalizing([$finalYear->student_id, $fresh->student_id], Payment::where('payment_round_id', $res['id'])->pluck('student_id')->all());

        // A tertiary round can be changed without a "pay to" (it is only for secondary rounds).
        $this->asStaff('finance@bsguss.local')->putJson("/api/v1/admin/finance/rounds/{$res['id']}", ['name' => '2026/2027 first instalment', 'amount_mode' => 'flat', 'flat_amount' => 120000, 'pay_to' => null])->assertOk();

        $list = $this->asStaff('finance@bsguss.local')->getJson('/api/v1/admin/stoppages?level=tertiary&standing=')->assertOk()->json();
        $this->assertSame(1, $list['counts']['final']);
        $this->assertSame(1, $list['counts']['next']);
        $this->assertSame(1, $list['counts']['stopped']);
        $this->asStaff('finance@bsguss.local')->get('/api/v1/admin/stoppages?level=tertiary&format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        // Left the institution early: the final session is set to last session; the unpaid payment is held.
        $this->asStaff('finance@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finalYear->id}", ['final_session' => '2025/2026', 'note' => 'Left the institution'])->assertForbidden();
        $this->asStaff('supervisor@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finalYear->id}", ['final_session' => '2025/2026'])->assertUnprocessable(); // reason needed
        $this->asStaff('supervisor@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finalYear->id}", ['final_session' => '2025/2027', 'note' => 'Left the institution'])->assertUnprocessable();
        $this->asStaff('supervisor@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finalYear->id}", ['final_session' => '2025/2026', 'note' => 'Left the institution'])
            ->assertOk()->assertJsonPath('held', 1);
        $this->assertSame('held', Payment::where('student_id', $finalYear->student_id)->value('status'));

        // An extra year brings the finished student back for new rounds.
        $this->asStaff('superadmin@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finished->id}", ['final_session' => '2026/2027', 'note' => 'Repeated 300 level, letter seen'])->assertOk();
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/rounds/{$res['id']}/add-students")->assertOk()->assertJsonPath('added', 1);

        // Back to the worked-out session.
        $this->asStaff('superadmin@bsguss.local')->putJson("/api/v1/admin/stoppages/tertiary/{$finished->id}", ['final_session' => null])->assertOk()->assertJsonPath('final_session', '2025/2026');
    }

    public function test_super_admin_can_approve_their_own_schedule_others_cannot(): void
    {
        $p = ScholarshipProgramme::active('tertiary');
        $a = $this->award($p, ['department' => 'Economics', 'admission_session' => '2026/2027']);
        $a->student->bankAccount()->create(['bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => '0123456789', 'account_last4' => '6789', 'account_number_hash' => hash('sha256', '0123456789'), 'account_name' => 'GRAD STUDENT', 'name_check' => 'matched']);

        foreach (['finance@bsguss.local', 'superadmin@bsguss.local'] as $who) {
            $round = $this->asStaff($who)->postJson('/api/v1/admin/finance/rounds', ['name' => "Round by $who", 'amount_mode' => 'flat', 'flat_amount' => 5000])->assertCreated()->json('round');
            Payment::where('payment_round_id', $round['id'])->update(['status' => 'verified', 'verified_at' => now()]);
            $s = $this->asStaff($who)->postJson("/api/v1/admin/finance/rounds/{$round['id']}/schedule")->assertCreated()->json();
            $res = $this->asStaff($who)->postJson("/api/v1/admin/finance/schedules/{$s['id']}/approve");
            $who === 'superadmin@bsguss.local' ? $res->assertOk() : $res->assertForbidden();
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'finance.schedule_approved']);
    }
}
