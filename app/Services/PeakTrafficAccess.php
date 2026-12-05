<?php

namespace App\Services;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;

class PeakTrafficAccess
{
    public const MESSAGE = 'Akses Sub Admin dan Guru dihentikan sementara selama sesi ujian ramai. Akses tersedia kembali pukul 12.30 WIB.';

    /** @return array{serverNow: string, windows: array<int, array{startsAt: string, endsAt: string}>}|null */
    public function policyFor(?UserRole $role): ?array
    {
        return $role && in_array($role->value, config('peak_traffic.roles'), true)
            ? $this->schedulePolicy() : null;
    }

    public function schedulePolicy(): array
    {
        return [
            'serverNow' => now()->toIso8601String(),
            'windows' => array_map(fn (string $date): array => [
                'startsAt' => CarbonImmutable::parse($date.' '.config('peak_traffic.starts_at'), config('peak_traffic.timezone'))->toIso8601String(),
                'endsAt' => CarbonImmutable::parse($date.' '.config('peak_traffic.ends_at'), config('peak_traffic.timezone'))->toIso8601String(),
            ], config('peak_traffic.dates')),
        ];
    }

    public function backgroundResumeAt(): ?CarbonImmutable
    {
        $window = $this->peakWindow();

        return $window ? CarbonImmutable::parse($window['endsAt'])->addSeconds(random_int(1, 300)) : null;
    }

    public function pauseBackgroundQueue(string $connection, string $queue): bool
    {
        $defaultQueue = (string) config("queue.connections.{$connection}.queue", 'default');

        return in_array($queue, ['default', $defaultQueue], true)
            && $queue !== 'grading' && $this->peakWindow() !== null;
    }

    /** @return array{startsAt: string, endsAt: string}|null */
    public function activeWindow(?UserRole $role): ?array
    {
        return $this->policyFor($role) ? $this->peakWindow() : null;
    }

    public function peakWindow(): ?array
    {
        foreach ($this->schedulePolicy()['windows'] as $window) {
            if (now()->greaterThanOrEqualTo($window['startsAt']) && now()->lessThan($window['endsAt'])) {
                return $window;
            }
        }

        return null;
    }
}
