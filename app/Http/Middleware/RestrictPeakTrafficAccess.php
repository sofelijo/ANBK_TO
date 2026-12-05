<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Services\PeakTrafficAccess;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class RestrictPeakTrafficAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $access = app(PeakTrafficAccess::class);
        $askaPaused = $request->user()?->role === UserRole::Student
            && ($request->routeIs('student-chat.*', 'chat.messages.index', 'attempts.practice-chat')
                || ($request->routeIs('access.restricted') && $request->boolean('aska')));
        $window = $askaPaused ? $access->peakWindow() : $access->activeWindow($request->user()?->role);
        if (! $window && $request->routeIs('*.questions.generate-ai', '*.questions.regenerate', '*.illustration.store') && $access->peakWindow()) {
            $message = 'Pembuatan soal dan ilustrasi AI dijeda sampai pukul 12.30 WIB agar sesi ujian tetap lancar.';

            return $request->header('X-Inertia') || ! $request->expectsJson()
                ? back()->with('error', $message)
                : response()->json(['code' => 'ai_peak_paused', 'message' => $message], 423);
        }
        if (! $window) {
            return $next($request);
        }

        $retryAfter = max(1, (int) now()->diffInSeconds(CarbonImmutable::parse($window['endsAt'])));
        $headers = ['Retry-After' => (string) $retryAfter, 'Cache-Control' => 'private, no-store'];
        if ($request->header('X-Inertia')) {
            // End the old application, including polling and pending page effects.
            return Inertia::location(route('access.restricted', $askaPaused ? ['aska' => 1] : []))->withHeaders($headers);
        }
        if ($request->expectsJson()) {
            return response()->json([
                'code' => $askaPaused ? 'aska_peak_paused' : 'peak_session_restricted',
                'message' => $askaPaused ? 'ASKA dijeda sampai pukul 12.30 WIB. Kamu tetap bisa mengerjakan dan mengirim ujian.' : PeakTrafficAccess::MESSAGE,
                'endsAt' => $window['endsAt'],
            ], 423, $headers);
        }

        // Intentionally avoid Inertia/shared props, database summaries, and remote assets.
        return response()->view('access-restricted', [
            'endsAt' => $window['endsAt'],
            'message' => $askaPaused ? 'ASKA dijeda sampai pukul 12.30 WIB. Kamu tetap bisa mengerjakan dan mengirim ujian.' : PeakTrafficAccess::MESSAGE,
            'details' => $askaPaused ? 'Hanya percakapan dan latihan ASKA yang dijeda pada 7–10 Desember 2026, pukul 06.30–12.30 WIB. Ujian, penyimpanan jawaban, dan pengiriman ujian tetap tersedia.' : null,
            'returnToExam' => $askaPaused,
        ], 423, $headers);
    }
}
