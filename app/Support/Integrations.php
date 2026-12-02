<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * SMS switch and Paystack keys, set by the super admin in Settings → SMS and Paystack.
 * Keys are stored encrypted with the app key; a key saved here takes the place of the one in .env.
 */
class Integrations
{
    /** Purposes that count as verification codes (needed to register, activate a record or reset a password). */
    public const CODE_PURPOSES = ['otp'];

    public static function sms(): array
    {
        $s = (array) Settings::get('sms', []);

        return ['enabled' => (bool) ($s['enabled'] ?? true), 'codes_when_disabled' => (bool) ($s['codes_when_disabled'] ?? true)];
    }

    public static function saveSms(bool $enabled, bool $codesWhenDisabled): array
    {
        Settings::put('sms', ['enabled' => $enabled, 'codes_when_disabled' => $codesWhenDisabled]);

        return self::sms();
    }

    /** Whether a message for this purpose should go out now. */
    public static function smsAllowed(?string $purpose): bool
    {
        $s = self::sms();

        return $s['enabled'] || ($s['codes_when_disabled'] && in_array($purpose, self::CODE_PURPOSES, true));
    }

    public static function paystackSecret(): ?string
    {
        return self::decrypt(Settings::get('paystack', [])['secret'] ?? null) ?: (config('services.paystack.secret') ?: null);
    }

    public static function paystackPublic(): ?string
    {
        return (Settings::get('paystack', [])['public'] ?? null) ?: (config('services.paystack.public') ?: null);
    }

    /** Where the secret key in use comes from: settings, env or none. */
    public static function paystackSource(): string
    {
        return self::decrypt(Settings::get('paystack', [])['secret'] ?? null) ? 'settings' : (config('services.paystack.secret') ? 'env' : 'none');
    }

    /** Save keys. A null secret keeps the saved one; an empty string removes it (falls back to .env). */
    public static function savePaystack(?string $secret, ?string $public): void
    {
        $cur = (array) Settings::get('paystack', []);
        if ($secret !== null) {
            $cur['secret'] = $secret === '' ? null : Crypt::encryptString($secret);
        }
        if ($public !== null) {
            $cur['public'] = $public === '' ? null : $public;
        }
        Settings::put('paystack', $cur);
        Cache::forget('paystack.banks');
    }

    /** Whether approved bank schedules may be paid through Paystack Transfers. Off until the super admin turns it on. */
    public static function transfersEnabled(): bool
    {
        return (bool) (Settings::get('paystack', [])['transfers_enabled'] ?? false);
    }

    public static function setTransfersEnabled(bool $on): void
    {
        $cur = (array) Settings::get('paystack', []);
        $cur['transfers_enabled'] = $on;
        Settings::put('paystack', $cur);
    }

    public static function mask(?string $key): ?string
    {
        if (! $key) {
            return null;
        }
        $prefix = preg_match('/^(sk|pk)_(live|test)_/', $key, $m) ? $m[0] : substr($key, 0, 3);

        return $prefix.str_repeat('•', 8).substr($key, -4);
    }

    public static function mode(?string $key): ?string
    {
        return $key ? (str_contains($key, '_live_') ? 'live' : (str_contains($key, '_test_') ? 'test' : null)) : null;
    }

    private static function decrypt(?string $v): ?string
    {
        if (! $v) {
            return null;
        }
        try {
            return Crypt::decryptString($v);
        } catch (Throwable) {
            return null; // Saved with another APP_KEY: treat as not set.
        }
    }
}
