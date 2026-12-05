<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Services\AssessmentScheduleCapacityService;
use App\Services\ExamPacketDownloads;
use App\Services\ExamPacketService;
use Illuminate\Http\Request;

class ExamPacketController extends Controller
{
    public function assessmentSlot(Request $request, Assessment $assessment)
    {
        self::authorizePreparation($request, $assessment);

        return $this->slot($request, $assessment);
    }

    public static function authorizePreparation(Request $request, Assessment $assessment): void
    {
        abort_unless($assessment->status === AssessmentStatus::Published && $assessment->grade_level === $request->user()->grade_level, 404);
        abort_if($assessment->starts_at?->isFuture() || $assessment->ends_at?->lte(now()), 403);
        if ($assessment->requiresSchoolSchedule()) {
            $schedule = $assessment->schedules()->where('school_npsn', $request->user()->school()->value('npsn'))
                ->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();
            abort_unless($schedule && $assessment->scheduleUnavailableReason($schedule->starts_at, $schedule->ends_at) === null
                && app(AssessmentScheduleCapacityService::class)->isSessionAvailableOnDate($schedule->session_number, $schedule->scheduled_date->format('Y-m-d')), 403);
        }
    }

    public function attemptSlot(Request $request, Attempt $attempt)
    {
        abort_unless($attempt->user_id === $request->user()->id, 404);
        abort_unless($attempt->status === AttemptStatus::InProgress && ! $attempt->isExpired(), 403);

        return $this->slot($request, $attempt);
    }

    private function slot(Request $request, Assessment|Attempt $owner)
    {
        $data = $request->validate(['hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);
        $packet = app(ExamPacketService::class)->packet($owner);
        abort_unless($packet && hash_equals($packet['descriptor']['hash'], $data['hash']), 409);
        $lease = app(ExamPacketDownloads::class)->acquire($request->user()->id, $data['hash']);

        return $lease
            ? response()->json(['lease' => $lease])->header('Cache-Control', 'private, no-store')
            : response()->json(['message' => 'Menunggu giliran menyiapkan soal.'], 429)->header('Retry-After', '3');
    }

    public function release(Request $request, string $lease)
    {
        app(ExamPacketDownloads::class)->release($request->user()->id, $lease);

        return response()->noContent();
    }
}
