<?php

namespace App\Console\Commands;

use App\Services\RegistrationIpControls;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BlockRegistrationIp extends Command
{
    protected $signature = 'registration:block-ip {ip : IP address to block from registration}';

    protected $description = 'Permanently block an IP from portal registration (administrators can release it)';

    public function handle(RegistrationIpControls $controls): int
    {
        $ip = RegistrationIpControls::normalize((string) $this->argument('ip'));
        if ($ip === null) {
            $this->error('Invalid IP address.');

            return self::FAILURE;
        }

        if ($controls->blockPermanently($ip)) {
            Log::notice('Portal registration IP manually blocked permanently', ['ip' => $ip]);
        }

        $this->info("Registration permanently blocked for {$ip}.");

        return self::SUCCESS;
    }
}
