<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Services\SubAdminAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubAdminReadOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->hasRole(UserRole::SubAdmin)) {
            // These student pages create a chat room or reserve a start queue slot.
            abort_if($request->routeIs('student-chat.show', 'attempts.prepare'), 403, 'Sub Admin hanya memiliki akses baca.');
            if (! $request->isMethodSafe()) {
                abort_unless(app(SubAdminAccess::class)->allowsWrite($request), 403, 'Sub Admin hanya memiliki akses baca.');
            }
        }

        return $next($request);
    }
}
