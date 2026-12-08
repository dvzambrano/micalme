<?php

namespace App\Http\Middleware;

use App\Services\RegistrationIpControls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectBlockedRegistrationIp
{
    public function __construct(private RegistrationIpControls $controls) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = RegistrationIpControls::normalize($request->ip());
        if ($ip !== null) {
            $this->controls->rejectIfBlocked($ip);
        }

        return $next($request);
    }
}
