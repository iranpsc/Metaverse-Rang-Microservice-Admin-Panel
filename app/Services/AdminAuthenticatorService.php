<?php

namespace App\Services;

use App\Models\Admin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

class AdminAuthenticatorService
{
    public function __construct(private readonly Google2FA $totp) {}

    public function isEnrolled(Admin $admin): bool
    {
        return $admin->getRawOriginal('authenticator_secret') !== null;
    }

    public function beginEnrollment(Admin $admin): string
    {
        abort_if($this->isEnrolled($admin), 409, 'برنامه رمزساز قبلاً فعال شده است.');

        $secret = $this->totp->generateSecretKey();
        Cache::put($this->setupKey($admin), Crypt::encryptString($secret), now()->addMinutes(10));

        return $this->totp->getQRCodeUrl('Metarang Admin', $admin->email, $secret);
    }

    public function completeEnrollment(Admin $admin, #[\SensitiveParameter] string $code): void
    {
        abort_if($this->isEnrolled($admin), 409, 'برنامه رمزساز قبلاً فعال شده است.');
        $this->recordAttempt($admin);

        $encryptedSecret = Cache::get($this->setupKey($admin));

        if ($encryptedSecret === null) {
            throw ValidationException::withMessages([
                'authenticator_code' => 'زمان راه‌اندازی پایان یافته است. دوباره شروع کنید.',
            ]);
        }

        $counter = $this->verifyCode($encryptedSecret, $code);
        $updated = Admin::query()
            ->whereKey($admin->id)
            ->whereNull('authenticator_secret')
            ->update([
                'authenticator_secret' => $encryptedSecret,
                'authenticator_last_counter' => $counter,
            ]);

        abort_unless($updated === 1, 409, 'برنامه رمزساز قبلاً فعال شده است.');
        Cache::forget($this->setupKey($admin));
    }

    public function confirm(Admin $admin, #[\SensitiveParameter] string $code): void
    {
        $this->recordAttempt($admin);

        if (! $this->isEnrolled($admin)) {
            throw ValidationException::withMessages([
                'authenticator_code' => 'ابتدا برنامه رمزساز را در پروفایل فعال کنید.',
            ]);
        }

        $previousCounter = $admin->authenticator_last_counter;
        $counter = $this->verifyCode($admin->getRawOriginal('authenticator_secret'), $code, $previousCounter);

        $updated = Admin::query()
            ->whereKey($admin->id)
            ->where('authenticator_last_counter', $previousCounter)
            ->update(['authenticator_last_counter' => $counter]);

        if ($updated !== 1) {
            $this->invalidCode();
        }
    }

    private function verifyCode(
        #[\SensitiveParameter] string $encryptedSecret,
        #[\SensitiveParameter] string $code,
        ?int $previousCounter = null,
    ): int {
        $counter = $this->totp->verifyKeyNewer(
            Crypt::decryptString($encryptedSecret),
            $code,
            $previousCounter ?? 0,
            0,
            intdiv(now()->timestamp, 30),
        );

        if ($counter === false) {
            $this->invalidCode();
        }

        return $counter;
    }

    private function invalidCode(): never
    {
        throw ValidationException::withMessages([
            'authenticator_code' => 'کد برنامه رمزساز نامعتبر، منقضی یا قبلاً استفاده شده است.',
        ]);
    }

    private function recordAttempt(Admin $admin): void
    {
        $key = 'admin-authenticator:'.$admin->id;
        $attempts = Cache::lock($key.':lock', 5)->get(fn () => RateLimiter::hit($key, 60));

        abort_if($attempts === false || $attempts > 5, 429, 'تعداد تلاش‌ها بیش از حد مجاز است. کمی صبر کنید و دوباره تلاش کنید.');
    }

    private function setupKey(Admin $admin): string
    {
        return 'admin.authenticator.setup.'.$admin->id;
    }
}
