<?php

namespace Tests\Feature;

use App\Models\AdmissionRecord;
use App\Models\Application;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\Payment;
use App\Models\ScholarshipProgramme;
use App\Models\Student;
use App\Support\DisbursementSettings;
use App\Support\ReferenceGenerator;
use Tests\TestCase;

class DisbursementPresenceTest extends TestCase
{
    private function awardee(int $i, bool $withBank = true): Student
    {
        $p = ScholarshipProgramme::active('tertiary');
        $s = Student::create(['source' => 'new', 'record_status' => 'active', 'surname' => 'Remote', 'first_name' => "Payee$i", 'date_of_birth' => '2006-01-01',
            'gender' => 'female', 'phone' => '+2348073000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'state_of_origin' => 'Bauchi', 'lga_id' => Lga::value('id')]);
        AdmissionRecord::create(['student_id' => $s->id, 'institution_id' => Institution::where('category', 'university')->value('id'), 'department' => 'Law', 'admission_session' => '2026/2027', 'is_scholarship_admission' => true]);
        $a = Application::create(['student_id' => $s->id, 'scholarship_programme_id' => $p->id, 'reference' => ReferenceGenerator::application($p->year), 'status' => 'eligible', 'channel' => 'online']);
        $a->transition('awarded');
        if ($withBank) {
            $acct = '00000001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $s->bankAccount()->create(['bank_code' => '058', 'bank_name' => 'GTBank', 'account_number' => $acct, 'account_last4' => substr($acct, -4),
                'account_number_hash' => hash('sha256', $acct), 'account_name' => "REMOTE PAYEE$i", 'name_check' => 'matched']);
        }

        return $s;
    }

    public function test_in_person_verification_can_be_switched_off(): void
    {
        $first = $this->awardee(1);
        $this->awardee(2);
        $this->awardee(3, withBank: false);
        $round = $this->asStaff('finance@bsguss.local')->postJson('/api/v1/admin/finance/rounds', ['name' => 'Remote instalment', 'amount_mode' => 'flat', 'flat_amount' => 50000])->assertCreated()->json('round');
        $ids = Payment::where('payment_round_id', $round['id'])->orderBy('id')->pluck('id')->all();

        // On (default): students are verified at the desk, not on the round page.
        $this->assertTrue($this->getJson("/api/v1/admin/finance/rounds/{$round['id']}")->json('require_presence'));
        $this->postJson("/api/v1/admin/finance/rounds/{$round['id']}/verify", ['payment_ids' => $ids, 'note' => 'x'])->assertOk()->assertJson(['verified' => 0]);
        $this->postJson("/api/v1/admin/finance/rounds/{$round['id']}/verify-all")->assertUnprocessable();

        // Only the super admin switches it.
        $this->putJson('/api/v1/admin/settings/disbursement', ['require_presence' => false])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/disbursement', ['require_presence' => false])->assertOk()->assertJson(['require_presence' => false]);
        $this->assertFalse($this->getJson('/api/v1/admin/settings/integrations')->json('disbursement.require_presence'));
        $this->app['auth']->forgetGuards();

        // Off: pick payments without a note, or verify everything ready.
        $one = Payment::where('payment_round_id', $round['id'])->where('student_id', $first->id)->value('id');
        $this->asStaff('finance@bsguss.local')->postJson("/api/v1/admin/finance/rounds/{$round['id']}/verify", ['payment_ids' => [$one]])->assertOk()->assertJson(['verified' => 1]);
        $p = Payment::find($one);
        $this->assertSame('verified', $p->status);
        $this->assertSame('not_required', $p->verification_method);
        $res = $this->postJson("/api/v1/admin/finance/rounds/{$round['id']}/verify-all")->assertOk()->json();
        $this->assertSame(1, $res['verified']);
        $this->assertSame(1, $res['not_ready']); // no bank account
        $this->assertStringContainsString('bank account', $res['errors'][0]);
        $this->assertSame(2, Payment::whereIn('id', $ids)->where('status', 'verified')->count());

        // Switched back on: what was verified stays verified.
        $this->app['auth']->forgetGuards();
        $this->asStaff('superadmin@bsguss.local')->putJson('/api/v1/admin/settings/disbursement', ['require_presence' => true])->assertOk();
        $this->assertSame(2, Payment::whereIn('id', $ids)->where('status', 'verified')->count());
        $this->assertTrue(DisbursementSettings::requirePresence());
    }
}
