<?php

namespace App\Services\Banking;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Paystack account-name lookup (NUBAN resolve) and the bank list.
 * Without PAYSTACK_SECRET_KEY, or when Paystack cannot be reached, lookups return "unavailable"
 * and accounts are saved as "not confirmed" for an officer to check by hand.
 */
class Paystack
{
    public function configured(): bool
    {
        return (bool) $this->secret();
    }

    /** The key saved in Settings → SMS and Paystack, or PAYSTACK_SECRET_KEY from .env. */
    private function secret(): ?string
    {
        return $this->secretOverride ?? \App\Support\Integrations::paystackSecret();
    }

    private ?string $secretOverride = null;

    /** Check a key before it is saved: asks Paystack for one page of the bank list. */
    public function test(?string $secret = null): array
    {
        $this->secretOverride = $secret;
        try {
            if (! $this->configured()) {
                return ['ok' => false, 'rejected' => false, 'message' => 'No secret key is set.'];
            }
            $res = $this->client()->get('/bank', ['country' => 'nigeria', 'perPage' => 1]);
            if ($res->successful() && $res->json('status')) {
                return ['ok' => true, 'rejected' => false, 'message' => 'Paystack accepted the key.'];
            }
            if ($res->status() === 401) {
                return ['ok' => false, 'rejected' => true, 'message' => 'Paystack rejected the key. Check that it is the secret key (sk_…) and copied in full.'];
            }
            Log::warning('Paystack key test failed', ['status' => $res->status()]);

            return ['ok' => false, 'rejected' => false, 'message' => "Paystack could not be reached from the server (answer {$res->status()}). Check the server's internet access, then test again."];
        } catch (Throwable $e) {
            Log::warning('Paystack key test error: '.$e->getMessage());

            return ['ok' => false, 'rejected' => false, 'message' => "Paystack could not be reached from the server. Check the server's internet access, then test again."];
        } finally {
            $this->secretOverride = null;
        }
    }

    private function client()
    {
        return Http::baseUrl(rtrim(config('services.paystack.url'), '/'))
            ->withToken((string) $this->secret())
            ->acceptJson()->timeout(15)->retry(2, 300, throw: false);
    }

    /**
     * @return array{status: 'resolved'|'invalid'|'unavailable', account_name?: string, message?: string}
     */
    public function resolve(string $accountNumber, string $bankCode): array
    {
        // Looked up as the officer types, then again on save: keep a bank's answer for 10 minutes.
        $key = 'paystack:resolve:'.hash('sha256', $bankCode.'|'.$accountNumber);
        if ($hit = \Illuminate\Support\Facades\Cache::get($key)) {
            return $hit;
        }
        $res = $this->resolveNow($accountNumber, $bankCode);
        if (in_array($res['status'], ['resolved', 'invalid'], true)) {
            \Illuminate\Support\Facades\Cache::put($key, $res, now()->addMinutes(10));
        }

        return $res;
    }

    private function resolveNow(string $accountNumber, string $bankCode): array
    {
        if (! $this->configured()) {
            return ['status' => 'unavailable', 'message' => 'Paystack is not set up, so the account name could not be confirmed.'];
        }
        try {
            $res = $this->client()->get('/bank/resolve', ['account_number' => $accountNumber, 'bank_code' => $bankCode]);
            if ($res->successful() && $res->json('status')) {
                return ['status' => 'resolved', 'account_name' => trim((string) $res->json('data.account_name'))];
            }
            // 400/422 from Paystack means the bank has no such account.
            if (in_array($res->status(), [400, 404, 422], true)) {
                return ['status' => 'invalid', 'message' => 'The bank could not find this account number. Check the number and the bank.'];
            }
            Log::warning('Paystack resolve failed', ['status' => $res->status(), 'body' => $res->json('message')]);
        } catch (Throwable $e) {
            Log::warning('Paystack resolve error: '.$e->getMessage());
        }

        return ['status' => 'unavailable', 'message' => 'Paystack could not be reached, so the account name was not confirmed.'];
    }

