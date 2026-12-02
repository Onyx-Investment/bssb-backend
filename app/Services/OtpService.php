<?php

namespace App\Services;

use App\Models\OtpCode;
use App\Services\Sms\SmsService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class OtpService
{
    public function __construct(private SmsService $sms) {}

    public function send(string $phone, string $purpose): void
    {
        $cfg = config('bsguss.otp');
        $recent = OtpCode::where('phone', $phone)->where('purpose', $purpose)
            ->where('created_at', '>', now()->subSeconds($cfg['resend_seconds']))->exists();
        if ($recent) {
            throw ValidationException::withMessages(['phone' => 'Please wait a minute before requesting another code.']);
        }

        $code = app()->environment('local', 'testing') && config('app.debug')
            ? str_repeat('1', $cfg['length'])
            : str_pad((string) random_int(0, 10 ** $cfg['length'] - 1), $cfg['length'], '0', STR_PAD_LEFT);

        OtpCode::where('phone', $phone)->where('purpose', $purpose)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        OtpCode::create([
            'phone' => $phone,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($cfg['ttl_minutes']),
        ]);

        $this->sms->send($phone, "Your ".\App\Support\Branding::get('abbreviation')." verification code is {$code}. It expires in {$cfg['ttl_minutes']} minutes. Do not share it.", 'otp');
    }

    public function verify(string $phone, string $purpose, string $code): void
    {
        $otp = OtpCode::where('phone', $phone)->where('purpose', $purpose)->whereNull('consumed_at')->latest('id')->first();
        $fail = fn ($m) => throw ValidationException::withMessages(['code' => $m]);

        if (! $otp || $otp->expires_at->isPast()) {
            $fail('The code has expired. Request a new one.');
        }
        if ($otp->attempts >= config('bsguss.otp.max_attempts')) {
            $fail('Too many wrong attempts. Request a new code.');
        }
        if (! Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');
            $fail('The code is not correct.');
        }
        $otp->update(['consumed_at' => now()]);
    }
}
