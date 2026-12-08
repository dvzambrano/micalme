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
    public function rejectThrottled(Request $request, array $headers): Response
    {
        $ip = RegistrationIpControls::normalize($request->ip());

        if ($ip !== null && RateLimiter::hit('registration-rejected:'.$ip, 900) >= 10) {
            $created = Cache::lock('registration-cooldown-lock:'.$ip, 10)->get(function () use ($ip): ?int {
                if ($this->remaining($ip) > 0) {
                    return null;
                }

                $seconds = Cache::has('registration-cooldown-history:'.$ip) ? 86400 : 3600;
                Cache::put('registration-cooldown:'.$ip, now()->timestamp + $seconds, $seconds);
                Cache::put('registration-cooldown-history:'.$ip, true, now()->addWeek());
                RateLimiter::clear('registration-rejected:'.$ip);

                return $seconds;
            });

            if (is_int($created)) {
                Log::warning('Registration temporarily blocked after repeated rejected attempts', [
                    'ip' => $ip,
                    'seconds' => $created,
                    'threshold' => 10,
                    'window_seconds' => 900,
                ]);
                rescue(function () use ($ip, $created): void {
                    $recipients = User::query()->whereHas('role', fn ($query) => $query->where('slug', Role::ADMIN))->pluck('email');
                    foreach ($recipients as $email) {
                        Mail::raw("IP: {$ip}\nIntentos rechazados: 10 en 15 minutos.\nBloqueo: {$created} segundos.", function ($message) use ($email): void {
                            $message->to($email)->subject('Micalme: registro bloqueado por intentos repetidos');
                        });
                    }
                });
                $this->rejectFor($created);
            }

            $this->rejectIfCoolingDown($ip);
        }

        throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
    }

    public function rejectIfCoolingDown(string $ip): void
    {
        $seconds = $this->remaining($ip);
        if ($seconds > 0) {
            $this->rejectFor($seconds);
        }
    }

    private function rejectFor(int $seconds): never
    {
        throw new ThrottleRequestsException('Registration temporarily blocked.', null, [
            'Retry-After' => (string) $seconds,
            'X-Registration-Cooldown' => (string) $seconds,
        ]);
    }

    private function remaining(string $ip): int
    {
        return max(0, (int) Cache::get('registration-cooldown:'.$ip) - now()->timestamp);
    }
}
