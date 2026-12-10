<?php

namespace Tests\Feature;

use App\Models\Lga;
use App\Models\Payment;
use App\Models\ScholarshipProgramme;
use App\Models\SecondaryPupil;
use App\Models\SecondarySchool;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SecondaryAndBudgetTest extends TestCase
{
    public function test_institution_kinds_switch_independently(): void
    {
        $this->asStaff('superadmin@bsguss.local');
        $this->putJson('/api/v1/admin/settings/institution-categories', ['categories' => ['polytechnic' => false]])->assertOk();
        $res = $this->putJson('/api/v1/admin/settings/institution-categories', ['categories' => ['college_of_education' => false]])->assertOk()->json();
        $on = collect($res)->pluck('enabled', 'key');
        $this->assertTrue($on['university']);
        $this->assertFalse($on['polytechnic'], 'Turning one kind off must not turn another back on');
        $this->assertFalse($on['college_of_education']);
        $this->putJson('/api/v1/admin/settings/institution-categories', ['categories' => ['university' => false]])->assertUnprocessable();
    }

    public function test_enrol_approve_pay_school_and_guardian_and_budget(): void
    {
        \App\Support\Modules::save(['secondary' => true]); // switched off by default: the scheme is for higher education
        config(['services.paystack.secret' => 'sk_test_x']);
        Http::fake([
            '*/bank/resolve?account_number=1111111111*' => Http::response(['status' => true, 'data' => ['account_name' => 'GOVERNMENT DAY SECONDARY SCHOOL DEMO']]),
            '*/bank/resolve?account_number=2222222222*' => Http::response(['status' => true, 'data' => ['account_name' => 'HAUWA BELLO']]),
            '*/bank/resolve?account_number=3333333333*' => Http::response(['status' => true, 'data' => ['account_name' => 'AMINA BELLO']]),
            '*/bank*' => Http::response(['status' => true, 'data' => [['name' => 'Zenith Bank', 'code' => '057', 'active' => true], ['name' => 'Access Bank', 'code' => '044', 'active' => true]], 'meta' => ['next' => null]]),
        ]);
        $school = SecondarySchool::where('name', 'like', 'Government Day%')->firstOrFail();
        $lga = Lga::value('id');

        // An officer enrols a pupil; the record waits for approval.
        $pupil = $this->asStaff('verifier@bsguss.local')->postJson('/api/v1/admin/secondary/pupils', [
            'secondary_school_id' => $school->id, 'class_level' => 'SS1', 'surname' => 'bello', 'first_name' => 'amina', 'gender' => 'female',
            'date_of_birth' => '2011-04-02', 'lga_id' => $lga, 'guardian_name' => 'Hauwa Bello', 'guardian_relationship' => 'mother',
            'guardian_phone' => '08031234567', 'household_size' => 7, 'household_income' => 'below_30k', 'indigence_reasons' => ['single_parent'],
        ])->assertCreated()->json('pupil');
        $this->assertSame('Bello', $pupil['surname']);
        $this->assertSame('nominated', $pupil['status']);
        $this->postJson('/api/v1/admin/secondary/pupils', [
            'secondary_school_id' => $school->id, 'class_level' => 'SS1', 'surname' => 'Bello', 'first_name' => 'Amina', 'gender' => 'female',
            'lga_id' => $lga, 'guardian_name' => 'X', 'guardian_relationship' => 'mother', 'household_income' => 'none', 'indigence_reasons' => ['orphan'],
        ])->assertUnprocessable(); // already enrolled at that school

        $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/approve")->assertForbidden(); // officers cannot approve
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/approve")->assertUnprocessable(); // not screened or verified
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local');
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/checks/household", ['status' => 'verified'])->assertUnprocessable(); // no letter yet
        $this->post("/api/v1/admin/secondary/pupils/{$pupil['id']}/documents", ['kind' => 'indigence_letter', 'file' => UploadedFile::fake()->create('letter.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/bank", ['bank_code' => '044', 'account_number' => '2222222222'])->assertOk()
            ->assertJsonPath('guardian_bank.name_check', 'matched');
        foreach (['identity', 'school', 'household'] as $c) {
            $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/checks/{$c}", ['status' => 'verified'])->assertOk();
        }
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/checks/screening", ['status' => 'verified'])->assertUnprocessable(); // set by screening only
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/checks/account", ['status' => 'verified'])->assertUnprocessable(); // school has no account yet

        // Finance adds the school's account; the account check can then pass.
        $this->app['auth']->forgetGuards();
        $this->asStaff('finance@bsguss.local')->putJson("/api/v1/admin/secondary/schools/{$school->id}/bank", ['bank_code' => '057', 'account_number' => '1111111111'])->assertOk()
            ->assertJsonPath('name_check', 'matched');
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/checks/account", ['status' => 'verified'])->assertOk();

        // Screening at the centre: live photo, then fingerprints. The Screening check follows.
        $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/screening/fingerprints", ['fingers' => []])->assertUnprocessable(); // photo first
        $session = $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/screening/photo-session")->assertOk()->json();
        $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/screening/photo", ['token' => $session['token'], 'image' => $this->jpeg(3), 'frames' => [],
            'signals' => ['completed' => $session['challenge'], 'faces' => 1]])->assertOk()->assertJsonPath('liveness_passed', null); // plain webcam photo: not checked
        $fingers = collect(config('bsguss.fingerprint.required_fingers'))->map(fn ($f, $i) => ['finger' => $f, 'template' => 'png:'.base64_encode("t$i"), 'quality' => 80])->all();
        $fingers[3] = null;
        $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/screening/fingerprints", [
            'fingers' => array_values(array_filter($fingers)),
            'exceptions' => [['finger' => config('bsguss.fingerprint.required_fingers')[3], 'reason' => 'injured', 'note' => 'Bandaged']],
        ])->assertOk()->assertJsonPath('status', 'enrolled_with_exception');
        $checks = collect($this->getJson("/api/v1/admin/secondary/pupils/{$pupil['id']}")->json('checks'))->pluck('status', 'type');
        $this->assertSame('pending', $checks['screening'], 'exception waits for a supervisor');
        $this->getJson('/api/v1/admin/secondary/screening?q=Bello')->assertOk()->assertJsonPath('0.screening', 'enrolled_with_exception')->assertJsonPath('0.screening_done', false);

        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/screening/approve-exceptions")->assertOk()->assertJsonPath('approved', 1);
        $this->postJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/approve")->assertOk()->assertJsonPath('pupil.status', 'approved');

        // Finance: a round with fees by level and an allowance. The round pays the school; the allowance goes to the guardian.
        $this->app['auth']->forgetGuards();
        $this->asStaff('finance@bsguss.local');
        $round = $this->postJson('/api/v1/admin/finance/rounds', ['level' => 'secondary', 'name' => 'First term fees', 'amount_mode' => 'by_category',
            'category_amounts' => ['junior' => 40000, 'senior' => 55000], 'allowance_amount' => 10000, 'pay_to' => 'school'])->assertCreated()->assertJsonPath('added', 1)->json('round');
        $pay = fn () => Payment::where('payment_round_id', $round['id'])->orderBy('purpose')->get(['payee', 'purpose', 'amount'])->map(fn ($p) => "{$p->purpose}:{$p->payee}:".(int) $p->amount)->all();
        $this->assertSame(['allowance:guardian:10000', 'award:school:55000'], $pay());
        $this->getJson('/api/v1/admin/finance/rounds?level=secondary')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/v1/admin/finance/rounds?level=tertiary')->assertOk()->assertJsonCount(0);

        // This student is set to be paid directly. Without an account of her own, it goes to her guardian; once she has one, to her.
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local');
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/pay-to", ['pay_to' => 'student'])->assertOk();
        $this->assertSame(['allowance:guardian:10000', 'award:guardian:55000'], $pay());
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/own-bank", ['bank_code' => '044', 'account_number' => '3333333333'])->assertOk()
            ->assertJsonPath('own_bank.name_check', 'matched');
        $this->assertSame(['allowance:self:10000', 'award:self:55000'], $pay());
        // Back to following the round (pay the school).
        $this->putJson("/api/v1/admin/secondary/pupils/{$pupil['id']}/pay-to", ['pay_to' => null])->assertOk();
        $this->assertSame(['allowance:guardian:10000', 'award:school:55000'], $pay());
        $this->app['auth']->forgetGuards();
        $this->asStaff('finance@bsguss.local');

        $ids = Payment::where('payment_round_id', $round['id'])->pluck('id')->all();
        $this->postJson("/api/v1/admin/finance/rounds/{$round['id']}/verify", ['payment_ids' => $ids, 'note' => 'School enrolment list and guardian ID checked'])
            ->assertOk()->assertJsonPath('verified', 2);
        $schedule = $this->postJson("/api/v1/admin/finance/rounds/{$round['id']}/schedule")->assertCreated()->json();
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$schedule['id']}/approve")->assertOk();
        $this->app['auth']->forgetGuards();
        $csv = $this->asStaff('finance@bsguss.local')->get("/api/v1/admin/finance/schedules/{$schedule['id']}/download")->assertOk()->getContent();
        $this->assertStringContainsString('1111111111', $csv);
        $this->assertStringContainsString('school fees: Bello Amina (SS1)', $csv);
        $this->assertStringContainsString('2222222222', $csv);
        $this->postJson("/api/v1/admin/finance/schedules/{$schedule['id']}/paid", ['bank_reference' => 'REMITA-1'])->assertOk();

        // Budget: finance asks for top-ups, the executive approves; only approved ones count. History is kept.
        $p = ScholarshipProgramme::active('secondary');
        $this->app['auth']->forgetGuards();
        $r = $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/budget/{$p->id}/topups", ['amount' => 4000000, 'reason' => 'Opening allocation', 'reference' => 'MEMO/01'])->assertOk()->json();
        $this->assertEquals(0, $r['budget']);
        $this->assertSame('opening', $r['topups'][0]['kind']);
        $first = $r['topups'][0]['id'];
        $this->postJson("/api/v1/admin/budget/topups/{$first}/approve")->assertForbidden(); // finance cannot approve
        $this->app['auth']->forgetGuards();
        $this->asStaff('executive@bsguss.local')->postJson("/api/v1/admin/budget/topups/{$first}/approve", ['note' => 'Approved'])->assertOk()->assertJsonPath('budget', 4000000);
        $this->postJson("/api/v1/admin/budget/topups/{$first}/approve")->assertUnprocessable(); // already decided
        $this->app['auth']->forgetGuards();
        $second = $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/budget/{$p->id}/topups", ['amount' => 1000000, 'reason' => 'Second term top-up'])->json('topups.0.id');
        $third = $this->postJson("/api/v1/admin/budget/{$p->id}/topups", ['amount' => 9000000, 'reason' => 'Typed wrongly'])->assertJsonPath('pending_topups', 10000000)->json('topups.0.id');
        $this->postJson("/api/v1/admin/budget/topups/{$third}/cancel")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->asStaff('executive@bsguss.local')->postJson("/api/v1/admin/budget/topups/{$second}/reject")->assertUnprocessable(); // a reason is needed
        // The super admin can approve, including their own request.
        $this->app['auth']->forgetGuards();
        $b = $this->asStaff('superadmin@bsguss.local')->postJson("/api/v1/admin/budget/topups/{$second}/approve")->assertOk()->json();
        $own = $this->postJson("/api/v1/admin/budget/{$p->id}/topups", ['amount' => 1, 'reason' => 'Own request test'])->json('topups.0.id');
        $this->assertTrue($this->getJson('/api/v1/admin/budget?level=secondary')->json('topups.0.can_decide'));
        $this->postJson("/api/v1/admin/budget/topups/{$own}/reject", ['note' => 'Test only'])->assertOk();
        $this->assertSame(['rejected', 'cancelled', 'approved', 'approved'], collect($this->getJson('/api/v1/admin/budget?level=secondary')->json('topups'))->pluck('status')->all());
        // Settings can no longer change the budget directly.
        $this->putJson("/api/v1/admin/settings/programmes/{$p->id}", ['name' => $p->name, 'code' => $p->code, 'year' => $p->year, 'session' => $p->session, 'budget' => 1])->assertOk();
        $this->assertEquals(5000000, $p->fresh()->budget);
        $this->assertEquals(5000000, $b['budget']);
        $this->assertEquals(65000, $b['disbursed']);
        $this->assertEquals(4935000, $b['remaining']);
        $this->assertEquals(55000, $b['by_payee']['school']);
        $this->assertEquals(1, $b['beneficiaries_paid']);
        $this->assertEquals(65000, collect($b['by_month'])->last()['amount']);
        $this->getJson('/api/v1/admin/budget?level=tertiary')->assertOk()->assertJsonPath('disbursed', 0);

        $this->getJson('/api/v1/admin/secondary/stats')->assertOk()->assertJsonPath('by_status.approved', 1);
        $this->assertSame('paid', Payment::where('payee', 'school')->value('status'));
        $this->assertSame(1, SecondaryPupil::count());
    }
}
