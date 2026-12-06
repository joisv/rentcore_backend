<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('rentcore:check-overdue-rentals --grace-minutes=60')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('bookings:process-no-show')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('bookings:process-late-pickups')->everyFiveMinutes()->withoutOverlapping();

