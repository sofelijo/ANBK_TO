<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Attempt;
use App\Services\SubAdminAccess;
use App\Services\SubAdminContentAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubAdminReadOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->hasRole(UserRole::SubAdmin)) {
            $access = app(SubAdminContentAccess::class);
            $assessmentId = $request->route('assessment');
            if ($attemptId = $request->route('attempt')) {
                $assessmentId = Attempt::query()->where('public_id', $attemptId)->value('assessment_id');
            }
            abort_if($assessmentId && in_array((int) $assessmentId, $access->lockedAssessmentIds(), true),
                403, 'Soal, kunci jawaban, dan pembahasan paket Try Out Bersama belum dirilis. Tunggu jadwal rilis pembahasan yang ditentukan Admin.');
            // These student pages create a chat room or reserve a start queue slot.
            abort_if($request->routeIs('student-chat.show', 'attempts.prepare'), 403, 'Sub Admin hanya memiliki akses baca.');
            if (! $request->isMethodSafe()) {
                abort_unless(app(SubAdminAccess::class)->allowsWrite($request), 403, 'Sub Admin hanya memiliki akses baca.');
            }
        }

        return $next($request);
    }
}
