<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\School;
use App\Services\NotificationSummary;
use App\Services\PeakTrafficAccess;
use App\Services\SubAdminAccess;
use Closure;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next)
    {
        $response = parent::handle($request, $next);
        if ($request->routeIs('attempts.prepare', 'attempts.show', 'attempts.result*', 'attempts.grading-status', 'exam-packets.*')) {
            // Only ciphertext artifacts may be cached; authorization material and answers may not.
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $school = $user?->hasRole(UserRole::Operator) ? $user->school()->first(['id', 'name', 'npsn', 'subdistrict']) : null;

        return [
            ...parent::share($request),
            'askaPeakPolicy' => $user?->role === UserRole::Student ? app(PeakTrafficAccess::class)->schedulePolicy() : null,
            'peakTrafficPolicy' => app(PeakTrafficAccess::class)->policyFor($user?->role),
            'auth' => [
                'user' => $user,
                'writePaths' => $user?->hasRole(UserRole::SubAdmin)
                    ? collect(app(SubAdminAccess::class)->writeRoutes())
                        ->map(fn (string $name) => app('router')->getRoutes()->getByName($name)?->uri())
                        ->filter()->values()->all()
                    : [],
            ],
            'schoolSubdistrictRequirement' => $school && ! in_array($school->subdistrict, School::SUBDISTRICTS, true) ? [
                'name' => $school->name,
                'npsn' => $school->npsn,
                'subdistricts' => School::SUBDISTRICTS,
            ] : null,
            'notifications' => fn () => $user && ! $request->routeIs('attempts.show', 'attempts.grading-status')
                ? app(NotificationSummary::class)->for($user)
                : ['unread_count' => 0, 'items' => []],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
