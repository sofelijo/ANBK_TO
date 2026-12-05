<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class StudentPresenceController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate(['attempt_id' => ['nullable', 'string', 'max:100']]);
        Cache::put('student-presence:'.$request->user()->id, [
            'seen_at' => now()->timestamp,
            'version' => (int) $request->user()->student_session_version,
            'attempt_id' => $data['attempt_id'] ?? null,
        ], now()->addMinutes(2));

        return response()->noContent();
    }
}
