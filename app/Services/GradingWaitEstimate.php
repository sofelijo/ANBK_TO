<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class GradingWaitEstimate
{
    public const CACHE_KEY = 'grading.wait-estimate.v3';

    public function seconds(): ?int
    {
        $estimate = app(ManualRefreshCache::class)->get(self::CACHE_KEY, 30, function (): array {
            // Result timestamps survive subsequent AI-summary updates to the attempt.
            $samples = DB::table('attempts')
                ->join('competency_results', 'competency_results.attempt_id', '=', 'attempts.id')
                ->where('attempts.status', 'submitted')
                ->whereNotNull('attempts.grading_queued_at')
                ->where('attempts.submitted_at', '>=', now()->subHour())
                ->whereColumn('competency_results.created_at', '>=', 'attempts.submitted_at')
                ->groupBy('attempts.id', 'attempts.submitted_at')
                ->orderByDesc('attempts.id')->limit(20)
                ->select('attempts.submitted_at')
                ->selectRaw('MIN(competency_results.created_at) as scored_at')->get()
                ->map(fn ($sample): int => (int) ceil(CarbonImmutable::parse($sample->submitted_at)
                    ->diffInSeconds(CarbonImmutable::parse($sample->scored_at))))
                ->sort()->values();

            if ($samples->count() < 3) {
                return ['seconds' => null];
            }

            // A recent 80th percentile, rounded up to the status-check interval.
            return ['seconds' => max(3, (int) (ceil($samples[(int) ceil($samples->count() * 0.8) - 1] / 3) * 3))];
        });

        return $estimate['seconds'];
    }
}
