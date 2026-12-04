<?php

namespace App\Http\Middleware;

use App\Services\SubAdminAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $userRole = $request->user()?->role?->value;

        $subAdminAccess = $userRole === 'sub_admin'
            && ($request->isMethodSafe() || app(SubAdminAccess::class)->allowsWrite($request));

        abort_unless($userRole && (in_array($userRole, $roles, true) || ($userRole === 'admin' && $request->isMethodSafe()) || $subAdminAccess), 403);

        return $next($request);
    }
}
