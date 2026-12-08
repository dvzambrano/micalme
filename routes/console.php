<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('database:backup')->dailyAt('03:15')->withoutOverlapping(30);

\Illuminate\Support\Facades\Schedule::call(fn () => app(\App\Services\RegistrationIpControls::class)->prune())->daily();
