<?php

namespace Tests\Feature;

use App\Services\RegistrationPressure;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Log;
use Tests\RefreshDatabase;
use Tests\TestCase;

class RegistrationPressureTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejected_attempts_trigger_a_temporary_block_and_escalate_on_recurrence(): void
    {
        Log::spy();
        $pressure = app(RegistrationPressure::class);
        $ip = '192.0.2.85';
        $request = Request::create('/register', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $this->freezeTime();

        foreach ([3600, 86400] as $duration) {
            for ($attempt = 1; $attempt <= 10; $attempt++) {
                try {
                    $pressure->rejectThrottled($request, ['Retry-After' => '30']);
                    $this->fail('The rejected request did not return HTTP 429.');
                } catch (ThrottleRequestsException $exception) {
                    $this->assertSame(429, $exception->getStatusCode());
                    $this->assertSame((string) ($attempt === 10 ? $duration : 30), $exception->getHeaders()['Retry-After']);
                }
            }

            try {
                $pressure->rejectIfCoolingDown($ip);
                $this->fail('The IP was allowed during the cooldown.');
            } catch (ThrottleRequestsException $exception) {
                $this->assertSame((string) $duration, $exception->getHeaders()['X-Registration-Cooldown']);
            }

            $pressure->rejectIfCoolingDown('192.0.2.86');
            $this->travel($duration)->seconds();
            $pressure->rejectIfCoolingDown($ip);
        }

        Log::shouldHaveReceived('warning')->twice();
    }
}
