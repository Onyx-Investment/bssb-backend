<?php

namespace Tests\Feature;

use App\Models\VerificationCentre;
use Tests\TestCase;

class ScreeningDaysTest extends TestCase
{
    public function test_admin_opens_days_and_students_see_only_those(): void
    {
        [$a, $b] = VerificationCentre::orderBy('id')->take(2)->get()->all();
        $this->getJson("/api/v1/centres/{$a->id}/slots")->assertOk()->assertExactJson([]); // nothing published

        $from = now()->next('Monday');
        $to = $from->copy()->addDays(13);
        $this->asStaff('verifier@bsguss.local')->postJson('/api/v1/admin/screening-days/bulk', [])->assertForbidden();

        $res = $this->asStaff('superadmin@bsguss.local')->postJson('/api/v1/admin/screening-days/bulk', [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'weekdays' => [1, 3], 'action' => 'open',
            'times' => [['start' => '13:00', 'end' => '15:00', 'capacity' => 30], ['start' => '09:00', 'end' => '11:00', 'capacity' => 40]],
        ])->assertOk();
        $this->assertSame(4, $res->json('changed')); // two Mondays and two Wednesdays

        // Centre A is closed on the first Monday; centre B has its own times on the first Wednesday.
        $this->putJson('/api/v1/admin/screening-days', ['centre_id' => $a->id, 'date' => $from->toDateString(), 'times' => []])->assertOk();
        $wed = $from->copy()->addDays(2)->toDateString();
        $this->putJson('/api/v1/admin/screening-days', ['centre_id' => $b->id, 'date' => $wed, 'times' => [['start' => '08:00', 'end' => '12:00', 'capacity' => 10]]])->assertOk();
        $this->putJson('/api/v1/admin/screening-days', ['date' => $wed, 'times' => [['start' => '10:00', 'end' => '09:00', 'capacity' => 10]]])->assertUnprocessable();

        $cal = $this->getJson('/api/v1/admin/screening-days?from='.$from->toDateString().'&to='.$to->toDateString().'&centre='.$b->id)->assertOk();
        $this->assertSame('08:00', $cal->json('days.1.centre.0.start'));
        $this->assertSame('09:00', $cal->json('days.1.all_centres.0.start')); // sorted by start time

        $this->app['auth']->forgetGuards();
        $daysA = $this->getJson("/api/v1/centres/{$a->id}/slots")->json();
        $this->assertCount(3, $daysA);
        $this->assertSame(['09:00-11:00', '13:00-15:00'], array_column($daysA[0]['slots'], 'slot'));
        $daysB = $this->getJson("/api/v1/centres/{$b->id}/slots")->json();
        $this->assertCount(4, $daysB);
        $this->assertSame(['08:00-12:00'], array_column($daysB[1]['slots'], 'slot'));

        // Closing the range removes the shared days; centre B's own day stays until it is removed too.
        $this->asStaff('superadmin@bsguss.local')->postJson('/api/v1/admin/screening-days/bulk', [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'weekdays' => [1, 3], 'action' => 'close',
        ])->assertOk();
        $this->putJson('/api/v1/admin/screening-days', ['centre_id' => $b->id, 'date' => $wed, 'remove' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->assertSame([], $this->getJson("/api/v1/centres/{$b->id}/slots")->json());
    }
}
