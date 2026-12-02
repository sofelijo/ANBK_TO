<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureOperatorSso
{
    public function handle(Request $request, Closure $next): Response
    {
        // This controller clears the old session and starts a new exchange,
        // including when the browser still carries a legacy operator session.
        if ($request->routeIs('admin-sso.redirect')) {
            return $next($request);
        }

        $user = $request->user();
        if ($user?->requiresAdminSso()
            && (int) $request->session()->get('admin_sso_user_id') !== (int) $user->id) {
            // Reject legacy password sessions and remember-me cookies as well.
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => User::OPERATOR_SSO_MESSAGE], 401)
                : to_route('login')->withErrors(['sso' => User::OPERATOR_SSO_MESSAGE]);
        }

        return $next($request);
    }
}
