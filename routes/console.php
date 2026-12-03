<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ai:poll-image-batches')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('attempts:submit-expired')->everyMinute()->withoutOverlapping(5);
Schedule::command('schedules:send-reminders')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('attempts:retry-grading')->everyMinute()->withoutOverlapping(5);

Schedule::command('schools:sync-admin-directory')->hourly()->withoutOverlapping();
