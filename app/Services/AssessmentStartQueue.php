<?php

namespace App\Services;

use App\Models\AssessmentSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class AssessmentStartQueue
{
    // Admit two starts per second across schools and packages sharing the same slot.
    private const STARTS_PER_SECOND = 2;

    public function readyAt(AssessmentSchedule $schedule, int $studentId): ?CarbonImmutable
    {
        $second = Cache::get($this->ticketKey($schedule, $studentId));

        return $second === null ? null : CarbonImmutable::createFromTimestamp($second, $schedule->starts_at->timezone);
    }

    public function join(AssessmentSchedule $schedule, int $studentId): CarbonImmutable
    {
        $existing = $this->readyAt($schedule, $studentId);
        if ($existing !== null) {
            return $existing;
        }

        $slot = 'assessment-start:'.$schedule->scheduled_date->toDateString().':'.$schedule->session_number;

        return Cache::lock($slot.':lock', 5)->block(3, function () use ($schedule, $studentId, $slot): CarbonImmutable {
            $existing = $this->readyAt($schedule, $studentId);
            if ($existing !== null) {
                return $existing;
            }

            $capacity = self::STARTS_PER_SECOND;
            $place = max(now()->timestamp * $capacity, (int) Cache::get($slot.':next', 0));
            $second = intdiv($place, $capacity);
            $expires = $schedule->ends_at->copy()->addMinute();
            Cache::put($slot.':next', $place + 1, $expires);
            Cache::put($this->ticketKey($schedule, $studentId), $second, $expires);

            return CarbonImmutable::createFromTimestamp($second, $schedule->starts_at->timezone);
        });
    }

    private function ticketKey(AssessmentSchedule $schedule, int $studentId): string
    {
        return "assessment-start:ticket:{$schedule->id}:{$studentId}";
    }
}
