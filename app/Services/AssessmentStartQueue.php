<?php

namespace App\Services;

use App\Models\AssessmentSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class AssessmentStartQueue
{
    // Admit four starts per second (240/minute) across schools sharing the slot.
    private const STARTS_PER_SECOND = 4;

    public function readyAt(AssessmentSchedule $schedule, int $studentId): ?CarbonImmutable
    {
        $second = Cache::get($this->ticketKey($schedule, $studentId));

        return $second === null ? null : CarbonImmutable::createFromTimestamp($second, $schedule->starts_at->timezone);
    }

    public function joinedAt(AssessmentSchedule $schedule, int $studentId): ?CarbonImmutable
    {
        $key = $this->ticketKey($schedule, $studentId).':joined-at';
        $second = Cache::get($key);

        if ($second === null && $this->readyAt($schedule, $studentId) !== null) {
            // Older tickets predate joined-at metadata. Persist the baseline once,
            // so refreshing never changes the duration used by the progress bar.
            $joinedAt = now();
            if (app()->environment('local', 'testing')
                && data_get($schedule->assessment->settings, 'local_start_queue_demo') === true
                && ! data_get($schedule->assessment->settings, 'local_demo_revision')) {
                // The demo opens its schedule one minute before the initial burst.
                $joinedAt = $schedule->starts_at->copy()->addMinute();
            }
            Cache::add($key, $joinedAt->timestamp, $schedule->ends_at->copy()->addMinute());
            $second = Cache::get($key);
        }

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
            $this->primeLocalDemo($schedule, $studentId, $slot);
            $place = $this->nextPlace($slot);
            $second = intdiv($place, $capacity);
            $expires = $schedule->ends_at->copy()->addMinute();
            Cache::put($slot.':next:240', $place + 1, $expires);
            Cache::put($this->ticketKey($schedule, $studentId), $second, $expires);
            Cache::put($this->ticketKey($schedule, $studentId).':joined-at', now()->timestamp, $expires);

            return CarbonImmutable::createFromTimestamp($second, $schedule->starts_at->timezone);
        });
    }

    private function primeLocalDemo(AssessmentSchedule $schedule, int $studentId, string $slot): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $key = "assessment-start:demo:{$schedule->id}:{$studentId}";
        $students = Cache::get($key);
        if (! is_array($students) || data_get($schedule->assessment->settings, 'local_start_queue_demo') !== true) {
            return;
        }

        // Start the dummy burst only when the tester presses Mulai, after preparation.
        $place = $this->nextPlace($slot);
        $tickets = [];
        foreach ($students as $index => $id) {
            $ticket = $this->ticketKey($schedule, (int) $id);
            $tickets[$ticket] = intdiv($place + $index, self::STARTS_PER_SECOND);
            $tickets[$ticket.':joined-at'] = now()->timestamp;
        }
        $tickets[$slot.':next:240'] = $place + count($students);
        Cache::putMany($tickets, $schedule->ends_at->copy()->addMinute());
        Cache::forget($key);
    }

    private function nextPlace(string $slot): int
    {
        $next = Cache::get($slot.':next:240');
        // Preserve reserved times from the former two-per-second counter.
        $next ??= (int) Cache::get($slot.':next', 0) * 2;

        return max(now()->timestamp * self::STARTS_PER_SECOND, (int) $next);
    }

    private function ticketKey(AssessmentSchedule $schedule, int $studentId): string
    {
        return "assessment-start:ticket:{$schedule->id}:{$studentId}";
    }
}
