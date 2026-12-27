<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class RegistrationPressure
{
    private const REJECTED_THRESHOLD = 10;

    private const REJECTED_WINDOW_SECONDS = 900;

    public function __construct(private RegistrationIpControls $controls) {}

    public function rejectThrottled(Request $request, array $headers): Response
    {
        $ip = RegistrationIpControls::normalize($request->ip());

        if ($ip !== null && RateLimiter::hit('registration-rejected:'.$ip, self::REJECTED_WINDOW_SECONDS) >= self::REJECTED_THRESHOLD) {
            $this->blockAndReject($ip);
        }

        throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
    }

    /**
     * Upgrade an active cooldown left by the former temporary-block policy.
     * Expired cooldowns do not retroactively ban an otherwise unblocked IP.
     */
    public function rejectIfCoolingDown(string $ip): void
    {
        if ((int) Cache::get('registration-cooldown:'.$ip) > now()->timestamp) {
            $this->blockAndReject($ip);
        }
    }

    private function blockAndReject(string $ip): never
    {
        // The database is authoritative: the ban survives cache eviction,
        // process restart and expiration of the rate limiter window.
        $created = $this->controls->blockPermanently($ip);

        Cache::forget('registration-cooldown:'.$ip);
        Cache::forget('registration-cooldown-history:'.$ip);
        RateLimiter::clear('registration-rejected:'.$ip);

        if ($created) {
            Log::warning('Registration permanently blocked after repeated rejected attempts', [
                'ip' => $ip,
                'permanent' => true,
                'threshold' => self::REJECTED_THRESHOLD,
                'window_seconds' => self::REJECTED_WINDOW_SECONDS,
            ]);
            rescue(function () use ($ip): void {
                $recipients = User::query()->whereHas('role', fn ($query) => $query->where('slug', Role::ADMIN))->pluck('email');
                foreach ($recipients as $email) {
                    Mail::raw("IP: {$ip}\nIntentos rechazados: 10 en 15 minutos.\nBloqueo: PERMANENTE (sin caducidad; requiere desbloqueo administrativo).", function ($message) use ($email): void {
                        $message->to($email)->subject('Micalme: registro bloqueado por intentos repetidos');
                    });
                }
            });
        }

        abort(429, 'Registration blocked.');
    }
}
