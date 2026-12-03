<?php

namespace App\Providers;

use App\Listeners\ForwardTronDealerServiceWebhook;
use Dvzambrano\TronDealer\Events\TronDealerDepositConfirmed;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('contact', fn (Request $request): array => [
            Limit::perMinute(5)->by('ip:'.$request->ip()),
            Limit::perHour(30)->by('global'),
        ]);

        Event::listen(TronDealerDepositConfirmed::class, ForwardTronDealerServiceWebhook::class);
    }
}
