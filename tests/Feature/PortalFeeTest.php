<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Lga;
use App\Models\PortalFee;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Models\User;
use App\Services\PortalFeeService;
use App\Support\ReferenceGenerator;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PortalFeeTest extends TestCase
{
    /** What the fake Paystack says when a transaction is verified. */
    private array $verify = [];

    private array $initialized = [];

    private function fakePaystack(): void
    {
        Http::fake(function (HttpRequest $req) {
            if (str_ends_with($req->url(), '/transaction/initialize')) {
                $this->initialized[] = $req->data();

                return Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => $req['reference']]]);
            }
            if (str_contains($req->url(), '/transaction/verify/')) {
                $ref = basename(parse_url($req->url(), PHP_URL_PATH));

                return Http::response(['status' => true, 'data' => $this->verify[$ref] ?? ['status' => 'abandoned', 'amount' => 0, 'currency' => 'NGN']]);
            }

            return Http::response(['status' => false], 500);
        });
    }

    private function studentUser(int $i): User
    {
        $u = User::create(['name' => "FEE STUDENT $i", 'phone' => '+2348073000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'type' => 'student', 'password' => 'Secret123']);
        Student::create(['user_id' => $u->id, 'source' => 'new', 'record_status' => 'active', 'surname' => 'Fee', 'first_name' => "Student$i", 'date_of_birth' => '2006-01-01',
            'gender' => 'female', 'phone' => $u->phone, 'state_of_origin' => 'Bauchi', 'lga_id' => Lga::value('id')]);

        return $u->fresh();
    }

    public function test_students_pay_the_portal_fee_through_paystack_when_it_is_on(): void
    {
        config(['services.paystack.secret' => 'sk_test_fees']);
        $this->fakePaystack();
        $u = $this->studentUser(1);

        // Off by default: the portal is open.
        Sanctum::actingAs($u);
        $this->getJson('/api/v1/student/fee')->assertOk()->assertJsonPath('required', false);
        $this->app['auth']->forgetGuards();

        // Only the super admin switches it on, with an amount.
        $this->asStaff('finance@bsguss.local')->putJson('/api/v1/admin/settings/portal-fee', ['enabled' => true, 'amount' => 2000])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/portal-fee', ['enabled' => true])->assertUnprocessable();
        $this->putJson('/api/v1/admin/settings/portal-fee', ['enabled' => true, 'amount' => 2000, 'description' => 'Application access fee'])->assertOk()->assertJsonPath('enabled', true);
        $this->app['auth']->forgetGuards();

        // Now the portal is closed until paid; the fee endpoints stay open.
        Sanctum::actingAs($u);
        $this->getJson('/api/v1/student/application')->assertStatus(402)->assertJsonPath('code', 'fee_required')->assertJsonPath('fee.amount', 2000);
        $this->getJson('/api/v1/student/fee')->assertOk()->assertJsonPath('required', true);

        $start = $this->postJson('/api/v1/student/fee/pay')->assertOk()->json();
        $this->assertSame('https://checkout.paystack.com/abc', $start['authorization_url']);
        $this->assertSame(200000, $this->initialized[0]['amount']); // kobo
        $this->assertStringEndsWith('/pay/callback', $this->initialized[0]['callback_url']);
        $ref = $start['reference'];

        // Back from Paystack before it is confirmed: still pending, still closed.
        $this->postJson('/api/v1/student/fee/verify', ['reference' => $ref])->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('required', true);
        // Paid less than the fee: not accepted.
        $this->verify[$ref] = ['status' => 'success', 'amount' => 100000, 'currency' => 'NGN', 'channel' => 'card'];
        $this->postJson('/api/v1/student/fee/verify', ['reference' => $ref])->assertJsonPath('status', 'failed');
        // Paid in full (a fresh attempt).
        $ref2 = $this->postJson('/api/v1/student/fee/pay')->json('reference');
        $this->verify[$ref2] = ['status' => 'success', 'amount' => 200000, 'currency' => 'NGN', 'channel' => 'bank_transfer', 'paid_at' => now()->toIso8601String()];
        $this->postJson('/api/v1/student/fee/verify', ['reference' => $ref2])->assertJsonPath('status', 'paid')->assertJsonPath('required', false);
        $this->getJson('/api/v1/student/application')->assertOk();
        $this->postJson('/api/v1/student/fee/pay')->assertUnprocessable(); // nothing more to pay

        // Another student cannot use someone else's reference.
        $other = $this->studentUser(2);
        Sanctum::actingAs($other);
        $this->postJson('/api/v1/student/fee/verify', ['reference' => $ref2])->assertNotFound();
        $this->app['auth']->forgetGuards();

        // Staff: list with totals; a supervisor waives the fee for the second student.
        $list = $this->asStaff('finance@bsguss.local')->getJson('/api/v1/admin/portal-fees')->assertOk()->json();
        $this->assertSame(1, $list['totals']['paid']['count']);
        $this->assertEquals(2000, $list['totals']['paid']['amount']);
        $this->postJson('/api/v1/admin/portal-fees/waive', ['student_id' => $other->student->id, 'reason' => 'Orphan, no means to pay'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson('/api/v1/admin/portal-fees/waive', ['phone' => '0807300099', 'reason' => 'Orphan, no means to pay'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/portal-fees/waive', ['phone' => '0'.substr($other->phone, 4), 'reason' => 'Orphan, no means to pay'])->assertOk()->assertJsonPath('student', $other->student->full_name);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/student/application')->assertOk();
    }

    public function test_webhook_confirms_a_payment_and_earlier_applicants_are_not_charged(): void
    {
        config(['services.paystack.secret' => 'sk_test_fees']);
        $this->fakePaystack();
        $early = $this->studentUser(3);
        $p = ScholarshipProgramme::active('tertiary');
        Application::create(['student_id' => $early->student->id, 'scholarship_programme_id' => $p->id, 'reference' => ReferenceGenerator::application($p->year),
            'status' => 'under_verification', 'channel' => 'online', 'submitted_at' => now()->subDay()]);
        PortalFeeService::save(true, 1500, 'Portal access fee');

        Sanctum::actingAs($early);
        $this->getJson('/api/v1/student/application')->assertOk(); // applied before the fee was switched on

        $late = $this->studentUser(4);
        Sanctum::actingAs($late);
        $ref = $this->postJson('/api/v1/student/fee/pay')->assertOk()->json('reference');
        $this->app['auth']->forgetGuards();

        // Paystack's report, checked again with Paystack before it counts.
        $this->verify[$ref] = ['status' => 'success', 'amount' => 150000, 'currency' => 'NGN', 'channel' => 'card'];
        $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref, 'amount' => 150000]]);
        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_fees')], $body)->assertOk();
        $this->assertSame('paid', PortalFee::where('reference', $ref)->value('status'));

        // Switched off: nobody is asked to pay.
        PortalFeeService::save(false, 1500, 'Portal access fee');
        Sanctum::actingAs($this->studentUser(5));
        $this->getJson('/api/v1/student/application')->assertOk();
    }
}
