<?php

namespace App\Services;

use Illuminate\Http\Request;

class SubAdminAccess
{
    private const ACCOUNT_ROUTES = ['logout', 'profile.update', 'password.update', 'verification.send', 'notifications.read-all'];

    public function writeRoutes(): array
    {
        return [...self::ACCOUNT_ROUTES, ...config('permissions.sub_admin_write_routes', [])];
    }

    public function allowsWrite(Request $request): bool
    {
        // Account maintenance affects only the signed-in user's own account.
        return in_array($request->route()?->getName(), $this->writeRoutes(), true);
    }
}
