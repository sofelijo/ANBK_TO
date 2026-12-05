<?php

namespace App\Jobs\Concerns;

use App\Services\PeakTrafficAccess;

trait DefersDuringPeakTraffic
{
    private function deferDuringPeakTraffic(): void
    {
        $resumeAt = app(PeakTrafficAccess::class)->backgroundResumeAt();
        if ($resumeAt === null) {
            return;
        }

        $this->delay($resumeAt);
        // A synchronous driver ignores delays; use durable storage during the pause.
        if (config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            $this->onConnection(config('peak_traffic.background_connection', 'redis'));
        }
    }
}
