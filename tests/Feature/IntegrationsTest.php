<?php

namespace Tests\Feature;

use App\Models\SmsLog;
use App\Models\User;
use App\Services\Banking\Paystack;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_sms_can_be_switched_off_while_codes_still_go_out(): void
    {
        Sanctum::actingAs(User::where('email', 'superadmin@bsguss.local')->first());
        $this->getJson('/api/v1/admin/settings/integrations')->assertOk()->assertJsonPath('sms.enabled', true);

        $this->putJson('/api/v1/admin/settings/sms', ['enabled' => false, 'codes_when_disabled' => true])->assertOk()->assertJsonPath('sms.enabled', false);
        $sms = app(SmsService::class);
        $this->assertFalse($sms->send('08030000001', 'You are on the register', 'claim_invite'));
        $this->assertTrue($sms->send('08030000001', 'Your code is 123456', 'otp'));
        $this->assertSame(['disabled', 'logged'], SmsLog::orderBy('id')->pluck('status')->all());

        $this->putJson('/api/v1/admin/settings/sms', ['enabled' => false, 'codes_when_disabled' => false])->assertOk();
        $this->assertFalse($sms->send('08030000001', 'Your code is 654321', 'otp'));
        $this->getJson('/api/v1/admin/settings/integrations')->assertJsonPath('sms.held_last_7_days', 2);

        $this->putJson('/api/v1/admin/settings/sms', ['enabled' => true, 'codes_when_disabled' => false])->assertOk();
        $this->assertTrue($sms->send('08030000001', 'Back on', 'claim_invite'));

        Sanctum::actingAs(User::where('email', 'supervisor@bsguss.local')->first());
        $this->putJson('/api/v1/admin/settings/sms', ['enabled' => false, 'codes_when_disabled' => true])->assertForbidden();
    }

    public function test_paystack_keys_are_checked_saved_encrypted_and_used(): void
    {
        config(['services.paystack.secret' => null]);
        Http::fake([
            '*/bank?*' => fn ($req) => $req->header('Authorization')[0] === 'Bearer sk_test_good123'
                ? Http::response(['status' => true, 'data' => [['name' => 'Test Bank', 'code' => '001', 'active' => true]]])
                : Http::response(['status' => false, 'message' => 'Invalid key'], 401),
        ]);
        Sanctum::actingAs(User::where('email', 'superadmin@bsguss.local')->first());
        $this->getJson('/api/v1/admin/settings/integrations')->assertJsonPath('paystack.source', 'none');

        $this->putJson('/api/v1/admin/settings/paystack', ['secret_key' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('secret_key');
        $this->putJson('/api/v1/admin/settings/paystack', ['secret_key' => 'sk_test_bad999'])->assertStatus(422)->assertJsonValidationErrors('secret_key');
        $this->putJson('/api/v1/admin/settings/paystack', ['secret_key' => 'sk_test_good123', 'public_key' => 'pk_live_abc'])->assertStatus(422)->assertJsonValidationErrors('public_key');

        $this->putJson('/api/v1/admin/settings/paystack', ['secret_key' => 'sk_test_good123', 'public_key' => 'pk_test_abc'])->assertOk()
            ->assertJsonPath('paystack.source', 'settings')->assertJsonPath('paystack.mode', 'test')
            ->assertJsonPath('paystack.secret_masked', 'sk_test_••••••••d123')->assertJsonPath('paystack.public_key', 'pk_test_abc');
        $raw = \DB::table('system_settings')->where('key', 'paystack')->value('value');
        $this->assertStringNotContainsString('sk_test_good123', $raw);

        $this->assertTrue(app(Paystack::class)->configured());
        $this->postJson('/api/v1/admin/settings/paystack/test')->assertJson(['ok' => true]);

        // Changing only the public key keeps the secret.
        $this->putJson('/api/v1/admin/settings/paystack', ['public_key' => 'pk_test_xyz'])->assertOk()->assertJsonPath('paystack.mode', 'test');
        $this->putJson('/api/v1/admin/settings/paystack', ['remove_secret' => true])->assertOk()->assertJsonPath('paystack.source', 'none');
        $this->assertFalse(app(Paystack::class)->configured());
    }

    public function test_a_key_is_saved_with_a_warning_when_paystack_cannot_be_reached(): void
    {
        config(['services.paystack.secret' => null]);
        Http::fake(['*/bank?*' => Http::response('Bad gateway', 502)]);
        Sanctum::actingAs(User::where('email', 'superadmin@bsguss.local')->first());
        $this->putJson('/api/v1/admin/settings/paystack', ['secret_key' => 'sk_live_abc123'])->assertOk()
            ->assertJsonPath('paystack.source', 'settings')->assertJsonPath('paystack.mode', 'live')->assertJsonPath('check.ok', false);
    }
}
