<?php

namespace App\Services;

use App\Models\ApplicationSetting;
use Carbon\CarbonImmutable;

class AssessmentScheduleCapacityService
{
    public const SETTINGS_KEY = 'assessment_session_student_capacity';

    public const DEFAULT_CAPACITY = 1000;

    public const DURATION_SETTINGS_KEY = 'assessment_session_duration_minutes';

    public const DEFAULT_DURATION_MINUTES = 150;

    public const SESSION_COUNT_SETTINGS_KEY = 'assessment_session_count';

    public const BREAK_DURATION_SETTINGS_KEY = 'assessment_session_break_minutes';

    public const BREAK_AFTER_SETTINGS_KEY = 'assessment_session_break_after';

    public const GREEN_THRESHOLD_SETTINGS_KEY = 'assessment_session_green_threshold';

    public const YELLOW_THRESHOLD_SETTINGS_KEY = 'assessment_session_yellow_threshold';

    public const DEFAULT_GREEN_THRESHOLD = 70;

    public const DEFAULT_YELLOW_THRESHOLD = 90;

    public const FIRST_SESSION_START = '06:30';

    public const OPERATIONAL_END = '16:30';

    public const FRIDAY_EXCLUDED_SESSIONS = [3];

    public function isSessionAvailableOnDate(int $session, string $date): bool
    {
        return $this->unavailableDateReason($date) === null
            && (! CarbonImmutable::parse($date)->isFriday()
                || ! in_array($session, self::FRIDAY_EXCLUDED_SESSIONS, true));
    }

    public function unavailableDateReason(string $date): ?string
    {
        $day = CarbonImmutable::parse($date);
        if (! $day->isWeekday()) {
            return 'Jadwal tidak tersedia pada Sabtu dan Minggu.';
        }
        if (! in_array($day->year, config('assessment_calendar.years', []), true)) {
            return 'Kalender libur tahun ini belum tersedia. Hubungi admin untuk memperbarui kalender.';
        }

        return config('assessment_calendar.holidays', [])[$day->format('Y-m-d')] ?? null;
    }

    /** @return array<int, array{start: string, end: string}> */
    public function slotsForDate(string $date): array
    {
        return array_filter($this->slots(), fn (int $number): bool => $this->isSessionAvailableOnDate($number, $date), ARRAY_FILTER_USE_KEY);
    }

    public function capacity(): int
    {
        $value = ApplicationSetting::query()
            ->where('key', self::SETTINGS_KEY)
            ->value('value');

        return is_numeric($value) && (int) $value >= 1
            ? (int) $value
            : self::DEFAULT_CAPACITY;
    }

    /** Call inside a transaction, before locking schedules, to serialize bookings and capacity changes. */
    public function lockCapacitySetting(): ApplicationSetting
    {
        ApplicationSetting::query()->firstOrCreate(
            ['key' => self::SETTINGS_KEY],
            ['value' => (string) self::DEFAULT_CAPACITY],
        );

        return ApplicationSetting::query()->where('key', self::SETTINGS_KEY)->lockForUpdate()->firstOrFail();
    }

    public function durationMinutes(): int
    {
        $value = ApplicationSetting::query()
            ->where('key', self::DURATION_SETTINGS_KEY)
            ->value('value');

        return is_numeric($value) && (int) $value >= 1
            ? (int) $value
            : self::DEFAULT_DURATION_MINUTES;
    }

    /** @return array{green: int, yellow: int} */
    public function availabilityThresholds(): array
    {
        $settings = ApplicationSetting::query()
            ->whereIn('key', [self::GREEN_THRESHOLD_SETTINGS_KEY, self::YELLOW_THRESHOLD_SETTINGS_KEY])
            ->pluck('value', 'key');
        $green = (int) ($settings[self::GREEN_THRESHOLD_SETTINGS_KEY] ?? self::DEFAULT_GREEN_THRESHOLD);
        $yellow = (int) ($settings[self::YELLOW_THRESHOLD_SETTINGS_KEY] ?? self::DEFAULT_YELLOW_THRESHOLD);

        if ($green < 1 || $green >= $yellow || $yellow > 99) {
            return ['green' => self::DEFAULT_GREEN_THRESHOLD, 'yellow' => self::DEFAULT_YELLOW_THRESHOLD];
        }

        return ['green' => $green, 'yellow' => $yellow];
    }

    public function sessionCount(?int $durationMinutes = null): int
    {
        $value = ApplicationSetting::query()->where('key', self::SESSION_COUNT_SETTINGS_KEY)->value('value');

        return is_numeric($value) && (int) $value >= 1
            ? (int) $value
            : max(1, intdiv(600, $durationMinutes ?? $this->durationMinutes()));
    }

    /** @return array{minutes: int, after: int} */
    public function breakConfiguration(): array
    {
        $settings = ApplicationSetting::query()
            ->whereIn('key', [self::BREAK_DURATION_SETTINGS_KEY, self::BREAK_AFTER_SETTINGS_KEY])
            ->pluck('value', 'key');

        return [
            'minutes' => (int) ($settings[self::BREAK_DURATION_SETTINGS_KEY] ?? 0),
            'after' => (int) ($settings[self::BREAK_AFTER_SETTINGS_KEY] ?? 1),
        ];
    }

    /** @return array<int, array{start: string, end: string}> */
    public function slots(?int $durationMinutes = null, ?int $sessionCount = null, ?int $breakMinutes = null, ?int $breakAfter = null): array
    {
        $duration = $durationMinutes ?? $this->durationMinutes();
        $count = $sessionCount ?? $this->sessionCount($duration);
        $break = $this->breakConfiguration();
        $breakMinutes ??= $break['minutes'];
        $breakAfter ??= $break['after'];
        $start = CarbonImmutable::createFromFormat('H:i', self::FIRST_SESSION_START);
        $operationalEnd = CarbonImmutable::createFromFormat('H:i', self::OPERATIONAL_END);
        $slots = [];
        $number = 1;

        while ($number <= $count && $start->addMinutes($duration)->lessThanOrEqualTo($operationalEnd)) {
            $end = $start->addMinutes($duration);
            $slots[$number] = [
                'start' => $start->format('H:i'),
                'end' => $end->format('H:i'),
            ];
            $start = $number === $breakAfter ? $end->addMinutes($breakMinutes) : $end;
            $number++;
        }

        return $slots;
    }
}
