<?php

use App\Jobs\CheckOperationalAlertsJob;
use App\Jobs\ExpirePendingQrisPaymentsJob;
use App\Jobs\SendDailySalesDigestJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new ExpirePendingQrisPaymentsJob)
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new CheckOperationalAlertsJob)
    ->everyMinute()
    ->withoutOverlapping();

Schedule::job(new SendDailySalesDigestJob)
    ->dailyAt('22:30')
    ->timezone((string) config('app.timezone', 'Asia/Jakarta'))
    ->withoutOverlapping();
