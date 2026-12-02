<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Banking\Paystack;
use App\Services\Banking\PaystackTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Paystack tells us how each transfer ended (transfer.success / transfer.failed / transfer.reversed).
 * Set this address in the Paystack dashboard: Settings → API Keys & Webhooks → Webhook URL.
 * Only requests signed with our secret key are accepted.
 */
class PaystackWebhookController extends Controller
{
    public function __invoke(Request $r, Paystack $paystack, PaystackTransferService $transfers)
    {
        $body = $r->getContent();
        if (! $paystack->validSignature($body, $r->header('x-paystack-signature'))) {
            Log::warning('Paystack webhook with a bad signature', ['ip' => $r->ip()]);

            return response()->json(['message' => 'Invalid signature'], 401);
        }
        $payload = json_decode($body, true) ?: [];
        $transfers->handleEvent((string) ($payload['event'] ?? ''), (array) ($payload['data'] ?? []));

        return response()->json(['ok' => true]);
    }
}
