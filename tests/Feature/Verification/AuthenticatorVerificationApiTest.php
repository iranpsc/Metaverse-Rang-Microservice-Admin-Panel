<?php

namespace Tests\Feature\Verification;

use App\Models\Admin;
use App\Services\AdminAuthenticatorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\ActsAsSuperAdmin;
use Tests\Concerns\CreatesVerificationApiSchema;
use Tests\TestCase;

class AuthenticatorVerificationApiTest extends TestCase
{
    use ActsAsSuperAdmin;
    use CreatesVerificationApiSchema;

    private const SETUP = '/api/profile/authenticator';

    private const SESSION = '/api/phone-verification/confirm';

    private const STATUS = '/api/phone-verification/status';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpVerificationApiSchema();
        $migration = require database_path('migrations/2026_11_30_000001_add_authenticator_to_admins_table.php');
        $migration->up();

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    }

    public function test_authenticator_enrollment_requires_authentication_and_a_verified_session_in_production(): void
    {
        $this->postJson(self::SETUP)->assertUnauthorized();
        $this->postJson(self::SETUP.'/confirm')->assertUnauthorized();

        $this->withProductionEnvironment(function () {
            $this->actingAsSuperAdmin();

            $this->postJson(self::SETUP)->assertStatus(423);
            $this->postJson(self::SETUP.'/confirm')->assertStatus(423);
        });
    }

    public function test_admin_can_enroll_and_use_authenticator_to_retry_a_protected_write_without_sms(): void
    {
        Notification::fake();
        $this->freezeTime();

        $this->withProductionEnvironment(function () {
            $admin = $this->actingAsSuperAdmin();
            $this->getJson(self::STATUS)->assertJsonPath('data.authenticator_enrolled', false);
            $secret = $this->enrollUsingSmsSession($admin);

            $freshAdmin = $admin->fresh();
            $storedSecret = $freshAdmin->getRawOriginal('authenticator_secret');
            $this->assertNotSame($secret, $storedSecret);
            $this->assertSame($secret, Crypt::decryptString($storedSecret));
            $this->assertArrayNotHasKey('authenticator_secret', $freshAdmin->toArray());

            $admin->refresh();
            $this->getJson(self::STATUS)->assertJsonPath('data.authenticator_enrolled', true);
            $this->postJson(self::SETUP)->assertConflict();
            $this->postJson(self::SETUP.'/confirm', ['authenticator_code' => $this->currentCode($secret)])
                ->assertConflict();

            $this->travel(16)->minutes();
            $profile = ['name' => 'Authenticator Verified Admin'];
            $this->putJson('/api/profile/info', $profile)->assertStatus(423);

            $code = $this->currentCode($secret);
            $this->confirmSession($code)->assertOk()
                ->assertJsonPath('data.verified', true)
                ->assertJsonPath('data.duration_minutes', 20)
                ->assertJsonPath('data.remaining_seconds', 1200);

            $this->putJson('/api/profile/info', $profile)->assertOk();
            $this->assertSame($profile['name'], $admin->fresh()->name);

            $admin->refresh();
            $this->confirmSession($code)->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');
            $this->travel(21)->minutes();
            $this->putJson('/api/profile/info', ['name' => 'Expired'])->assertStatus(423);
        });

        Notification::assertNothingSent();
    }

    public function test_only_one_confirmation_can_consume_a_code_when_both_read_the_same_counter(): void
    {
        $this->freezeTime();
        $admin = $this->actingAsSuperAdmin();
        $secret = $this->enrollUsingSmsSession($admin);
        $this->travel(30)->seconds();

        $firstRequestAdmin = $admin->fresh();
        $secondRequestAdmin = $admin->fresh();
        $code = $this->currentCode($secret);
        $authenticator = app(AdminAuthenticatorService::class);

        $authenticator->confirm($firstRequestAdmin, $code);

        $this->assertSame(intdiv(now()->timestamp, 30), $admin->fresh()->authenticator_last_counter);
        $this->assertThrows(
            fn () => $authenticator->confirm($secondRequestAdmin, $code),
            ValidationException::class,
        );
    }

    public function test_setup_code_is_required_and_pending_enrollment_expires(): void
    {
        $this->freezeTime();
        $this->actingAsSuperAdmin();

        $secret = $this->beginEnrollment();
        $this->postJson(self::SETUP.'/confirm', ['authenticator_code' => 'bad'])
            ->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');

        $this->travel(11)->minutes();
        $this->postJson(self::SETUP.'/confirm', ['authenticator_code' => $this->currentCode($secret)])
            ->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');
        $this->getJson(self::STATUS)->assertJsonPath('data.authenticator_enrolled', false);
    }

    public function test_unenrolled_admin_cannot_use_authenticator_and_attempts_are_rate_limited(): void
    {
        $this->withProductionEnvironment(function () {
            $this->actingAsSuperAdmin();

            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->confirmSession('000001')->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');
            }

            $this->confirmSession('000001')->assertTooManyRequests();
            $this->getJson(self::STATUS)->assertJsonPath('data.verified', false);
        });
    }

    public function test_authenticator_rejects_a_code_at_the_start_of_the_next_interval(): void
    {
        $this->travelTo(now()->startOfMinute());

        $this->withProductionEnvironment(function () {
            $admin = $this->actingAsSuperAdmin();
            $secret = $this->enrollUsingSmsSession($admin);
            $admin->refresh();
            $this->confirmSession($this->currentCode($secret))
                ->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');

            $this->travel(15)->minutes();
            $expiredCode = $this->currentCode($secret);
            $this->travel(30)->seconds();
            $currentCode = $this->currentCode($secret);

            // Consecutive intervals can independently generate the same digits.
            while ($expiredCode === $currentCode) {
                $this->travel(30)->seconds();
                $expiredCode = $currentCode;
                $currentCode = $this->currentCode($secret);
            }

            $this->confirmSession($expiredCode)
                ->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');
            $this->getJson(self::STATUS)->assertJsonPath('data.verified', false);
            $this->confirmSession($currentCode)->assertOk()->assertJsonPath('data.verified', true);
        });
    }

    public function test_authenticator_does_not_accept_an_sms_code_or_consume_it(): void
    {
        $this->freezeTime();
        $this->withProductionEnvironment(function () {
            $admin = $this->actingAsSuperAdmin();
            $secret = $this->enrollUsingSmsSession($admin);
            $admin->refresh();
            $this->travel(15)->minutes();

            // Pick an SMS code different from the authenticator's current window.
            $totp = app(Google2FA::class);
            $counter = intdiv(now()->timestamp, 30);
            $window = array_map(fn ($step) => $totp->oathTotp($secret, $step), range($counter - 1, $counter + 1));
            $smsCode = (string) collect(range(100000, 100003))->first(fn ($code) => ! in_array((string) $code, $window, true));
            $this->seedVerificationCode($admin, $smsCode);

            $this->confirmSession($smsCode)->assertUnprocessable()->assertJsonValidationErrors('authenticator_code');
            $this->assertTrue(Cache::has('verify.code.'.$admin->id));
            $this->getJson(self::STATUS)->assertJsonPath('data.verified', false);
        });
    }

    private function enrollUsingSmsSession(Admin $admin): string
    {
        $this->seedVerificationCode($admin);
        $this->postJson(self::SESSION, ['method' => 'sms', 'phone_verification' => '123456', 'duration_minutes' => 15])
            ->assertOk();

        $secret = $this->beginEnrollment();
        $this->postJson(self::SETUP.'/confirm', ['authenticator_code' => $this->currentCode($secret)])->assertOk();

        return $secret;
    }

    private function beginEnrollment(): string
    {
        $response = $this->postJson(self::SETUP)->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
        parse_str(parse_url($response->json('data.provisioning_uri'), PHP_URL_QUERY), $query);

        return $query['secret'];
    }

    private function currentCode(string $secret): string
    {
        return app(Google2FA::class)->oathTotp($secret, intdiv(now()->timestamp, 30));
    }

    private function confirmSession(string $code): TestResponse
    {
        return $this->postJson(self::SESSION, [
            'method' => 'authenticator',
            'authenticator_code' => $code,
            'duration_minutes' => 20,
        ]);
    }
}
