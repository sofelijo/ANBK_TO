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
            abort_if($request->routeIs('questions.*', 'story-questions.*', 'ai-questions.*', 'generated-questions.*',
                'json-questions.*', 'manual-story-bundles.*', 'assessments.create', 'attempts.*') || $request->route('assessment'),
                403, 'Sub Admin tidak memiliki akses ke soal, kunci jawaban, dan pembahasan.');
            // The student chat page creates a room.
            abort_if($request->routeIs('student-chat.show'), 403, 'Sub Admin hanya memiliki akses baca.');
            if (! $request->isMethodSafe()) {
                abort_unless(app(SubAdminAccess::class)->allowsWrite($request), 403, 'Sub Admin hanya memiliki akses baca.');
            }
        }

        return $next($request);
    }
}
