<?php

namespace App\Services;

use App\Enums\AttemptStatus;
use App\Models\Attempt;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AttemptResultAccess
{
    public function status(Attempt $attempt): array
    {
        if ($attempt->status !== AttemptStatus::Submitted) {
            return ['result_ready' => false, 'result_available_at' => null, 'result_after_seconds' => null];
        }

        $availableAt = $attempt->result_available_at;
        if (! $availableAt) {
            $availableAt = DB::transaction(function () use ($attempt) {
                // Always acquire the singleton before an attempt: concurrent visitors share one order.
                $queue = DB::table('result_access_queues')->where('id', 1)->lockForUpdate()->first();
                abort_unless($queue, 503, 'Giliran hasil belum tersedia. Coba lagi sebentar.');
                $current = Attempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($current->result_available_at) {
                    return $current->result_available_at;
                }
                if ($current->status !== AttemptStatus::Submitted) {
                    return null;
                }
                $now = CarbonImmutable::now();
                $next = $queue->next_available_at ? CarbonImmutable::parse($queue->next_available_at) : $now;
                $slot = $next->greaterThan($now) ? $next : $now;
                $interval = (int) ceil(1000 / max(1, (int) config('result_access.releases_per_second')));
                DB::table('result_access_queues')->where('id', 1)->update([
                    'next_available_at' => $slot->addMilliseconds($interval)->format('Y-m-d H:i:s.u'),
                ]);
                // Preserve grading timestamps, answers and scores; this only reserves result access.
                DB::table('attempts')->where('id', $current->id)->update([
                    'result_available_at' => $slot->format('Y-m-d H:i:s.u'),
                ]);

                return $slot;
            }, 3);
            $attempt->result_available_at = $availableAt;
        }

        $wait = $availableAt ? max(0, (int) ceil(($availableAt->getTimestampMs() - now()->getTimestampMs()) / 1000)) : null;

        return [
            'result_ready' => $wait === 0,
            'result_available_at' => $availableAt?->toIso8601String(),
            'result_after_seconds' => $wait,
        ];
    }
}
