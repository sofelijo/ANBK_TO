<?php

namespace App\Providers;

use App\Models\AiGeneration;
use App\Models\Question;
use App\Models\Scopes\SubAdminReleasedContentScope;
use App\Models\User;
use App\Observers\AiGenerationObserver;
use App\Services\NotificationSummary;
use App\Services\PeakTrafficAccess;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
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
        Queue::looping(function (Looping $event) {
            // Pause before reserving a job: retries and queued work remain intact.
            return app(PeakTrafficAccess::class)->pauseBackgroundQueue($event->connectionName, $event->queue) ? false : null;
        });
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'database' && $event->notifiable instanceof User) {
                app(NotificationSummary::class)->forget($event->notifiable->id);
            }
        });
        AiGeneration::observe(AiGenerationObserver::class);
        Question::addGlobalScope(new SubAdminReleasedContentScope);
        AiGeneration::addGlobalScope(new SubAdminReleasedContentScope);
        Vite::prefetch(concurrency: 3);
    }
}
