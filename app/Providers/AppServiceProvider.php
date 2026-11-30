<?php

namespace App\Providers;

use App\Services\Biometrics\FaceMatcher;
use App\Services\Biometrics\FingerprintMatcher;
use App\Services\Biometrics\HttpFaceMatcher;
use App\Services\Biometrics\HttpFingerprintMatcher;
use App\Services\Biometrics\NullFaceMatcher;
use App\Services\Biometrics\NullFingerprintMatcher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use App\Support\Uploads;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FaceMatcher::class, fn () => config('bsguss.face.driver') === 'http' ? new HttpFaceMatcher : new NullFaceMatcher);
        $this->app->bind(FingerprintMatcher::class, fn () => config('bsguss.fingerprint.driver') === 'http' ? new HttpFingerprintMatcher : new NullFingerprintMatcher);
    }

    public function boot(): void
    {
        // Laravel's default "The file failed to upload." hides the cause. Name it instead.
        Validator::replacer('uploaded', function ($message, $attribute) {
            $file = request()->file($attribute);

            return $file instanceof UploadedFile ? Uploads::message($file) : $message;
        });

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
        // Stops scraping the register by guessing exam numbers, and OTP brute force.
        RateLimiter::for('sensitive', fn (Request $r) => [
            Limit::perMinute(5)->by('min:'.$r->ip()),
            Limit::perHour(30)->by('hour:'.$r->ip()),
        ]);
        RateLimiter::for('login', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.$r->input('phone', $r->input('login'))));
    }
}
