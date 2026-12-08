<?php

namespace App\Providers;

use App\Services\RegistrationIpControls;
use App\Services\RegistrationPressure;
use App\Listeners\ForwardTronDealerServiceWebhook;
use Dvzambrano\TronDealer\Events\TronDealerDepositConfirmed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Visor de logs (/logs): solo administradores autenticados. El paquete
        // dvzambrano/filesystem lee este middleware al cargar sus rutas; se
        // fija aquí con la notación de punto para no pisar el resto de su config.
        // 2fa va antes que admin: un admin con 2FA activo debe verificar el código.
        config(['filesystem.logs.middleware' => ['auth', '2fa', 'admin']]);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(MessageSending::class, $this->suppressHardBouncedRecipients(...));

        RateLimiter::for('registration', function (Request $request): array {
            $ip = RegistrationIpControls::normalize($request->ip());

            $onRejected = app(RegistrationPressure::class)->rejectThrottled(...);

            return [
                Limit::perHour(3)->by('registration-hour:'.$ip)->response($onRejected),
                Limit::perDay(4)->by('registration-day:'.$ip)->response($onRejected),
            ];
        });

        RateLimiter::for('contact', fn (Request $request): array => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perHour(30)->by('global'),
        ]);

        Event::listen(TronDealerDepositConfirmed::class, ForwardTronDealerServiceWebhook::class);
    }

    private function suppressHardBouncedRecipients(MessageSending $event): ?bool
    {
        $path = config('mail.hard_bounce_file', '/var/lib/mical-mail-safety/hard-bounces.json');
        $json = is_readable($path) ? @file_get_contents($path) : false;
        $suppressed = $json === false ? null : json_decode($json, true);

        if (! is_array($suppressed) || $suppressed === []) {
            return null;
        }

        $keepRecipient = static fn (Address $address): bool => ! isset(
            $suppressed[hash('sha256', strtolower($address->getAddress()))]
        );
        $message = $event->message;
        $to = array_values(array_filter($message->getTo(), $keepRecipient));
        $cc = array_values(array_filter($message->getCc(), $keepRecipient));
        $bcc = array_values(array_filter($message->getBcc(), $keepRecipient));

        if ($to === [] && $cc === [] && $bcc === []) {
            return false;
        }

        $message->to(...$to)->cc(...$cc)->bcc(...$bcc);

        return null;
    }
}
