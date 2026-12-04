<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Services\StudentLoginAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureStudentSession
{
    public function handle(Request $request, Closure $next)
    {
        $student = $request->user();
        if ($student?->role === UserRole::Student && ! array_key_exists('is_active', $student->getAttributes())) {
            $student->refresh();
        }
        if ($student?->role === UserRole::Student && (! $student->is_active || (int) $request->session()->get('student_session_version', 0) !== (int) $student->student_session_version)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Sesi login diakhiri oleh pengelola. Silakan masuk kembali jika akun masih aktif.');
        }

        if ($student && ($message = app(StudentLoginAccess::class)->denialMessage($student))) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => $message], 401)
                : redirect()->route('login')->with('error', $message);
        }

        return $next($request);
    }
}