    /** Nigerian banks Paystack can resolve, as [code => name]; null when Paystack is unavailable. */
    public function banks(): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        return Cache::remember('paystack.banks', now()->addDay(), function () {
            try {
                $banks = [];
                $next = null;
                do {
                    $res = $this->client()->get('/bank', array_filter(['country' => 'nigeria', 'perPage' => 100, 'use_cursor' => 'true', 'next' => $next]))->throw();
                    foreach ($res->json('data') ?? [] as $b) {
                        if (($b['active'] ?? true) && ! ($b['is_deleted'] ?? false) && ! empty($b['code'])) {
                            $banks[(string) $b['code']] = $b['name'];
                        }
                    }
                    $next = $res->json('meta.next');
                } while ($next);

                return $banks ?: null;
            } catch (Throwable $e) {
                Log::warning('Paystack bank list error: '.$e->getMessage());

                return null;
            }
        });
    }

    // ----- Transfers (paying beneficiaries) -----

    /** For sending money: no automatic retry, so a request that timed out is never sent twice. */
    private function transferClient()
    {
        return Http::baseUrl(rtrim(config('services.paystack.url'), '/'))
            ->withToken((string) $this->secret())
            ->acceptJson()->timeout(60);
    }

    /** Naira available in the Paystack balance, or null if it cannot be read. */
    public function balance(): ?float
    {
        try {
            $res = $this->client()->get('/balance');
        } catch (Throwable $e) {
            Log::warning('Paystack balance error: '.$e->getMessage());

            return null;
        }
        if (! $res->successful() || ! $res->json('status')) {
            return null;
        }
        $ngn = collect($res->json('data') ?? [])->firstWhere('currency', 'NGN');

        return $ngn ? ((int) $ngn['balance']) / 100 : 0.0;
    }

    /** @return array{ok: bool, recipient_code?: string, message?: string} */
    public function createRecipient(string $name, string $accountNumber, string $bankCode): array
    {
        try {
            $res = $this->client()->post('/transferrecipient', ['type' => 'nuban', 'name' => mb_substr($name, 0, 100), 'account_number' => $accountNumber, 'bank_code' => $bankCode, 'currency' => 'NGN']);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Paystack could not be reached.'];
        }
        if ($res->successful() && $res->json('status')) {
            return ['ok' => true, 'recipient_code' => $res->json('data.recipient_code')];
        }

        return ['ok' => false, 'message' => $res->json('message') ?? "Paystack answered {$res->status()}."];
    }

    /**
     * Up to 100 transfers in one request. Each item: amount (kobo), reference, reason, recipient.
     *
     * @return array{ok: bool, items?: array<int, array>, message?: string, sent?: bool}  sent=false when the request surely did not reach Paystack
     */
    public function bulkTransfer(array $items): array
    {
        try {
            $res = $this->transferClient()->post('/transfer/bulk', ['currency' => 'NGN', 'source' => 'balance', 'transfers' => $items]);
        } catch (Throwable $e) {
            Log::warning('Paystack bulk transfer error: '.$e->getMessage());

            return ['ok' => false, 'sent' => null, 'message' => 'Paystack could not be reached; the result is not known.'];
        }
        if ($res->successful() && $res->json('status')) {
            return ['ok' => true, 'items' => $res->json('data') ?? []];
        }

        return ['ok' => false, 'sent' => $res->status() < 500 ? false : null, 'message' => $res->json('message') ?? "Paystack answered {$res->status()}."];
    }

    /** @return array{found: bool, status?: string, transfer_code?: string, reason?: string}|null  null when Paystack cannot be reached */
    public function verifyTransfer(string $reference): ?array
    {
        try {
            $res = $this->client()->get('/transfer/verify/'.rawurlencode($reference));
        } catch (Throwable $e) {
            return null;
        }
        if ($res->status() === 404 || ($res->status() === 400 && str_contains(strtolower((string) $res->json('message')), 'not found'))) {
            return ['found' => false];
        }
        if (! $res->successful() || ! $res->json('status')) {
            return null;
        }

        return ['found' => true, 'status' => $res->json('data.status'), 'transfer_code' => $res->json('data.transfer_code'), 'reason' => $res->json('data.reason')];
    }

    /** Webhook signature check: HMAC SHA512 of the raw body with the secret key. */
    public function validSignature(string $body, ?string $signature): bool
    {
        $secret = $this->secret();

        return $secret && $signature && hash_equals(hash_hmac('sha512', $body, $secret), $signature);
    }

    // ----- Collecting payments (Paystack Checkout) -----

    /** @return array{ok: bool, authorization_url?: string, message?: string} */
    public function initializeTransaction(array $body): array
    {
        try {
            $res = $this->client()->post('/transaction/initialize', $body);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Paystack could not be reached.'];
        }
        if ($res->successful() && $res->json('status')) {
            return ['ok' => true, 'authorization_url' => $res->json('data.authorization_url')];
        }

        return ['ok' => false, 'message' => $res->json('message') ?? "Paystack answered {$res->status()}."];
    }

    /** @return array{status: string, amount: int, currency: string, channel: ?string, paid_at: ?string, gateway_response: ?string}|null  null when Paystack cannot be reached */
    public function verifyTransaction(string $reference): ?array
    {
        try {
            $res = $this->client()->get('/transaction/verify/'.rawurlencode($reference));
        } catch (Throwable $e) {
            return null;
        }
        if (! $res->successful() || ! $res->json('status')) {
            return $res->status() === 400 || $res->status() === 404 ? ['status' => 'abandoned', 'amount' => 0, 'currency' => 'NGN', 'channel' => null, 'paid_at' => null, 'gateway_response' => $res->json('message')] : null;
        }
        $d = $res->json('data');

        return ['status' => $d['status'] ?? 'pending', 'amount' => (int) ($d['amount'] ?? 0), 'currency' => $d['currency'] ?? 'NGN', 'channel' => $d['channel'] ?? null,
            'paid_at' => $d['paid_at'] ?? null, 'gateway_response' => $d['gateway_response'] ?? null];
    }
}
