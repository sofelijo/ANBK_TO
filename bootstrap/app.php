<?php

use App\Http\Middleware\EnsureOperatorSso;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureStudentSession;
use App\Http\Middleware\EnsureSubAdminReadOnly;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RestrictPeakTrafficAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->trimStrings(except: ['students.*.password']);
        $middleware->appendToPriorityList(StartSession::class, RestrictPeakTrafficAccess::class);
        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            EnsureSubAdminReadOnly::class,
        );

        $middleware->alias([
            'role' => EnsureRole::class,
        ]);

        $middleware->web(append: [
            RestrictPeakTrafficAccess::class,
            EnsureOperatorSso::class,
            EnsureStudentSession::class,
            EnsureSubAdminReadOnly::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->routeIs('attempts.answers.batch', 'school.students.login-cards')
                || ($request->routeIs('attempts.submit') && $request->expectsJson() && ! $request->header('X-Inertia')),
        );
    })->create();
