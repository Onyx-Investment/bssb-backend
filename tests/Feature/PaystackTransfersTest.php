<?php

namespace Tests\Feature;

use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Payment;
use App\Models\PaymentSchedule;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Support\Integrations;
use App\Support\ReferenceGenerator;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaystackTransfersTest extends TestCase
{
    private function awardee(int $i, string $account): Student
    {
        $p = ScholarshipProgramme::active('tertiary');
        $s = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Payee', 'first_name' => "Number$i", 'date_of_birth' => '2006-01-01',
            'gender' => 'male', 'phone' => '+2348072000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'state_of_origin' => 'Bauchi', 'lga_id' => Lga::value('id')]);
        AdmissionRecord::create(['student_id' => $s->id, 'institution_id' => Institution::where('category', 'university')->value('id'), 'department' => 'Economics', 'admission_session' => '2026/2027', 'is_scholarship_admission' => true]);
        $a = Application::create(['student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'reference' => ReferenceGenerator::application($p->year), 'status' => 'eligible', 'channel' => 'online']);
        $a->transition('awarded');
        $s->bankAccount()->create(['bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => $account, 'account_last4' => substr($account, -4),
            'account_number_hash' => hash('sha256', $account), 'account_name' => "PAYEE NUMBER$i", 'name_check' => 'matched']);

        return $s;
    }

    /** Two verified payments in an approved schedule. */
    private function approvedSchedule(): PaymentSchedule
    {
        $this->awardee(1, '0000000001');
        $this->awardee(2, '0000000002');
        $round = $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/finance/rounds', ['name' => 'First instalment', 'amount_mode' => 'flat', 'flat_amount' => 60000])->assertCreated()->json('round');
        Payment::where('payment_round_id', $round['id'])->update(['status' => 'verified', 'verified_at' => now()]);
        $s = $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/rounds/{$round['id']}/schedule")->assertCreated()->json();
        $this->app['auth']->forgetGuards();
        $this->asStaff('supervisor@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$s['id']}/approve")->assertOk();
        $this->app['auth']->forgetGuards();

        return PaymentSchedule::find($s['id']);
    }

    /** One fake Paystack for the whole test; it reads the balance and the verify answers from $this->ps. */
    private array $ps = ['balance' => 0, 'bulk' => [], 'verify' => []];

    private function fakePaystack(): void
    {
        Http::fake(function (HttpRequest $req) {
            $balanceKobo = $this->ps['balance'];
            $verify = $this->ps['verify'];
            $url = $req->url();
            if (str_ends_with($url, '/balance')) {
                return Http::response(['status' => true, 'data' => [['currency' => 'NGN', 'balance' => $balanceKobo]]]);
            }
            if (str_ends_with($url, '/transferrecipient')) {
                return Http::response(['status' => true, 'data' => ['recipient_code' => 'RCP_'.$req['account_number']]]);
            }
            if (str_ends_with($url, '/transfer/bulk')) {
                $this->ps['bulk'][] = $req['transfers'];

                return Http::response(['status' => true, 'data' => array_map(fn ($t) => ['reference' => $t['reference'], 'recipient' => $t['recipient'], 'amount' => $t['amount'], 'transfer_code' => 'TRF_'.$t['reference'], 'status' => 'pending'], $req['transfers'])]);
            }
            if (str_contains($url, '/transfer/verify/')) {
                $ref = basename(parse_url($url, PHP_URL_PATH));

                return $verify[$ref] ?? Http::response(['status' => false, 'message' => 'Transfer not found'], 404);
            }

            return Http::response(['status' => false], 500);
        });
    }

    private function webhook(string $event, string $reference, ?string $secret = 'sk_test_transfers'): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['event' => $event, 'data' => ['reference' => $reference, 'transfer_code' => 'TRF_'.$reference, 'reason' => $event === 'transfer.failed' ? 'Account closed' : null]]);

        return $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, $secret)], $body);
    }

    public function test_an_approved_schedule_is_paid_through_paystack(): void
    {
        config(['services.paystack.secret' => 'sk_test_transfers']);
        $s = $this->approvedSchedule();
        $this->ps['balance'] = 100_00;
        $this->fakePaystack();

        // Switched off by default.
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => $s->reference])->assertUnprocessable();
        Integrations::setTransfersEnabled(true);
        // The reference must be typed to confirm.
        $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => 'WRONG'])->assertUnprocessable()->assertJsonValidationErrors('confirm_reference');
        // Balance too low (₦100 for ₦120,000 plus fees): nothing is sent.
        $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => $s->reference])->assertUnprocessable();
        $this->assertSame([], $this->ps['bulk']);

        $this->ps['balance'] = 500_000_00;
        $res = $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => strtolower($s->reference)])->assertOk()->json();
        $this->assertSame(2, $res['count']);
        $this->assertEquals(100, $res['fees']); // ₦50 each above ₦50,000
        $this->assertCount(1, $this->ps['bulk']);
        $this->assertSame(6_000_000, $this->ps['bulk'][0][0]['amount']); // kobo
        $this->assertSame('paying', $s->fresh()->status);
        [$one, $two] = Payment::where('payment_schedule_id', $s->id)->orderBy('id')->get()->all();
        $this->assertSame('sending', $one->status);
        $this->assertMatchesRegularExpression('/^[a-z0-9-]{16,50}$/', $one->transfer_reference);
        // Starting again while it is being paid sends nothing more.
        $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => $s->reference])->assertUnprocessable();
        $this->assertCount(1, $this->ps['bulk']);

        // Paystack reports: a forged report is refused; one paid, one failed.
        $this->webhook('transfer.success', $one->transfer_reference, 'sk_wrong')->assertStatus(401);
        $this->webhook('transfer.success', $one->transfer_reference)->assertOk();
        $this->assertSame('paid', $one->fresh()->status);
        $this->webhook('transfer.failed', $two->transfer_reference)->assertOk();
        $two = $two->fresh();
        $this->assertSame('failed', $two->status);
        $this->assertNull($two->payment_schedule_id);
        $this->assertSame(1, $two->transfer_attempts);
        $this->assertStringContainsString('Account closed', $two->note);

        // Nothing left waiting: the schedule is paid with the one successful payment.
        $s = $s->fresh();
        $this->assertSame('paid', $s->status);
        $this->assertSame(1, $s->count);
        $this->assertEquals(60000, $s->total);
        // A repeated success report changes nothing.
        $this->webhook('transfer.success', $one->transfer_reference)->assertOk();
        $this->assertDatabaseCount('paystack_recipients', 2);
    }

    public function test_check_status_resends_what_paystack_never_received_with_the_same_reference(): void
    {
        config(['services.paystack.secret' => 'sk_test_transfers']);
        Integrations::setTransfersEnabled(true);
        $s = $this->approvedSchedule();
        $this->ps['balance'] = 500_000_00;
        $this->fakePaystack();
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => $s->reference])->assertOk();
        [$one, $two] = Payment::where('payment_schedule_id', $s->id)->orderBy('id')->get()->all();

        // Paystack knows the first (paid), not the second (lost on the way).
        $this->ps['verify'] = [$one->transfer_reference => Http::response(['status' => true, 'data' => ['status' => 'success', 'transfer_code' => 'TRF_1']])];
        $r = $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack/check")->assertOk()->json();
        $this->assertSame(1, $r['not_sent']);
        $this->assertSame('paid', $one->fresh()->status);
        // The lost one went out again with the same reference, and the recipient was not created twice.
        $this->assertCount(2, $this->ps['bulk']);
        $this->assertSame($two->transfer_reference, $this->ps['bulk'][1][0]['reference']);
        $this->assertCount(1, $this->ps['bulk'][1]);
        $this->assertDatabaseCount('paystack_recipients', 2);
        Http::assertSentCount(collect(Http::recorded())->count());
        $this->assertCount(2, collect(Http::recorded())->filter(fn ($x) => str_ends_with($x[0]->url(), '/transferrecipient')));
    }

    public function test_check_status_sends_and_settles_when_no_queue_worker_runs(): void
    {
        config(['services.paystack.secret' => 'sk_test_transfers']);
        $s = $this->approvedSchedule();
        $this->ps['balance'] = 500_000_00;
        $this->fakePaystack();
        Integrations::setTransfersEnabled(true);
        \Illuminate\Support\Facades\Queue::fake(); // no worker: the queued send never runs

        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack", ['confirm_reference' => $s->reference])->assertOk();
        $this->assertSame([], $this->ps['bulk']);
        $this->assertSame(2, Payment::where('payment_schedule_id', $s->id)->where('status', 'scheduled')->count());

        // The finance page's Check status sends what is waiting…
        $r = $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack/check")->assertOk()->json();
        $this->assertCount(1, $this->ps['bulk']);
        $this->assertSame(2, $r['sent_now']);
        $this->assertSame('paying', $r['status']);
        $this->assertSame(2, $r['sending']);

        // …and, once Paystack has paid them (no webhook reaches a local server), finds out and finishes the schedule.
        $refs = Payment::where('payment_schedule_id', $s->id)->orderBy('id')->pluck('transfer_reference')->all();
        $this->ps['verify'] = [
            $refs[0] => Http::response(['status' => true, 'data' => ['reference' => $refs[0], 'status' => 'success', 'transfer_code' => 'TRF_1']]),
            $refs[1] => Http::response(['status' => true, 'data' => ['reference' => $refs[1], 'status' => 'failed', 'transfer_code' => 'TRF_2', 'reason' => 'Account closed']]),
        ];
        $this->fakePaystack();
        $r = $this->postJson("/api/v1/admin/finance/schedules/{$s->id}/paystack/check")->assertOk()->json();
        $this->assertSame('paid', $r['status']);
        $this->assertSame(1, $r['paid']);
        $this->assertEquals(60000, $r['paid_total']);
        $this->assertSame(1, $r['returned']);
        $this->assertCount(1, $this->ps['bulk'], 'nothing sent twice');

        // The scheduled command does the same for any schedule still paying.
        $this->artisan('bsguss:check-paystack-transfers')->assertExitCode(0);
    }
}
