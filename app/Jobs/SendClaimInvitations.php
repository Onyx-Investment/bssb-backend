<?php

namespace App\Jobs;

use App\Models\Student;
use App\Services\Sms\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendClaimInvitations implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    /** @param  int[]  $studentIds */
    public function __construct(public array $studentIds)
    {
        $this->onQueue('notifications');
    }

    public function handle(SmsService $sms): void
    {
        $scheme = \App\Support\Branding::get('short_name');
        $url = preg_replace('#^https?://#', '', config('bsguss.student_portal_url'));
        Student::whereIn('id', $this->studentIds)->where('record_status', 'unclaimed')->whereNotNull('phone')
            ->each(function (Student $s) use ($sms, $url, $scheme) {
                $sms->send($s->phone, "Dear {$s->first_name}, you are on the {$scheme} register. Visit {$url} and choose 'I am on the register' to activate your record.", 'claim_invite');
            });
    }
}
