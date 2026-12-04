<?php

namespace App\Providers;

use App\Models\AiGeneration;
use App\Models\Question;
use App\Models\Scopes\SubAdminReleasedContentScope;
use App\Observers\AiGenerationObserver;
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
        Question::addGlobalScope(new SubAdminReleasedContentScope);
        AiGeneration::addGlobalScope(new SubAdminReleasedContentScope);
        Vite::prefetch(concurrency: 3);
    }
}
