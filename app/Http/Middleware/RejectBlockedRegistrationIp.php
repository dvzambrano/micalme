<?php

namespace App\Http\Middleware;

use App\Services\RegistrationIpControls;
use App\Services\RegistrationPressure;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectBlockedRegistrationIp
{
    public function __construct(private RegistrationIpControls $controls, private RegistrationPressure $pressure) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = RegistrationIpControls::normalize($request->ip());
        if ($ip !== null) {
            $this->controls->rejectIfBlocked($ip);
            $this->pressure->rejectIfCoolingDown($ip);
        }

        return $next($request);
    }
}
