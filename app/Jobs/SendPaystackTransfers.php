<?php

namespace App\Jobs;

use App\Models\PaymentSchedule;
use App\Services\Banking\PaystackTransferService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Sends a schedule's Paystack transfers. One at a time per schedule; never retried automatically (Check status settles anything unclear). */
class SendPaystackTransfers implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $scheduleId) {}

    public function uniqueId(): string
    {
        return (string) $this->scheduleId;
    }

    public function handle(PaystackTransferService $transfers): void
    {
        if ($s = PaymentSchedule::find($this->scheduleId)) {
            $transfers->send($s);
        }
    }
}
