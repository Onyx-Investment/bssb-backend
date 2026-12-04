<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Course;
use App\Models\DocumentType;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Student;
use App\Models\VerificationCentre;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ApplicationJourneyTest extends TestCase
{
    private function registerStudent(string $phone = '08061234567', string $dob = '2009-02-10'): string
    {
        $this->postJson('/api/v1/auth/register/start', ['phone' => $phone])->assertOk();
        $token = $this->postJson('/api/v1/auth/register', [
            'phone' => $phone, 'code' => self::OTP, 'surname' => 'Abdullahi', 'first_name' => 'Hauwa',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertCreated()->json('token');

        $lga = Lga::where('code', 'NIN')->value('id');
        $this->withToken($token)->putJson('/api/v1/student/application/personal', [
            'surname' => 'Abdullahi', 'first_name' => 'Hauwa', 'date_of_birth' => $dob, 'gender' => 'female',
            'nin' => '12345678901', 'lga_id' => $lga, 'ward_name' => 'Ningi Ward', 'community' => 'Ningi',
            'residential_address' => 'No 4 Emir Road, Ningi',
            'guardian' => ['name' => 'Abdullahi Musa', 'relationship' => 'father', 'phone' => '08069998877'],
        ])->assertOk();

        $this->withToken($token)->putJson('/api/v1/student/application/academic', [
            'jamb' => ['reg_no' => '20265550001AB', 'exam_year' => 2026, 'score' => 268, 'first_choice_institution_id' => \App\Models\Institution::where('acronym', 'ATBU')->value('id'), 'first_choice_course' => 'Computer Science'],
            'ssce' => [[
                'exam_body' => 'WAEC', 'exam_year' => 2026, 'exam_number' => '4102223334', 'exam_type' => 'internal',
                'subjects' => [
                    ['subject' => 'English Language', 'grade' => 'B3'], ['subject' => 'Mathematics', 'grade' => 'C4'],
                    ['subject' => 'Biology', 'grade' => 'B2'], ['subject' => 'Chemistry', 'grade' => 'C5'],
                    ['subject' => 'Physics', 'grade' => 'C6'], ['subject' => 'Hausa', 'grade' => 'A1'],
                ],
            ]],
        ])->assertOk();

        $inst = Institution::where('acronym', 'ATBU')->first();
        $course = Course::where('institution_id', $inst->id)->where('name', 'Computer Science')->first();
        $this->withToken($token)->putJson('/api/v1/student/application/admission', [
            'institution_id' => $inst->id, 'course_id' => $course->id, 'admission_session' => '2026/2027',
            'admission_type' => 'UTME', 'acceptance_status' => 'accepted',
        ])->assertOk();

        return $token;
    }

    private function uploadAll(string $token): void
    {
        $meta = [
            'BIRTH_CERT' => ['issuing_authority' => 'NPC', 'certificate_number' => 'NPC/BA/123', 'date_of_birth_on_certificate' => '2009-02-10'],
            'LGA_INDIGENE_LETTER' => ['issuing_lga_id' => Lga::where('code', 'NIN')->value('id'), 'reference_number' => 'NLG/IND/77', 'date_issued' => '2026-06-01'],
        ];
        $show = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        foreach ($show['document_types'] as $t) {
            if (! $t['required']) {
                continue;
            }
            $file = $t['code'] === 'PASSPORT_PHOTO' ? UploadedFile::fake()->image('passport.jpg', 400, 500) : UploadedFile::fake()->create($t['code'].'.pdf', 120, 'application/pdf');
            $this->withToken($token)->post('/api/v1/student/documents', [
                'document_type_id' => $t['id'], 'file' => $file, 'metadata' => $meta[$t['code']] ?? [],
            ], ['Accept' => 'application/json'])->assertOk();
        }
    }

    private function livePhoto(string $token): void
    {
        // Optional liveness challenge (FACE_LIVENESS=true); off by default, when the webcam photo is taken at screening.
        config(['bsguss.face.liveness' => true]);
        $session = $this->withToken($token)->postJson('/api/v1/student/face/session')->assertOk()->json();
        $this->assertCount(2, $session['challenge']);
        // Failing the challenge is rejected
        $this->withToken($token)->postJson('/api/v1/student/face/capture', [
            'token' => $session['token'], 'image' => $this->jpeg(), 'frames' => [$this->jpeg(2)], 'signals' => ['completed' => [], 'faces' => 1],
        ])->assertUnprocessable();
        $session = $this->withToken($token)->postJson('/api/v1/student/face/session')->json();
        $this->withToken($token)->postJson('/api/v1/student/face/capture', [
            'token' => $session['token'], 'image' => $this->jpeg(), 'frames' => [$this->jpeg(2), $this->jpeg(3)],
            'signals' => ['completed' => $session['challenge'], 'faces' => 1],
        ])->assertOk()->assertJsonPath('liveness_passed', true);
    }

    public function test_new_applicant_to_eligible_with_biometrics(): void
    {
        \App\Support\ConsentSettings::save(true);
        $token = $this->registerStudent();
        $this->uploadAll($token);
        $this->livePhoto($token);

        $show = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        $this->assertTrue($show['consent_required'], 'Under 18, so guardian consent is required');
        $this->assertContains('Guardian consent', array_column($show['application']['missing'], 'item'));
        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])
            ->assertUnprocessable();

        $this->withToken($token)->postJson('/api/v1/student/application/consent', ['guardian_name' => 'Abdullahi Musa', 'relationship' => 'father', 'phone' => '08069998877'])->assertOk();
        $this->withToken($token)->postJson('/api/v1/student/application/consent/verify', ['code' => self::OTP])->assertOk();

        $res = $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();
        $this->assertSame('under_verification', $res->json('application.status'));
        $this->assertMatchesRegularExpression('#^BSSB/2027/\d{6}$#', $res->json('application.reference'));
        $this->withToken($token)->putJson('/api/v1/student/application/personal', [])->assertUnprocessable();

        // Book a biometric appointment
        $centre = VerificationCentre::first();
        $date = now()->addWeekday()->toDateString();
        $book = fn (array $b) => $this->withToken($token)->postJson('/api/v1/student/appointments', $b + ['verification_centre_id' => $centre->id, 'appointment_date' => $date]);
        $book(['slot' => '09:00-10:00'])->assertUnprocessable(); // nothing published yet
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/screening-days', [
            'date' => $date, 'times' => [['start' => '09:00', 'end' => '10:00', 'capacity' => 1], ['start' => '10:00', 'end' => '11:00', 'capacity' => 5]],
        ])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertSame([1, 5], array_column($this->getJson("/api/v1/centres/{$centre->id}/slots")->json('0.slots'), 'remaining'));
        $book(['slot' => '11:00-12:00'])->assertUnprocessable(); // not one of the published times
        $appt = $book(['slot' => '09:00-10:00'])->assertCreated()->json();
        $this->assertSame(0, $this->getJson("/api/v1/centres/{$centre->id}/slots")->json('0.slots.0.remaining'));
        // The booked time cannot be removed from the calendar while the student holds it.
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/screening-days', [
            'date' => $date, 'times' => [['start' => '10:00', 'end' => '11:00', 'capacity' => 5]],
        ])->assertUnprocessable();
        $this->app['auth']->forgetGuards();

        // Booked: no rebooking; the student asks for a change of date/time or of centre instead.
        $book(['slot' => '10:00-11:00'])->assertUnprocessable();
        $change = fn (array $b) => $this->withToken($token)->postJson('/api/v1/student/appointments/change', $b + ['appointment_date' => $date, 'reason' => 'I have an exam that morning']);
        $change(['type' => 'date', 'slot' => '09:00-10:00'])->assertUnprocessable(); // same as now
        $req = $change(['type' => 'date', 'slot' => '10:00-11:00'])->assertCreated()->json();
        $change(['type' => 'date', 'slot' => '10:00-11:00'])->assertUnprocessable(); // one request at a time
        $this->assertSame('pending', $this->withToken($token)->getJson('/api/v1/student/application')->json('appointment_change.status'));
        $this->asStaff('verifier@bsguss.local')->getJson('/api/v1/admin/screening-changes')->assertForbidden();
        $list = $this->asStaff('superadmin@bsguss.local')->getJson('/api/v1/admin/screening-changes')->assertOk();
        $this->assertSame(5, $list->json('requests.0.places_left'));
        $this->postJson("/api/v1/admin/screening-changes/{$req['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson("/api/v1/admin/screening-changes/{$req['id']}/reject", ['note' => 'too late'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->assertSame('10:00-11:00', $this->withToken($token)->getJson('/api/v1/student/slip')->json('appointment.slot'));

        $other = VerificationCentre::where('id', '!=', $centre->id)->first();
        $req2 = $change(['type' => 'centre', 'verification_centre_id' => $other->id, 'slot' => '10:00-11:00'])->assertCreated()->json();
        $this->asStaff('superadmin@bsguss.local')->postJson("/api/v1/admin/screening-changes/{$req2['id']}/reject")->assertUnprocessable(); // note required
        $this->postJson("/api/v1/admin/screening-changes/{$req2['id']}/reject", ['note' => 'That centre is full for your LGA'])->assertOk();
        $this->app['auth']->forgetGuards();
        $slip = $this->withToken($token)->getJson('/api/v1/student/slip')->json();
        $this->assertSame($centre->name, $slip['appointment']['centre']);
        $this->assertNotNull($slip['photo_url'], 'The passport photograph is on the slip');
        $this->assertStringContainsString('/files/passport/', $slip['photo_url']);
        $this->withToken($token)->getJson('/api/v1/student/slip')->assertOk()->assertJsonPath('appointment.qr_token', $appt['qr_token']);

        $app = Application::first();
        $this->assertNotNull($app->assigned_officer_id, 'Auto-assigned to the LGA verification officer');

        // Verification officer works the case
        $this->app['auth']->forgetGuards();
        $case = $this->asStaff('verifier@bsguss.local')->getJson("/api/v1/admin/cases/{$app->id}")->assertOk()->json();
        $letter = collect($case['documents'])->firstWhere('type_code', 'LGA_INDIGENE_LETTER');
        $this->assertNotContains('No chairman on the register for this LGA on the issue date', $letter['indigene']['flags'], 'Letters are valid whoever is chairman now');
        $this->assertNotEmpty($letter['url']);

        foreach (['identity', 'indigene', 'jamb', 'ssce'] as $type) {
            $this->putJson("/api/v1/admin/cases/{$app->id}/checks/{$type}", ['status' => 'verified'])->assertOk();
        }

        // Bank account: cannot be verified before there is one. The student adds it after submitting; Paystack confirms the name.
        $this->putJson("/api/v1/admin/cases/{$app->id}/checks/bank", ['status' => 'verified'])->assertUnprocessable();
        config(['services.paystack.secret' => 'sk_test_x']);
        $st = $app->student;
        \Illuminate\Support\Facades\Http::fake([
            '*/bank/resolve?account_number=0000000000*' => \Illuminate\Support\Facades\Http::response(['status' => false, 'message' => 'Could not resolve account name'], 422),
            // A parent's account: only the surname matches.
            '*/bank/resolve?account_number=1234567890*' => \Illuminate\Support\Facades\Http::response(['status' => true, 'data' => ['account_name' => strtoupper("ABDULLAHI {$st->surname}"), 'account_number' => '1234567890']]),
            '*/bank/resolve*' => \Illuminate\Support\Facades\Http::response(['status' => true, 'data' => ['account_name' => strtoupper("{$st->first_name} {$st->surname}"), 'account_number' => '0690000031']]),
            '*/bank*' => \Illuminate\Support\Facades\Http::response(['status' => true, 'data' => [['name' => 'Access Bank', 'code' => '044', 'active' => true]], 'meta' => ['next' => null]]),
        ]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->putJson('/api/v1/student/application/bank', ['bank_code' => '044', 'account_number' => '0000000000'])->assertUnprocessable(); // bank does not know it

        // By default an account in another name is saved, with a warning, for the officer to decide.
        $this->withToken($token)->putJson('/api/v1/student/application/bank', ['bank_code' => '044', 'account_number' => '1234567890'])->assertOk()
            ->assertJsonPath('bank.name_check', 'partial')->assertJson(['bank_warning' => true]);

        // Only the super admin can require accounts in the student's own name.
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->putJson('/api/v1/admin/settings/bank-accounts', ['allow_name_mismatch' => false])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/bank-accounts', ['allow_name_mismatch' => false])->assertOk()->assertJson(['allow_name_mismatch' => false]);
        $this->getJson('/api/v1/admin/settings/integrations')->assertJsonPath('bank_accounts.allow_name_mismatch', false);

        // Looking it up as they type already says so, before they press Save.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/student/application/bank/lookup', ['bank_code' => '044', 'account_number' => '1234567890'])->assertOk()
            ->assertJson(['name_check' => 'partial', 'allowed' => false])->assertJsonPath('account_name', strtoupper("ABDULLAHI {$st->surname}"));
        $this->withToken($token)->postJson('/api/v1/student/application/bank/lookup', ['bank_code' => '044', 'account_number' => '0690000031'])->assertOk()
            ->assertJson(['name_check' => 'matched', 'allowed' => true]);
        $this->withToken($token)->postJson('/api/v1/student/application/bank/lookup', ['bank_code' => '044', 'account_number' => '0000000000'])->assertUnprocessable()->assertJsonValidationErrors('account_number');
        // Staff looking up the same account for the student may still save it.
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->postJson('/api/v1/admin/banks/lookup', ['bank_code' => '044', 'account_number' => '1234567890', 'owner' => 'student', 'owner_id' => $st->id])->assertOk()
            ->assertJson(['name_check' => 'partial', 'allowed' => true]);

        // Now the student cannot save it ...
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->putJson('/api/v1/student/application/bank', ['bank_code' => '044', 'account_number' => '1234567890'])
            ->assertUnprocessable()->assertJsonValidationErrors('account_number');
        // ... but the verification officer, with the student in front of them, still can (flagged).
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->putJson("/api/v1/admin/cases/{$app->id}/bank", ['bank_code' => '044', 'account_number' => '1234567890'])->assertOk();
        $this->assertSame('partial', $st->fresh()->bankAccount->name_check);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->putJson('/api/v1/student/application/bank', ['bank_code' => '044', 'account_number' => '0690000031'])->assertOk()
            ->assertJsonPath('bank.name_check', 'matched')->assertJsonPath('bank.account_masked', '******0031');
        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->getJson("/api/v1/admin/cases/{$app->id}")->assertJsonPath('bank.name_check', 'matched');
        $this->putJson("/api/v1/admin/cases/{$app->id}/checks/bank", ['status' => 'verified'])->assertOk();
        $this->putJson("/api/v1/admin/cases/{$app->id}/checks/admission", ['status' => 'needs_correction'])->assertUnprocessable(); // reason required
        $this->putJson("/api/v1/admin/cases/{$app->id}/checks/admission", ['status' => 'needs_correction', 'reason' => 'Admission letter is blurred'])->assertOk();
        $this->assertSame('needs_correction', $app->fresh()->status);

        // Student re-uploads and resubmits
        $this->app['auth']->forgetGuards();
        $admType = DocumentType::where('code', 'ADMISSION_LETTER')->first();
        $this->withToken($token)->post('/api/v1/student/documents', ['document_type_id' => $admType->id, 'file' => UploadedFile::fake()->create('adm.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();
        $this->assertSame('under_verification', $app->fresh()->status);

        $this->app['auth']->forgetGuards();
        $this->asStaff('verifier@bsguss.local')->putJson("/api/v1/admin/cases/{$app->id}/checks/admission", ['status' => 'verified'])->assertOk();
        $this->assertSame('under_verification', $app->fresh()->status, 'Biometrics still pending');

        // Centre desk: check in, centre photo, fingerprints
        $this->app['auth']->forgetGuards();
        $this->travelTo(now()->parse($date)->setTime(9, 0));
        $this->asStaff('biometrics@bsguss.local');
        $desk = $this->postJson('/api/v1/admin/centre/check-in', ['qr_token' => $appt['qr_token']])->assertOk()->json();
        $sid = $desk['profile']['id'];
        $this->postJson("/api/v1/admin/centre/students/{$sid}/fingerprints", ['fingers' => []])->assertUnprocessable();

        $fs = $this->postJson("/api/v1/admin/centre/students/{$sid}/face/session")->json();
        $this->postJson("/api/v1/admin/centre/students/{$sid}/face/capture", ['token' => $fs['token'], 'image' => $this->jpeg(5), 'signals' => ['completed' => $fs['challenge'], 'faces' => 1]])->assertOk();

        $tpl = base64_encode(random_bytes(400));
        $fingers = collect(['L_THUMB', 'R_THUMB', 'L_INDEX'])->map(fn ($f) => ['finger' => $f, 'template' => $tpl, 'quality' => 80, 'scanner_model' => 'Mock'])->all();
        $this->postJson("/api/v1/admin/centre/students/{$sid}/fingerprints", ['fingers' => $fingers])->assertUnprocessable(); // R_INDEX missing
        $low = array_merge($fingers, [['finger' => 'R_INDEX', 'template' => $tpl, 'quality' => 20]]);
        $this->postJson("/api/v1/admin/centre/students/{$sid}/fingerprints", ['fingers' => $low])->assertUnprocessable(); // quality too low

        $fingers[0]['template_2'] = $tpl.'2'; // the second scan of the left thumb
        $enrol = $this->postJson("/api/v1/admin/centre/students/{$sid}/fingerprints", [
            'appointment_id' => $appt['id'], 'fingers' => $fingers, 'exceptions' => [['finger' => 'R_INDEX', 'reason' => 'injured', 'note' => 'Bandaged']],
        ])->assertOk()->json();
        $this->assertSame('enrolled_with_exception', $enrol['status']);
        $thumb = \App\Models\FingerprintTemplate::where('finger', 'L_THUMB')->latest('id')->first();
        $this->assertSame($tpl.'2', $thumb->template_2);
        $this->assertStringNotContainsString($tpl, (string) \Illuminate\Support\Facades\DB::table('fingerprint_templates')->where('id', $thumb->id)->value('template_2'), 'stored encrypted');
        $this->assertSame('pending', $app->checks()->where('type', 'biometrics')->value('status'), 'Exception needs supervisor approval');

        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/centre/students/{$sid}/exceptions/approve-all")->assertOk()->assertJson(['approved' => 1]);

        $app->refresh();
        $this->assertSame('eligible', $app->status, json_encode($app->eligibility_result));
        $this->assertTrue($app->eligibility_result['passed']);
        $this->assertSame('verified', Student::find($sid)->record_status);

        // The supervisor accepts the application once every check is verified.
        $case = $this->getJson("/api/v1/admin/cases/{$app->id}")->assertOk();
        $this->assertSame([], $case->json('application.accept_blockers'));
        $this->postJson("/api/v1/admin/cases/{$app->id}/accept")->assertOk();
        $this->assertSame('approved', $app->fresh()->status);

        // Rankings include the candidate, with a score out of 100.
        $rank = $this->getJson('/api/v1/admin/rankings?scope=verified')->assertOk();
        $this->assertGreaterThan(0, $rank->json('rows.0.score'));

        // A change raised by an officer needs a different administrator to approve it.
        $corr = $this->postJson("/api/v1/admin/students/{$sid}/corrections", ['field' => 'other_names', 'new_value' => 'Zainab', 'reason' => 'Seen on birth certificate'])->assertCreated()->json();
        $this->putJson("/api/v1/admin/corrections/{$corr['id']}", ['decision' => 'approve'])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson("/api/v1/admin/corrections/{$corr['id']}", ['decision' => 'approve'])->assertOk();
        $this->assertSame('ZAINAB', Student::find($sid)->other_names);

        // Templates are encrypted at rest
        $raw = \DB::table('fingerprint_templates')->value('template');
        $this->assertNotSame($tpl, $raw);

        // Dashboard reflects it
        $this->getJson('/api/v1/admin/dashboard')->assertOk()->assertJsonPath('funnel.5.count', 1);
    }

    public function test_guardian_consent_is_off_by_default(): void
    {
        $token = $this->registerStudent(); // under 18
        $show = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        $this->assertFalse($show['consent_required']);
        $this->assertNotContains('GUARDIAN_CONSENT_FORM', array_column($show['document_types'], 'code'));
        $this->assertFalse($this->getJson('/api/v1/programme')->json('guardian_consent'));

        $this->uploadAll($token);
        $this->livePhoto($token);
        $show = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        $this->assertSame([], $show['application']['missing']);
        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();

        // Switched on: the form and the consent step come back for under-18s.
        \App\Support\ConsentSettings::save(true);
        $other = $this->withToken($token)->getJson('/api/v1/student/application')->json();
        $this->assertTrue($other['consent_required']);
        $this->assertContains('GUARDIAN_CONSENT_FORM', array_column($other['document_types'], 'code'));
    }

    public function test_document_reviews_and_checks_are_linked(): void
    {
        $token = $this->registerStudent();
        $this->uploadAll($token);
        $this->withToken($token)->postJson('/api/v1/student/application/consent', ['guardian_name' => 'Abdullahi Musa', 'relationship' => 'father', 'phone' => '08069998877'])->assertOk();
        $this->withToken($token)->postJson('/api/v1/student/application/consent/verify', ['code' => self::OTP])->assertOk();
        $this->withToken($token)->postJson('/api/v1/student/application/submit', ['confirm_accurate' => true, 'accept_terms' => true, 'consent_biometrics' => true])->assertOk();
        $app = Application::first();

        $this->app['auth']->forgetGuards();
        $case = $this->asStaff('verifier@bsguss.local')->getJson("/api/v1/admin/cases/{$app->id}")->assertOk()->json();
        $identity = collect($case['checks'])->firstWhere('type', 'identity');
        $this->assertTrue($identity['can_decide']);
        $idDocs = collect($identity['documents']);
        $this->assertGreaterThanOrEqual(2, $idDocs->count(), 'Passport photo and birth certificate at least');
        $this->assertSame(['pending'], $idDocs->pluck('status')->unique()->values()->all());
        $docId = fn (string $code) => collect($case['documents'])->firstWhere('type_code', $code)['id'];
        $status = fn (array $res, string $type) => collect($res['checks'])->firstWhere('type', $type)['status'];

        // Accepting one identity document: the check waits for the others.
        $res = $this->putJson('/api/v1/admin/documents/'.$docId('PASSPORT_PHOTO').'/review', ['status' => 'verified'])->assertOk()->json();
        $this->assertSame('identity', $res['link']['check']);
        $this->assertFalse($res['link']['changed']);
        $this->assertNotEmpty($res['link']['waiting']);
        $this->assertSame('pending', $status($res, 'identity'));

        // Asking for a new birth certificate puts the identity check (and the application) into needs correction.
        $res = $this->putJson('/api/v1/admin/documents/'.$docId('BIRTH_CERT').'/review', ['status' => 'needs_correction', 'reason' => 'Too blurred to read'])->assertOk()->json();
        $this->assertTrue($res['link']['changed']);
        $this->assertSame('needs_correction', $status($res, 'identity'));
        $this->assertSame('Birth certificate: Too blurred to read', collect($res['checks'])->firstWhere('type', 'identity')['reason']);
        $this->assertSame('needs_correction', $res['application']['status']);

        // The check cannot be verified past a document that was sent back.
        $this->putJson("/api/v1/admin/cases/{$app->id}/checks/identity", ['status' => 'verified'])->assertUnprocessable()->assertJsonValidationErrors('status');

        // Accepting the birth certificate after all: the problem is gone; accept the rest and the check verifies itself.
        $res = $this->putJson('/api/v1/admin/documents/'.$docId('BIRTH_CERT').'/review', ['status' => 'verified'])->assertOk()->json();
        $remaining = collect($res['checks'])->firstWhere('type', 'identity')['documents'];
        foreach ($remaining as $d) {
            if ($d['status'] === 'pending') {
                $res = $this->putJson("/api/v1/admin/documents/{$d['id']}/review", ['status' => 'verified'])->assertOk()->json();
            }
        }
        $this->assertSame('verified', $status($res, 'identity'));
        $this->assertTrue($res['link']['changed']);
        $this->assertSame([], $res['link']['waiting']);

        // Verifying a check directly accepts its documents nobody reviewed yet.
        $res = $this->putJson("/api/v1/admin/cases/{$app->id}/checks/jamb", ['status' => 'verified'])->assertOk()->json();
        $this->assertSame(1, $res['accepted_documents']);
        $this->assertSame('verified', collect($res['documents'])->firstWhere('type_code', 'JAMB_RESULT')['status']);

        // An officer whose role cannot decide the check only records the document review.
        $bio = \App\Models\User::role('biometric_officer')->first() ?? tap(\App\Models\User::factory()->create(['type' => 'staff']))->assignRole('biometric_officer');
        $letter = \App\Models\Document::find($docId('LGA_INDIGENE_LETTER'));
        $letter->update(['status' => 'verified']);
        $link = app(\App\Services\DocumentCheckService::class)->afterDocumentReview($letter->fresh(['type', 'student', 'application']), $bio);
        $this->assertFalse($link['can_decide']);
        $this->assertFalse($link['changed']);
        $this->assertSame('pending', $app->fresh()->checks()->where('type', 'indigene')->value('status') ?? 'pending');
    }

    public function test_officer_scoped_to_one_lga_cannot_open_other_lga_case(): void
    {
        $token = $this->registerStudent('08061230000');
        $this->app['auth']->forgetGuards();
        $s = Student::first();
        $app = Application::first() ?? Application::create(['student_id' => $s->id, 'scholarship_programme_id' => 1, 'reference' => 'X', 'status' => 'under_verification']);
        $app->update(['status' => 'under_verification']);
        // indigene officer is scoped to Bauchi LGA only; student is from Ningi
        $this->asStaff('indigene@bsguss.local')->getJson("/api/v1/admin/cases/{$app->id}")->assertForbidden();
        $this->getJson('/api/v1/admin/cases')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_correction_request_on_locked_field_needs_supervisor(): void
    {
        $s = Student::create(['source' => 'legacy_import', 'record_status' => 'claimed', 'surname' => 'MUSA', 'first_name' => 'AISHA',
            'date_of_birth' => '2008-04-03', 'lga_id' => Lga::where('code', 'BAU')->value('id'), 'locked_fields' => ['date_of_birth', 'surname']]);
        $user = \App\Models\User::create(['name' => 'MUSA AISHA', 'phone' => '+2348031112222', 'type' => 'student', 'password' => 'Secret123']);
        $s->update(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/student/corrections', ['field' => 'date_of_birth', 'new_value' => '2008-03-04', 'reason' => 'Day and month were swapped'])->assertCreated();
        // Personal save cannot change the locked DOB
        $this->putJson('/api/v1/student/application/personal', [
            'surname' => 'Hacked', 'first_name' => 'Aisha', 'date_of_birth' => '2005-01-01', 'gender' => 'female', 'lga_id' => $s->lga_id,
            'ward_name' => 'X', 'community' => 'Y', 'residential_address' => 'Z', 'guardian' => ['name' => 'G', 'relationship' => 'mother', 'phone' => '08077776666'],
        ])->assertOk();
        $this->assertSame('2008-04-03', $s->fresh()->date_of_birth->toDateString());
        $this->assertSame('MUSA', $s->fresh()->surname);

        $this->app['auth']->forgetGuards();
        $id = $s->corrections()->value('id');
        $this->asStaff('verifier@bsguss.local')->putJson("/api/v1/admin/corrections/{$id}", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'awaiting_supervisor');
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->putJson("/api/v1/admin/corrections/{$id}", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame('2008-03-04', $s->fresh()->date_of_birth->toDateString());
    }
}
