<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentSchedule;

class AssessmentStartWindow
{
    public const MINIMUM_MINUTES = 30;

    public function forSchool(Assessment $assessment, ?string $schoolNpsn): array
    {
        $schedules = $assessment->schedules()
            ->where('school_npsn', $schoolNpsn)
            ->where('ends_at', '>', now())
            ->orderBy('starts_at')->orderBy('id')->get()
            ->filter(function (AssessmentSchedule $schedule) use ($assessment): bool {
                $schedule->setRelation('assessment', $assessment);

                return $assessment->scheduleUnavailableReason($schedule->starts_at, $schedule->ends_at) === null
                    && $schedule->isSessionAvailable()
                    && $schedule->starts_at->copy()->addMinutes(self::MINIMUM_MINUTES)->lte($schedule->ends_at);
            });
        $current = $schedules->first(fn ($schedule) => $schedule->starts_at->lte(now()));
        $next = $schedules->first(fn ($schedule) => $schedule->starts_at->gt(now()));

        return [
            'server_now' => now()->toISOString(),
            'minimum_minutes' => self::MINIMUM_MINUTES,
            'can_start' => $current !== null && $this->canStart($current),
            'start_opens_at' => $current?->starts_at->toISOString(),
            'start_closes_at' => $current?->ends_at->copy()->subMinutes(self::MINIMUM_MINUTES)->toISOString(),
            'session_ends_at' => $current?->ends_at->toISOString(),
            'next_schedule' => $next ? [
                'id' => $next->id,
                'session_number' => $next->session_number,
                'starts_at' => $next->starts_at->toISOString(),
                'ends_at' => $next->ends_at->toISOString(),
            ] : null,
        ];
    }

    public function canStart(AssessmentSchedule $schedule): bool
    {
        return now()->gte($schedule->starts_at)
            && now()->lte($schedule->ends_at->copy()->subMinutes(self::MINIMUM_MINUTES));
    }
}
