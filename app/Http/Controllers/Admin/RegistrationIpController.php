<?php

namespace App\Http\Controllers\Admin;

use App\Services\RegistrationIpControls;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class RegistrationIpController extends Controller
{
    public function __construct(private RegistrationIpControls $controls) {}

    public function index(): View
    {
        return view('admin.registration-ips', [
            'blocks' => $this->controls->activeBlocks()->orderByDesc('permanent')->orderBy('expires_at')->orderBy('ip')
                ->simplePaginate(25),
        ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $data = $request->validate(['ip' => ['required', 'ip']]);
        $ip = RegistrationIpControls::normalize($data['ip']);
        $this->controls->unblock($ip, $request->user()->id);

        return to_route('admin.registration-ips.index')->with('status', __('registration_ips.unblocked', ['ip' => $ip]));
    }
}
