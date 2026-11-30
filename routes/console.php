<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('installments:roll-overdue-due')
    ->daily()
    ->withoutOverlapping();

Schedule::command('customers:recompute-risk')
    ->dailyAt('02:30')
    ->withoutOverlapping();

// Field change webhooks: retries unsent events and prunes old ones. No-op unless FIELD_WEBHOOK_ENABLED=true.
// Needs the server cron `* * * * * php artisan schedule:run` (docs/field-api/README.md).
Schedule::command('field-webhook:dispatch')
    ->everyMinute()
    ->withoutOverlapping();
