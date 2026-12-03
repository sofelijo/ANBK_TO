<?php

namespace App\Services;

use App\Enums\AttemptStatus;
use App\Jobs\GradeAttempt;
use App\Models\Attempt;
use Closure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

class AttemptGradingService
{
    public function request(Attempt $attempt, ?Closure $validate = null): Attempt
    {
        return DB::transaction(function () use ($attempt, $validate): Attempt {
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($attempt->status !== AttemptStatus::InProgress) {
                return $attempt;
            }
            $validate?->__invoke($attempt);
            $receivedAt = now();
            $attempt->update([
                'status' => AttemptStatus::Processing,
                'submitted_at' => $receivedAt,
                'duration_seconds' => (int) max(0, min($attempt->started_at->diffInSeconds($receivedAt), $attempt->started_at->diffInSeconds($attempt->expiresAt()))),
                'grading_queued_at' => $receivedAt,
                'grading_failed_at' => null,
            ]);
            $this->dispatchAfterCommit($attempt->id);

            return $attempt;
        });
    }

    public function retry(Attempt $attempt, bool $includeFailed = false): bool
    {
        return DB::transaction(function () use ($attempt, $includeFailed): bool {
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($attempt->status !== AttemptStatus::Processing
                || ($attempt->grading_failed_at && ! $includeFailed)
                || ($attempt->grading_queued_at && $attempt->grading_queued_at->greaterThan(now()->subMinutes(5)) && ! ($includeFailed && $attempt->grading_failed_at))) {
                return false;
            }
            $attempt->update(['grading_queued_at' => now(), 'grading_failed_at' => null]);
            $this->dispatchAfterCommit($attempt->id);

            return true;
        });
    }

    private function dispatchAfterCommit(int $id): void
    {
        DB::afterCommit(function () use ($id): void {
            try {
                Bus::dispatch(new GradeAttempt($id));
            } catch (Throwable $exception) {
                // The durable processing row is the receipt and recovery record if Redis is unavailable.
                Attempt::query()->whereKey($id)->where('status', AttemptStatus::Processing)->update(['grading_queued_at' => null]);
                report($exception);
            }
        });
    }
}
