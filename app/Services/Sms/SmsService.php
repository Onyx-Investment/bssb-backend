<?php

namespace App\Services\Sms;

use App\Models\SmsLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends SMS through the configured driver.
 *  - log:    writes to the Laravel log (development)
 *  - termii: Termii (https://termii.com), common Nigerian SMS gateway
 * When SMS is switched off in Settings → SMS and Paystack, messages are recorded with status
 * "disabled" and not sent (verification codes can still be allowed through).
 */
class SmsService
{
    public function send(string $phone, string $message, ?string $purpose = null): bool
    {
        if (! \App\Support\Integrations::smsAllowed($purpose)) {
            SmsLog::create(['phone' => $phone, 'message' => $message, 'purpose' => $purpose, 'status' => 'disabled']);

            return false;
        }
        $log = SmsLog::create(['phone' => $phone, 'message' => $message, 'purpose' => $purpose, 'status' => 'queued']);
        $driver = config('bsguss.sms.driver');

        try {
            if ($driver === 'termii') {
                $cfg = config('bsguss.sms.termii');
                $res = Http::timeout(15)->post(rtrim($cfg['base_url'], '/').'/api/sms/send', [
                    'api_key' => $cfg['api_key'],
                    'to' => ltrim($phone, '+'),
                    'from' => $cfg['sender_id'],
                    'sms' => $message,
                    'type' => 'plain',
                    'channel' => 'dnd',
                ]);
                $log->update(['status' => $res->successful() ? 'sent' : 'failed', 'provider_response' => $res->body()]);

                return $res->successful();
            }

            Log::info("[SMS to {$phone}] {$message}");
            $log->update(['status' => 'logged']);

            return true;
        } catch (Throwable $e) {
            $log->update(['status' => 'failed', 'provider_response' => $e->getMessage()]);

            return false;
        }
    }
}
