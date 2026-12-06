<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class ManualRefreshCache
{
    public function get(string $key, int $seconds, Closure $build, string $signature = ''): array
    {
        $snapshot = Cache::get($key);
        if (! $this->matches($snapshot, $signature)) {
            try {
                $snapshot = Cache::lock($key.':lock', 60)->block(3, function () use ($key, $seconds, $build, $signature): array {
                    $existing = Cache::get($key);
                    if ($this->matches($existing, $signature)) {
                        return $existing;
                    }

                    $checkedAt = now();
                    $snapshot = [
                        // Cache plain values, never Eloquent models or serialized PHP objects.
                        'data' => json_decode(json_encode($build(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
                        'signature' => $signature,
                        'checked_at' => $checkedAt->toIso8601String(),
                        'next_refresh_at' => $checkedAt->copy()->addSeconds($seconds)->toIso8601String(),
                        'expires_at' => $checkedAt->timestamp + $seconds,
                    ];
                    Cache::put($key, $snapshot, $checkedAt->copy()->addSeconds($seconds));

                    return $snapshot;
                });
            } catch (LockTimeoutException) {
                abort(429, 'Data sedang diperbarui. Tunggu sebentar lalu coba lagi.', ['Retry-After' => '3']);
            }
        }

        return [
            ...$snapshot['data'],
            'checked_at' => $snapshot['checked_at'],
            'next_refresh_at' => $snapshot['next_refresh_at'],
            'refresh_after_seconds' => max(0, $snapshot['expires_at'] - now()->timestamp),
        ];
    }

    public function matches(mixed $snapshot, string $signature): bool
    {
        return is_array($snapshot) && ($snapshot['signature'] ?? null) === $signature
            && ($snapshot['expires_at'] ?? 0) > now()->timestamp;
    }

    public static function forgetMonitoring(int $schoolId, int $assessmentId): void
    {
        Cache::forget("monitoring:overview:v1:{$schoolId}");
        Cache::forget("monitoring:matrix:v1:{$schoolId}:{$assessmentId}");
        Cache::forget("monitoring:analysis:v1:{$schoolId}:{$assessmentId}");
    }
}
