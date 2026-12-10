<?php

namespace Tests\Feature;

use App\Models\AcademicResult;
use App\Models\Application;
use App\Models\Institution;
use App\Models\Lga;
use App\Services\ApplicationService;
use App\Support\AbroadSettings;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ContinuingStudentsTest extends TestCase
{
    private function register(string $phone, string $type): string
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/register/start', ['phone' => $phone])->assertOk();
        $token = $this->postJson('/api/v1/auth/register', [
            'phone' => $phone, 'code' => self::OTP, 'surname' => 'Garba', 'first_name' => 'Amina', 'applicant_type' => $type,
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertCreated()->json('token');
        $this->withToken($token)->putJson('/api/v1/student/application/personal', [
            'surname' => 'Garba', 'first_name' => 'Amina', 'date_of_birth' => '2003-05-01', 'gender' => 'female',
            'nin' => '9876543'.substr($phone, -4), 'lga_id' => Lga::where('code', 'NIN')->value('id'), 'ward_name' => 'Ningi Ward', 'community' => 'Ningi',
            'residential_address' => 'No 9 Emir Road, Ningi',
            'guardian' => ['name' => 'Garba Musa', 'relationship' => 'father', 'phone' => '08069998871'],
        ])->assertOk();

        return $token;
    }

    private function upload(string $token, array $skip = []): array
    {
        $meta = [
            'BIRTH_CERT' => ['issuing_authority' => 'NPC', 'certificate_number' => 'NPC/BA/124', 'date_of_birth_on_certificate' => '2003-05-01'],
            'LGA_INDIGENE_LETTER' => ['issuing_lga_id' => Lga::where('code', 'NIN')->value('id'), 'reference_number' => 'NLG/IND/78', 'date_issued' => '2026-06-01'],
        ];
        $codes = [];
        foreach ($this->withToken($token)->getJson('/api/v1/student/application')->json('document_types') as $t) {
            $codes[] = $t['code'];
            if (! $t['required'] || in_array($t['code'], $skip, true)) {
                continue;
            }
            $file = $t['code'] === 'PASSPORT_PHOTO' ? UploadedFile::fake()->image('p.jpg', 400, 500) : UploadedFile::fake()->create($t['code'].'.pdf', 80, 'application/pdf');
            $this->withToken($token)->post('/api/v1/student/documents', ['document_type_id' => $t['id'], 'file' => $file, 'metadata' => $meta[$t['code']] ?? []], ['Accept' => 'application/json'])->assertOk();
        }

        return $codes;
    }

    public function test_existing_student_gives_result_and_is_paid_only_with_an_acceptable_cgpa(): void
    {
        $token = $this->register('08071230001', 'existing');
        $app = Application::latest('id')->first();
        $this->assertSame('existing', $app->applicant_type);
        // Already in school does not mean already on the scholarship: this student says they are.
        $this->withToken($token)->putJson('/api/v1/student/application/type', ['applicant_type' => 'existing', 'declared_scholar' => true])
            ->assertOk()->assertJsonPath('scholar.claim', 'declared')->assertJsonPath('scholar.continuing', false);

        $atbu = Institution::where('acronym', 'ATBU')->first();
        // Existing students give their school ID instead of JAMB details.
        $this->withToken($token)->putJson('/api/v1/student/application/admission', ['institution_id' => $atbu->id, 'course_name' => 'Computer Science', 'admission_session' => '2023/2024'])
            ->assertJsonValidationErrors('school_id_number');
        $course = \App\Models\Course::where('institution_id', $atbu->id)->where('name', 'Computer Science')->first();
        $this->withToken($token)->putJson('/api/v1/student/application/admission', ['institution_id' => $atbu->id, 'course_id' => $course->id, 'admission_session' => '2023/2024', 'school_id_number' => 'cs/23/1044', 'current_level' => '300'])->assertOk();

        $result = ['school_id_number' => 'CS/23/1044', 'current_level' => '300', 'result_session' => '2025/2026', 'cgpa' => 2.10, 'scale' => 5];
        $this->withToken($token)->postJson('/api/v1/student/application/result', $result)->assertJsonValidationErrors('document'); // upload it first
        $codes = $this->upload($token);
        $this->assertContains('CURRENT_RESULT', $codes);
        $this->assertContains('SCHOOL_ID_CARD', $codes);
        $this->assertNotContains('JAMB_RESULT', $codes);
        $this->assertNotContains('SSCE_RESULT', $codes);
        $missing = collect($this->withToken($token)->getJson('/api/v1/student/application')->json('application.missing'))->pluck('item')->all();
        $this->assertSame(['Current result (CGPA)'], $missing);
        $this->withToken($token)->postJson('/api/v1/student/application/result', ['cgpa' => 6] + $result)->assertJsonValidationErrors('cgpa');
        $show = $this->withToken($token)->postJson('/api/v1/student/application/result', $result)->assertOk()->json();
        $this->assertSame([], $show['application']['missing']);
        $this->assertSame('submitted', $show['result']['current']['status']);
        $this->assertEquals(2.4, $show['result']['minimum']);

        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();
        $app->refresh();
        $this->assertEqualsCanonicalizing(['identity', 'indigene', 'admission', 'biometrics', 'bank', 'result'], $app->checks()->pluck('type')->all());

        // The result check only passes once the CGPA is confirmed.
        $this->asStaff('verifier@bsguss.local')->putJson("/api/v1/admin/cases/{$app->id}/checks/result", ['status' => 'verified'])->assertUnprocessable();
        $res = AcademicResult::where('student_id', $app->student_id)->firstOrFail();
        $this->getJson('/api/v1/admin/results')->assertOk()->assertJsonPath('counts.submitted', 1);
        $this->postJson("/api/v1/admin/results/{$res->id}/verify", ['cgpa' => 2.10, 'scale' => 5])->assertOk()->assertJson(['standing' => 'below_minimum', 'minimum' => 2.4]);
        $this->assertSame('verified', $app->checks()->where('type', 'result')->value('status'));
        $svc = app(ApplicationService::class);
        foreach (['identity', 'indigene', 'admission', 'biometrics', 'bank'] as $type) {
            $svc->setCheckSystem($app->fresh(), $type, 'verified', null);
        }
        // Below the minimum and not yet confirmed as a scholar: ineligible like any first-time applicant.
        $this->assertSame('ineligible', $app->fresh()->status);
        $this->assertStringContainsString('below the minimum', json_encode($app->fresh()->eligibility_result));
        $this->postJson("/api/v1/admin/cases/{$app->id}/scholar-claim", ['decision' => 'confirmed'])->assertOk()->assertJson(['continuing' => true, 'reason' => 'Confirmed by an officer']);
        $this->assertSame('eligible', $app->fresh()->status, json_encode($app->fresh()->eligibility_result));

        // A supervisor accepting the case (approved) still leaves it ready to confirm, not stuck "being checked".
        $svc->accept($app->fresh(), \App\Models\User::where('email', 'supervisor@bsguss.local')->firstOrFail());
        $this->assertSame('approved', $app->fresh()->status);

        // Not ranked with new applicants: confirmed separately.
        $this->app['auth']->forgetGuards();
        $sel = $this->asStaff('executive@bsguss.local')->getJson('/api/v1/admin/selection')->assertOk()->json();
        $this->assertNotContains($app->id, collect($sel['rows'])->pluck('application_id')->all());
        $this->assertSame(1, $sel['continuing']['counts']['waiting']);
        $this->assertSame(0, $sel['continuing']['counts']['in_review']);
        // Nobody to rank: confirming the selection says so instead of "0 selected".
        if (collect($sel['rows'])->whereIn('outcome', ['selected', 'reserve'])->isEmpty()) {
            $this->app['auth']->forgetGuards();
            $this->asStaff('supervisor@bsguss.local')->postJson('/api/v1/admin/selection/confirm')->assertUnprocessable()->assertJsonValidationErrors('selection');
            $this->app['auth']->forgetGuards();
            $this->asStaff('executive@bsguss.local');
        }
        $this->postJson('/api/v1/admin/selection/continuing', ['application_ids' => [$app->id]])->assertOk()->assertJson(['awarded' => 1]);
        $this->assertSame('awarded', $app->fresh()->status);

        // Below the minimum: held from the payment round until a supervisor decides.
        $this->app['auth']->forgetGuards();
        $round = $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/finance/rounds', ['name' => 'Continuing instalment', 'amount_mode' => 'flat', 'flat_amount' => 50000])
            ->assertCreated()->assertJson(['added' => 0, 'below_minimum' => 1])->json('round');
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->postJson("/api/v1/admin/results/{$res->id}/decide", ['decision' => 'continue', 'note' => 'x'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/results/{$res->id}/decide", ['decision' => 'continue', 'note' => 'On probation for one session'])
            ->assertOk()->assertJson(['standing' => 'continue']);
        $this->app['auth']->forgetGuards();
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/rounds/{$round['id']}/add-students")->assertOk()->assertJson(['added' => 1, 'below_minimum' => 0]);
    }

    public function test_universities_abroad_follow_the_setting(): void
    {
        $approved = Institution::create(['name' => 'University of Leeds', 'type' => 'foreign', 'category' => 'university', 'country' => 'United Kingdom', 'country_code' => 'GB', 'approved' => true]);
        $other = Institution::create(['name' => 'University of Ghana', 'type' => 'foreign', 'category' => 'university', 'country' => 'Ghana', 'country_code' => 'GH', 'approved' => false]);

        $this->assertSame('approved', AbroadSettings::mode());
        $this->assertSame(['University of Leeds'], collect($this->getJson('/api/v1/institutions?abroad=1&q=University')->json())->pluck('name')->all());
        $this->assertNotContains('University of Leeds', collect($this->getJson('/api/v1/institutions?q=Leeds')->json())->pluck('name')->all()); // not in the Nigerian list

        $token = $this->register('08071230002', 'new');
        $this->withToken($token)->putJson('/api/v1/student/application/admission', ['institution_id' => $other->id, 'course_name' => 'Economics', 'admission_session' => '2026/2027'])
            ->assertJsonValidationErrors('institution_id');
        $this->withToken($token)->putJson('/api/v1/student/application/admission', ['institution_id' => $approved->id, 'course_name' => 'Economics', 'admission_session' => '2026/2027', 'acceptance_status' => 'accepted'])->assertOk();
        $show = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        $codes = collect($show['document_types'])->pluck('code');
        $this->assertNotContains('JAMB_RESULT', $codes);
        $this->assertContains('SSCE_RESULT', $codes);
        $this->assertNotContains('JAMB details', collect($show['application']['missing'])->pluck('item'));

        // Any university: the whole list, by search; off: none.
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/abroad', ['mode' => 'any'])->assertOk()->assertJson(['mode' => 'any', 'approved_count' => 1]);
        $this->assertCount(2, $this->getJson('/api/v1/institutions?abroad=1&q=University')->json());
        $this->assertSame([], $this->getJson('/api/v1/institutions?abroad=1')->json()); // too many to list without a search
        $this->assertCount(2, $this->getJson('/api/v1/institutions/abroad/countries')->json('countries'));
        $this->putJson('/api/v1/admin/settings/abroad', ['mode' => 'off'])->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/institutions?abroad=1&q=University')->json());
        $this->putJson('/api/v1/admin/settings/abroad', ['mode' => 'approved'])->assertOk();
        $this->postJson('/api/v1/admin/settings/abroad-institutions/approve', ['ids' => [$other->id], 'approved' => true])->assertOk()->assertJson(['approved_count' => 2]);
    }

    public function test_cgpa_minimums_are_configurable_per_kind_and_compared_in_proportion(): void
    {
        $min = ['university' => ['min' => 2.4, 'scale' => 5], 'polytechnic' => ['min' => 2.5, 'scale' => 4], 'college_of_education' => ['min' => 3.0, 'scale' => 5], 'abroad' => ['min' => 3.0, 'scale' => 4]];
        $this->asStaff('supervisor@bsguss.local')->putJson('/api/v1/admin/settings/academic-standing', ['required' => true, 'minimums' => $min])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/academic-standing', ['required' => true, 'minimums' => ['university' => ['min' => 6, 'scale' => 5]] + $min])
            ->assertJsonValidationErrors('minimums.university.min');
        $this->putJson('/api/v1/admin/settings/academic-standing', ['required' => true, 'minimums' => $min])->assertOk()->assertJsonPath('minimums.college_of_education.min', 3);
        $coe = Institution::where('category', 'college_of_education')->whereNull('country')->first();
        $this->assertEquals(3.0, \App\Support\AcademicStanding::minimumOn($coe, 5));
        $this->assertEquals(2.4, \App\Support\AcademicStanding::minimumOn($coe, 4)); // same standing on a 4.0 scale
        $this->assertTrue(\App\Support\AcademicStanding::meets($coe, 2.4, 4));
        $this->assertFalse(\App\Support\AcademicStanding::meets($coe, 2.9, 5));
    }

    public function test_secondary_module_is_off_by_default(): void
    {
        $this->asStaff('superadmin@bsguss.local')->getJson('/api/v1/admin/secondary/stats')->assertNotFound();
        $this->getJson('/api/v1/admin/auth/me')->assertJsonPath('modules.secondary', false);
        $this->postJson('/api/v1/admin/finance/rounds', ['name' => 'x', 'amount_mode' => 'flat', 'flat_amount' => 1, 'level' => 'secondary'])->assertJsonValidationErrors('level');
        $this->putJson('/api/v1/admin/settings/modules', ['secondary' => true])->assertOk()->assertJson(['secondary' => true]);
        $this->getJson('/api/v1/admin/secondary/stats')->assertOk();
    }

    /** A student already in school, applying for the first time, through to a verified CGPA (eligible). */
    private function inSchoolApplicant(string $phone, float $cgpa): Application
    {
        $token = $this->register($phone, 'existing');
        $app = Application::latest('id')->first();
        $atbu = Institution::where('acronym', 'ATBU')->first();
        $course = \App\Models\Course::where('institution_id', $atbu->id)->where('name', 'Computer Science')->first();
        $this->withToken($token)->putJson('/api/v1/student/application/admission', ['institution_id' => $atbu->id, 'course_id' => $course->id, 'admission_session' => '2024/2025', 'school_id_number' => 'CS/24/'.substr($phone, -4), 'current_level' => '200'])->assertOk();
        $this->upload($token);
        $this->withToken($token)->postJson('/api/v1/student/application/result', ['school_id_number' => 'CS/24/'.substr($phone, -4), 'current_level' => '200', 'result_session' => '2025/2026', 'cgpa' => $cgpa, 'scale' => 5])->assertOk();
        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();
        $res = AcademicResult::where('student_id', $app->student_id)->firstOrFail();
        app(\App\Services\AcademicResultService::class)->verify($res, $cgpa, 5, \App\Models\User::where('email', 'verifier@bsguss.local')->first());
        $svc = app(ApplicationService::class);
        foreach (['identity', 'indigene', 'admission', 'biometrics', 'bank'] as $type) {
            $svc->setCheckSystem($app->fresh(), $type, 'verified', null);
        }
        $this->assertSame('eligible', $app->fresh()->status, json_encode($app->fresh()->eligibility_result));

        return $app->fresh();
    }

    public function test_students_already_in_school_compete_on_cgpa_shared_or_with_their_own_places(): void
    {
        $strong = $this->inSchoolApplicant('08071230011', 4.80);
        $weak = $this->inSchoolApplicant('08071230012', 2.60);

        $sel = $this->asStaff('executive@bsguss.local')->getJson('/api/v1/admin/selection')->assertOk()->json();
        $rows = collect($sel['rows'])->keyBy('application_id');
        $this->assertSame('in_school', $rows[$strong->id]['group']);
        $this->assertSame('cgpa', $rows[$strong->id]['basis']);
        $this->assertEquals(96.0, $rows[$strong->id]['score']); // 4.80 of 5.0 = 96% of the 100 points
        $this->assertEquals(52.0, $rows[$weak->id]['score']);
        $this->assertSame([], $sel['continuing']['rows']); // not scholars: they compete
        $this->assertSame('shared', $sel['summary']['in_school_mode']);

        // Separate places: one place for students already in school, the rest for fresh students.
        $this->app['auth']->forgetGuards();
        $rules = $this->asStaff('superadmin@bsguss.local')->getJson('/api/v1/admin/selection/rules')->json('rules');
        $rules['lga_quota'] = 'none';
        $rules['in_school'] = ['mode' => 'separate', 'places' => 1];
        $this->putJson('/api/v1/admin/selection/rules', $rules)->assertOk()->assertJsonPath('in_school.mode', 'separate');
        $sel = $this->getJson('/api/v1/admin/selection')->assertOk()->json();
        $rows = collect($sel['rows'])->keyBy('application_id');
        $this->assertSame('selected', $rows[$strong->id]['outcome']);
        $this->assertSame('reserve', $rows[$weak->id]['outcome']);
        $this->assertSame(1, $sel['summary']['groups']['in_school']['places']);
        $rules['in_school']['places'] = 100000;
        $this->putJson('/api/v1/admin/selection/rules', $rules)->assertJsonValidationErrors('in_school.places');
    }

    public function test_how_continuing_scholars_are_recognised_can_be_switched(): void
    {
        $app = $this->inSchoolApplicant('08071230021', 3.10);
        $app->student->update(['source' => \App\Models\Student::SOURCE_LEGACY]); // on the register of scholars
        $this->assertTrue(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/continuing-scholars', ['automatic' => false, 'self_declared' => true])->assertOk();
        $this->assertFalse(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $app->update(['scholar_claim' => 'confirmed']);
        $this->assertTrue(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $this->putJson('/api/v1/admin/settings/continuing-scholars', ['automatic' => false, 'self_declared' => false])->assertOk();
        $this->assertFalse(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $this->postJson("/api/v1/admin/cases/{$app->id}/scholar-claim", ['decision' => 'confirmed'])->assertStatus(422);
    }

    public function test_board_can_make_continuing_scholars_compete_for_places(): void
    {
        $app = $this->inSchoolApplicant('08071230031', 3.40);
        $app->student->update(['source' => \App\Models\Student::SOURCE_LEGACY]); // on the register of scholars
        $this->assertTrue(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $sel = $this->asStaff('superadmin@bsguss.local')->getJson('/api/v1/admin/selection')->assertOk()->json();
        $this->assertNotContains($app->id, collect($sel['rows'])->pluck('application_id')->all());
        $this->assertFalse($sel['continuing']['everyone_competes']);

        // Compete: the scholar is ranked on CGPA with new applicants and cannot be confirmed separately.
        $this->putJson('/api/v1/admin/settings/continuing-scholars', ['automatic' => true, 'self_declared' => true, 'compete' => true])
            ->assertOk()->assertJson(['compete' => true, 'automatic' => true, 'self_declared' => true]);
        $this->assertFalse(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
        $sel = $this->getJson('/api/v1/admin/selection')->assertOk()->json();
        $this->assertTrue($sel['continuing']['everyone_competes']);
        $this->assertContains($app->id, collect($sel['rows'])->pluck('application_id')->all());
        $this->assertSame(0, $sel['continuing']['counts']['waiting']);
        $this->postJson('/api/v1/admin/selection/continuing', ['application_ids' => [$app->id]])->assertUnprocessable();
        $this->postJson("/api/v1/admin/cases/{$app->id}/scholar-claim", ['decision' => 'confirmed'])->assertStatus(422);
        // The older settings form (no "compete") keeps it as it is.
        $this->putJson('/api/v1/admin/settings/continuing-scholars', ['automatic' => true, 'self_declared' => true])->assertOk()->assertJson(['compete' => true]);

        // Back off: confirmed separately again.
        $this->putJson('/api/v1/admin/settings/continuing-scholars', ['automatic' => true, 'self_declared' => true, 'compete' => false])->assertOk();
        $this->assertTrue(\App\Support\ContinuingScholars::isContinuing($app->fresh()));
    }
}
