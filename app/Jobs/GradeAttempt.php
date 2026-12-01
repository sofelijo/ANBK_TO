<?php

namespace App\Jobs;

use App\Enums\AttemptStatus;
use App\Models\Attempt;
use App\Services\AttemptSubmissionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GradeAttempt implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly int $attemptId)
    {
        $this->onQueue('grading');
    }

    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(AttemptSubmissionService $grading): void
    {
        $attempt = Attempt::find($this->attemptId);
        if ($attempt?->status === AttemptStatus::Processing) {
            $grading->submit($attempt);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Attempt::query()->whereKey($this->attemptId)->where('status', AttemptStatus::Processing)
            ->update(['grading_failed_at' => now()]);
    }
}
