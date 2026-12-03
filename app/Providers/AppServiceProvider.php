<?php

namespace App\Providers;

use App\Models\AiGeneration;
use App\Observers\AiGenerationObserver;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        AiGeneration::observe(AiGenerationObserver::class);
        Vite::prefetch(concurrency: 3);

        Event::listen(DiagnosingHealth::class, function (): void {
            if (! config('app.healthcheck_data_stores')) {
                return;
            }

            try {
                DB::select('SELECT 1');
                Redis::connection()->ping();
            } catch (\Throwable $exception) {
                report($exception);

                // The health response must never expose connection details.
                throw new \RuntimeException('Data services unavailable.');
            }
        });
    }
}
