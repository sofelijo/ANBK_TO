<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\School;
use App\Services\AdminSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(AdminSsoService $sso): Response
    {
        $adminWhatsapp = null;

        $pendingSchoolId = session('pending_school_id');
        if ($pendingSchoolId) {
            $school = School::find($pendingSchoolId);
            $adminWhatsapp = data_get($school?->settings, 'admin_whatsapp');
        }

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'adminWhatsapp' => $adminWhatsapp ?: null,
            'verifyUrl' => route('admin.users.index', ['status' => 'pending']),
            'adminSsoUrl' => $sso->enabled() ? route('admin-sso.redirect') : null,
            'ssoError' => session('errors')?->get('sso')[0] ?? null,
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();
        if ($request->user()->role === UserRole::Student) {
            $request->session()->put('student_session_version', (int) $request->user()->student_session_version);
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        if ($request->user()?->role === UserRole::Student) {
            Cache::forget('student-presence:'.$request->user()->id);
        }
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
