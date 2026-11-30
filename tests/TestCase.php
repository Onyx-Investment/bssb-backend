<?php

namespace Tests;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** In testing, every OTP is 111111 (see OtpService). */
    protected const OTP = '111111';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed([DatabaseSeeder::class, DemoSeeder::class]);
        \App\Support\Normalizer::resetCaches();
    }

    protected function staff(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    protected function asStaff(string $email): static
    {
        return $this->actingAs($this->staff($email), 'sanctum');
    }

    /** A small valid JPEG with a face-sized image, base64 data URL. */
    protected function jpeg(int $seed = 1): string
    {
        $img = imagecreatetruecolor(320, 320);
        for ($i = 0; $i < 400; $i++) {
            $c = imagecolorallocate($img, ($i * 7 + $seed * 13) % 255, ($i * 3) % 255, ($i * 11) % 255);
            imagefilledellipse($img, ($i * 37) % 320, ($i * 53) % 320, 20, 20, $c);
        }
        ob_start();
        imagejpeg($img, null, 90);

        return 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
    }
}
