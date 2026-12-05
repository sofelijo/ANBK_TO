<?php

use App\Services\PeakTrafficAccess;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ai:poll-image-batches')->everyFiveMinutes()->skip(fn () => app(PeakTrafficAccess::class)->peakWindow() !== null)->withoutOverlapping();
Schedule::command('attempts:submit-expired')->everyMinute()->withoutOverlapping(5);
Schedule::command('schedules:send-reminders')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('attempts:retry-grading')->everyMinute()->withoutOverlapping(5);

Schedule::command('schools:sync-admin-directory')->hourly()->skip(fn () => app(PeakTrafficAccess::class)->peakWindow() !== null)->withoutOverlapping();
Schedule::command('schools:sync-admin-directory')->dailyAt('12:35')->timezone('Asia/Jakarta')->withoutOverlapping();
