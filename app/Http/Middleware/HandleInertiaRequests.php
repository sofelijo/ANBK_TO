<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\School;
use App\Services\SubAdminAccess;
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
            'notifications' => fn () => $user && ! $request->routeIs('attempts.show', 'attempts.grading-status') ? [
                'unread_count' => $user->unreadNotifications()->count(),
                'items' => $user->notifications()->latest()->limit(8)->get()->map(fn ($notification): array => [
                    'id' => $notification->id,
                    'title' => data_get($notification->data, 'title', 'Notifikasi'),
                    'message' => data_get($notification->data, 'message', ''),
                    'kind' => data_get($notification->data, 'kind', 'info'),
                    'read_at' => $notification->read_at?->toISOString(),
                    'created_at' => $notification->created_at?->toISOString(),
                ]),
            ] : ['unread_count' => 0, 'items' => []],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}
