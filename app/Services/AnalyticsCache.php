<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

class AnalyticsCache
{
    /**
     * Share read-only summaries without allowing simultaneous requests to rebuild them.
     * Keep a short stale copy available while another request is refreshing it.
     */
    public function remember(string $key, int $seconds, Closure $resolve): mixed
    {
        $key = 'toa:analytics:v1:'.$key;
        $entry = Cache::get($key);

        if ($entry !== null && $entry['fresh_until'] > now()->getTimestamp()) {
            return $entry['value'];
        }

        $lock = Cache::lock($key.':lock', 120);
        if (! $lock->get()) {
            if ($entry !== null) {
                return $entry['value'];
            }

            try {
                $lock->block(3);
            } catch (LockTimeoutException) {
                abort(503, 'Data sedang disiapkan. Coba lagi sebentar.', ['Retry-After' => '3']);
            }
        }

        try {
            // A request ahead of us may have finished while we waited for the lock.
            $entry = Cache::get($key);
            if ($entry !== null && $entry['fresh_until'] > now()->getTimestamp()) {
                return $entry['value'];
            }

            $value = $resolve();
            Cache::put($key, [
                'value' => $value,
                'fresh_until' => now()->getTimestamp() + $seconds,
            ], $seconds * 2);

            return $value;
        } finally {
            $lock->release();
        }
    }
}
