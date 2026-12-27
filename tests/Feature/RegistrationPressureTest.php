<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RegistrationIpControls;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RegistrationPressureTest extends TestCase
{
    use RefreshDatabase;

    public function test_ten_throttled_registration_requests_create_one_permanent_database_block(): void
    {
        Log::spy();
        $ip = '192.0.2.85';
        $this->freezeTime();

        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        // The ordinary per-hour limit is three requests. Invalid requests
        // exercise the real registration route without creating any accounts.
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->postJson('/register')->assertUnprocessable();
        }

        for ($attempt = 1; $attempt <= 9; $attempt++) {
            $this->postJson('/register')->assertTooManyRequests()->assertHeader('Retry-After');
        }

        $this->assertDatabaseMissing('registration_ip_blocks', ['ip' => $ip, 'permanent' => true]);
        $this->postJson('/register')->assertTooManyRequests()->assertHeaderMissing('Retry-After');
        $this->assertDatabaseHas('registration_ip_blocks', [
            'ip' => $ip,
            'offenses' => 1,
            'expires_at' => null,
            'permanent' => true,
        ]);

        // Subsequent registration attempts do not create new offenses or alerts.
        $this->postJson('/register')->assertTooManyRequests()->assertHeaderMissing('Retry-After');
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'offenses' => 1]);

        $this->travel(30)->days();
        Cache::flush();
        app(RegistrationIpControls::class)->prune();
        $this->postJson('/register')->assertTooManyRequests()->assertHeaderMissing('Retry-After');
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'permanent' => true]);

        // Only registration is denied, and unrelated addresses remain unaffected.
        $this->get('/login')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.86'])
            ->postJson('/register')->assertUnprocessable();
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context) => $message === 'Registration permanently blocked after repeated rejected attempts'
                && $context['ip'] === $ip && $context['permanent'] === true
        )->once();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->delete(route('admin.registration-ips.destroy'), ['ip' => $ip])
            ->assertRedirect(route('admin.registration-ips.index'));
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'permanent' => false, 'expires_at' => null]);
        $this->app['auth']->logout();
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/register')->assertUnprocessable();
    }

    public function test_rejected_attempts_outside_the_window_do_not_create_a_block(): void
    {
        $this->freezeTime();
        $ip = '192.0.2.87';
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/register')->assertUnprocessable();
        }
        for ($i = 0; $i < 9; $i++) {
            $this->postJson('/register')->assertTooManyRequests();
        }

        $this->travel(16)->minutes();
        $this->postJson('/register')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertDatabaseMissing('registration_ip_blocks', ['ip' => $ip, 'permanent' => true]);
    }

    public function test_an_active_legacy_cooldown_is_promoted_but_an_expired_one_is_not(): void
    {
        $this->freezeTime();
        $ip = '192.0.2.88';
        Cache::put('registration-cooldown:'.$ip, now()->addHour()->timestamp, 3600);
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/register')->assertTooManyRequests()->assertHeaderMissing('Retry-After');
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'permanent' => true, 'expires_at' => null]);

        $expired = '192.0.2.89';
        Cache::put('registration-cooldown:'.$expired, now()->subSecond()->timestamp, 3600);
        $this->withServerVariables(['REMOTE_ADDR' => $expired])
            ->postJson('/register')->assertUnprocessable();
        $this->assertDatabaseMissing('registration_ip_blocks', ['ip' => $expired, 'permanent' => true]);
    }

    public function test_admin_release_clears_legacy_cooldown_and_rejected_counter(): void
    {
        $ip = '192.0.2.90';
        $controls = app(RegistrationIpControls::class);
        $controls->blockPermanently($ip);
        Cache::put('registration-cooldown:'.$ip, now()->addHour()->timestamp, 3600);
        Cache::put('registration-cooldown-history:'.$ip, true, 3600);
        RateLimiter::hit('registration-rejected:'.$ip, 900);

        $controls->unblock($ip, 1);

        $this->assertFalse(Cache::has('registration-cooldown:'.$ip));
        $this->assertFalse(Cache::has('registration-cooldown-history:'.$ip));
        $this->assertSame(0, RateLimiter::attempts('registration-rejected:'.$ip));
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/register')->assertUnprocessable();
    }

    public function test_manual_permanent_block_command_is_idempotent_and_validates_ip(): void
    {
        $ip = '2001:db8::1';
        $this->artisan('registration:block-ip', ['ip' => '2001:0db8:0:0:0:0:0:1'])->assertSuccessful();
        $this->artisan('registration:block-ip', ['ip' => $ip])->assertSuccessful();
        $this->assertDatabaseHas('registration_ip_blocks', [
            'ip' => $ip, 'offenses' => 1, 'expires_at' => null, 'permanent' => true,
        ]);
        $this->artisan('registration:block-ip', ['ip' => 'not-an-ip'])->assertFailed();
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/register')->assertTooManyRequests();
    }
}
