<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RegistrationIpControls;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RegistrationIpControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_registrations_escalate_and_only_a_manual_release_lifts_a_permanent_block(): void
    {
        $ip = '192.0.2.50';
        $request = Request::create('/register', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $controls = app(RegistrationIpControls::class);
        $register = fn () => $controls->register($request, fn () => User::factory()->create(), 'test');
        $this->freezeTime();

        foreach ([1 => 24, 2 => 168, 3 => null] as $offense => $hours) {
            $register();
            $register();

            try {
                $register();
                $this->fail('Registration was allowed from a blocked IP.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(429, $exception->getStatusCode());
                $this->assertSame($hours === null ? null : (string) ($hours * 3600), $exception->getHeaders()['Retry-After'] ?? null);
            }

            $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'offenses' => $offense, 'permanent' => $hours === null]);

            if ($hours !== null) {
                $this->travel($hours)->hours();
            }
        }

        $this->assertDatabaseCount('portal_registration_events', 6);
        $this->travel(30)->days();
        $this->assertTrue($controls->activeBlocks()->where('ip', $ip)->exists());

        $controls->unblock($ip, 1);
        $register();
        $this->assertFalse($controls->activeBlocks()->where('ip', $ip)->exists());
        $register();
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'offenses' => 4, 'permanent' => true]);
    }
    public function test_only_an_admin_can_review_and_release_a_block_in_the_panel(): void
    {
        $ip = '192.0.2.60';
        DB::table('registration_ip_blocks')->insert(['ip' => $ip, 'offenses' => 3, 'permanent' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/register')->assertTooManyRequests();
        $this->get('/login')->assertOk();

        $index = route('admin.registration-ips.index');
        $destroy = route('admin.registration-ips.destroy');
        $this->get($index)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->delete($destroy, ['ip' => $ip])->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        $this->get($index)->assertOk()->assertSee($ip);
        $this->delete($destroy, ['ip' => $ip])->assertRedirect($index);
        $this->assertDatabaseHas('registration_ip_blocks', ['ip' => $ip, 'offenses' => 3, 'permanent' => false]);
    }

}
