<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ExamPacketDownloads
{
    private const KEY = 'toa:exam-packet:downloads:v1';

    public function acquire(int $userId, string $hash): ?string
    {
        $lock = Cache::lock(self::KEY.':lock', 5);
        if (! $lock->get()) {
            return null;
        }
        try {
            $leases = array_filter(Cache::get(self::KEY, []), fn ($lease) => $lease['until'] > now()->getTimestamp());
            foreach ($leases as $token => $lease) {
                if ($lease['user'] === $userId && $lease['hash'] === $hash) {
                    return $token;
                }
            }
            if (count($leases) >= config('exam_packets.max_downloads')) {
                return null;
            }
            $token = (string) Str::uuid();
            $leases[$token] = ['user' => $userId, 'hash' => $hash, 'until' => now()->getTimestamp() + config('exam_packets.download_lease_seconds')];
            Cache::put(self::KEY, $leases, config('exam_packets.download_lease_seconds') + 5);

            return $token;
        } finally {
            $lock->release();
        }
    }

    public function release(int $userId, string $token): void
    {
        $lock = Cache::lock(self::KEY.':lock', 5);
        try {
            $lock->block(1);
        } catch (LockTimeoutException) {
            return; // The lease still expires automatically if cache contention persists.
        }
        try {
            $leases = Cache::get(self::KEY, []);
            if (($leases[$token]['user'] ?? null) === $userId) {
                unset($leases[$token]);
            }
            Cache::put(self::KEY, $leases, config('exam_packets.download_lease_seconds') + 5);
        } finally {
            $lock->release();
        }
    }
}
