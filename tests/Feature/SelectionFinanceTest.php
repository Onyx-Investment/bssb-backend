<?php

namespace Tests\Feature;

use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Payment;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Support\ReferenceGenerator;
use Tests\TestCase;

class SelectionFinanceTest extends TestCase
{
    private function candidate(int $i, int $jamb, int $lgaId, string $category = 'university'): Application
    {
        $p = ScholarshipProgramme::active();
        $s = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Candidate', 'first_name' => "Number$i",
            'date_of_birth' => '2007-01-01', 'gender' => $i % 2 ? 'female' : 'male', 'phone' => '+23480700000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
            'state_of_origin' => 'Bauchi', 'lga_id' => $lgaId]);
        $s->jambRecords()->create(['reg_no' => "JAMB$i", 'exam_year' => 2026, 'score' => $jamb]);
        $s->ssceRecords()->create(['exam_body' => 'WAEC', 'exam_year' => 2025, 'exam_number' => "WA$i", 'subjects' => [
            ['subject' => 'English Language', 'grade' => 'B2'], ['subject' => 'Mathematics', 'grade' => 'B3'], ['subject' => 'Biology', 'grade' => 'C4'],
            ['subject' => 'Chemistry', 'grade' => 'C5'], ['subject' => 'Physics', 'grade' => 'C6'],
        ]]);
        AdmissionRecord::create(['student_id' => $s->id, 'institution_id' => Institution::where('category', $category)->value('id'), 'department' => 'Biology', 'is_scholarship_admission' => true]);

        return Application::create(['student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'reference' => ReferenceGenerator::application($p->year), 'status' => 'eligible', 'channel' => 'online']);
    }

    public function test_selection_rules_quota_confirm_and_award_need_two_people(): void
    {
        [$a, $b] = Lga::orderBy('name')->take(2)->pluck('id')->all();
        $apps = [
            $this->candidate(1, 300, $a), $this->candidate(2, 280, $a), $this->candidate(3, 260, $a),
            $this->candidate(4, 200, $b), $this->candidate(5, 180, $b),
        ];

        // Super admin sets: 3 awards, one guaranteed place each for LGA A and LGA B, the rest on merit.
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/selection/rules', [
            'jamb_weight' => 70, 'ssce_weight' => 20, 'total_awards' => 3, 'lga_quota' => 'custom', 'lga_quota_custom' => [$a => 1, $b => 1],
            'priorities' => ['female' => ['enabled' => false, 'points' => 5], 'courses' => ['enabled' => false, 'points' => 5, 'list' => []], 'bauchi_institution' => ['enabled' => false, 'points' => 3]],
        ])->assertUnprocessable(); // weights must add up to 100
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/selection/rules', [
            'jamb_weight' => 70, 'ssce_weight' => 30, 'total_awards' => 3, 'lga_quota' => 'custom', 'lga_quota_custom' => [$a => 1, $b => 1],
            'priorities' => ['female' => ['enabled' => false, 'points' => 5], 'courses' => ['enabled' => false, 'points' => 5, 'list' => []], 'bauchi_institution' => ['enabled' => false, 'points' => 3]],
        ])->assertOk();
        $this->asStaff('supervisor@bsguss.local')->putJson('/api/v1/admin/selection/rules', [])->assertForbidden();

        $preview = $this->asStaff('supervisor@bsguss.local')->getJson('/api/v1/admin/selection')->assertOk()->json();
        $selected = collect($preview['rows'])->where('outcome', 'selected')->pluck('application_id')->sort()->values()->all();
        // LGA A's best (1), LGA B's best (4), then the best remaining on merit (2).
        $this->assertSame([$apps[0]->id, $apps[1]->id, $apps[3]->id], $selected);

        // The student portal shows the criteria in plain words.
        $this->getJson('/api/v1/programme')->assertOk()->assertJsonPath('selection.total_awards', 3);

        $this->asStaff('supervisor@bsguss.local')->postJson('/api/v1/admin/selection/confirm')->assertOk();
        $this->assertSame('selected', $apps[0]->fresh()->status);
        $this->assertSame('reserve', $apps[2]->fresh()->status);

        // Maker-checker: whoever confirmed cannot also approve; the executive can.
        $this->asStaff('superadmin@bsguss.local')->postJson('/api/v1/admin/selection/approve')->assertOk();
        $this->assertSame('awarded', $apps[0]->fresh()->status);
    }

    public function test_second_approval_can_be_switched_off_so_confirming_awards(): void
    {
        $lga = Lga::value('id');
        $one = $this->candidate(21, 300, $lga);
        $two = $this->candidate(22, 250, $lga);

        // On by default; only the super admin changes it.
        $this->asStaff('supervisor@bsguss.local')->getJson('/api/v1/admin/selection')->assertOk()->assertJsonPath('second_approval', true);
        $this->asStaff('supervisor@bsguss.local')->putJson('/api/v1/admin/settings/awards', ['second_approval' => false])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/awards', ['second_approval' => false])->assertOk()->assertJson(['second_approval' => false]);
        $this->getJson('/api/v1/admin/settings/integrations')->assertOk()->assertJsonPath('awards.second_approval', false);

        // Off: the supervisor's confirmation awards the selected students straight away.
        $this->app['auth']->forgetGuards();
        $res = $this->asStaff('supervisor@bsguss.local')->postJson('/api/v1/admin/selection/confirm')->assertOk()->json();
        $this->assertSame(2, $res['selected']);
        $this->assertSame(2, $res['awarded']);
        $this->assertSame('awarded', $one->fresh()->status);
        $this->assertNotNull($one->fresh()->awarded_at);
        $this->assertSame('awarded', $two->fresh()->status);
        $this->getJson('/api/v1/admin/selection')->assertOk()->assertJsonPath('second_approval', false)->assertJsonPath('summary.awaiting_award', 0);
    }

    public function test_round_desk_verification_schedule_and_payment(): void
    {
        $lga = Lga::value('id');
        $one = $this->candidate(11, 300, $lga, 'university');
        $two = $this->candidate(12, 250, $lga, 'polytechnic');
        foreach ([$one, $two] as $app) {
            $app->transition('awarded');
        }

        // Round priced by institution type.
        $round = $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/finance/rounds', [
            'name' => '2026/2027 first instalment', 'amount_mode' => 'by_category',
            'category_amounts' => ['university' => 150000, 'polytechnic' => 100000, 'college_of_education' => 80000],
        ])->assertCreated()->assertJsonPath('added', 2)->json('round');
        $p1 = Payment::where('student_id', $one->student_id)->first();
        $p2 = Payment::where('student_id', $two->student_id)->first();
        $this->assertEquals(150000, $p1->amount);
        $this->assertEquals(100000, $p2->amount);

        // Desk: search (no fingerprints captured), bank account, manual verification with a note.
        $found = $this->asStaff('finance@bsguss.local')->getJson('/api/v1/admin/disbursement/search?q=Number11')->assertOk()->json();
        $this->assertSame($one->student_id, $found[0]['id']);
        $card = $this->asStaff('finance@bsguss.local')->getJson("/api/v1/admin/disbursement/students/{$one->student_id}")->assertOk();
        $card->assertJsonPath('fingerprints.enrolled', false);

        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/disbursement/payments/{$p1->id}/verify", ['method' => 'manual', 'note' => 'Face matched photo'])
            ->assertUnprocessable(); // no bank account yet
        $this->asStaff('finance@bsguss.local')->putJson("/api/v1/admin/disbursement/students/{$one->student_id}/bank", ['bank_code' => '058', 'account_number' => '0123456789', 'account_name' => 'Number11 Candidate'])
            ->assertOk()->assertJsonPath('account_masked', '******6789');
        $this->asStaff('finance@bsguss.local')->putJson("/api/v1/admin/disbursement/students/{$two->student_id}/bank", ['bank_code' => '057', 'account_number' => '0123456789', 'account_name' => 'Someone else'])
            ->assertUnprocessable(); // same account as another student
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/disbursement/payments/{$p1->id}/verify", ['method' => 'manual'])->assertUnprocessable(); // note required
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/disbursement/payments/{$p1->id}/verify", ['method' => 'manual', 'note' => 'Face matched photo; school ID seen'])
            ->assertOk()->assertJsonPath('status', 'verified');

        // Printable list of verified students, before the bank schedule.
        $print = $this->asStaff('finance@bsguss.local')->getJson("/api/v1/admin/finance/rounds/{$round['id']}/print")->assertOk()
            ->assertJsonPath('scope', 'verified')->assertJsonPath('count', 1)->json();
        $this->assertSame($p1->id, $print['rows'][0]['id']);
        $this->assertSame((float) $print['rows'][0]['amount'], (float) $print['total']);
        $this->assertNotEmpty($print['rows'][0]['account_number']);
        $this->asStaff('verifier@bsguss.local')->getJson("/api/v1/admin/finance/rounds/{$round['id']}/print")->assertForbidden();

        // Schedule: prepared by finance, approved by someone else, downloaded, then marked paid.
        $schedule = $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/rounds/{$round['id']}/schedule")->assertCreated()->json();
        $this->assertSame(1, $schedule['count']);
        $this->asStaff('finance@bsguss.local')->getJson("/api/v1/admin/finance/schedules/{$schedule['id']}/download")->assertStatus(422);
        $this->asStaff('finance@bsguss.local')->getJson("/api/v1/admin/finance/rounds/{$round['id']}/print")->assertJsonPath('count', 0); // now in the schedule
        $this->asStaff('finance@bsguss.local')->getJson("/api/v1/admin/finance/rounds/{$round['id']}/print?schedule_id={$schedule['id']}")->assertOk()
            ->assertJsonPath('scope', 'schedule')->assertJsonPath('count', 1)->assertJsonPath('schedule.status', 'prepared');
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$schedule['id']}/approve")->assertForbidden();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$schedule['id']}/approve")->assertOk();

        $csv = $this->asStaff('finance@bsguss.local')->get("/api/v1/admin/finance/schedules/{$schedule['id']}/download")->assertOk()->getContent();
        $this->assertStringContainsString('0123456789', $csv);
        $this->assertStringContainsString('150000.00', $csv);

        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$schedule['id']}/paid", ['bank_reference' => 'GTB-REMITA-778'])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame('paid', $p1->fresh()->status);
        $this->assertSame('pending', $p2->fresh()->status);
    }
}
