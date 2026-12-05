<?php

namespace App\Console\Commands;

use App\Enums\AttemptStatus;
use App\Models\Attempt;
use App\Services\AttemptGradingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class SubmitExpiredAttempts extends Command
{
    protected $signature = 'attempts:submit-expired
        {--chunk=100 : Jumlah attempt yang diproses per batch}';

    protected $description = 'Mengirim otomatis attempt yang waktu pengerjaannya telah habis';

    public function handle(AttemptGradingService $submissionService): int
    {
        $chunkSize = max(1, min(1000, (int) $this->option('chunk')));
        $submittedCount = 0;
        $failedCount = 0;

        $cutoff = now();
        $legacyCondition = $this->legacyExpiryCondition(DB::connection()->getDriverName());
        Attempt::query()
            ->where('status', AttemptStatus::InProgress)
            ->where(function ($query) use ($cutoff, $legacyCondition): void {
                $query->where('deadline_at', '<=', $cutoff)
                    ->orWhere(function ($legacy) use ($cutoff, $legacyCondition): void {
                        $legacy->whereNull('deadline_at');
                        if ($legacyCondition !== null) {
                            $legacy->whereHas('assessment', fn ($assessment) => $assessment->whereRaw($legacyCondition, [$cutoff]));
                        }
                    });
            })
            ->with('assessment')
            ->orderBy('id')
            ->chunkById($chunkSize, function ($attempts) use ($submissionService, &$submittedCount, &$failedCount): void {
                foreach ($attempts as $attempt) {
                    if (! $attempt->isExpired()) {
                        continue;
                    }

                    try {
                        $submitted = $submissionService->request($attempt);

                        if ($submitted->status !== AttemptStatus::InProgress) {
                            $submittedCount++;
                        }
                    } catch (Throwable $exception) {
                        $failedCount++;
                        report($exception);
                        $this->components->error("Attempt {$attempt->id} gagal dikirim: {$exception->getMessage()}");
                    }
                }
            });

        $this->components->info("{$submittedCount} attempt kedaluwarsa berhasil dikirim.");

        if ($failedCount > 0) {
            $this->components->warn("{$failedCount} attempt gagal diproses dan akan dicoba kembali pada jadwal berikutnya.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function legacyExpiryCondition(string $driver): ?string
    {
        // Match Attempt::expiresAt() for old rows without a fixed deadline.
        // Unknown drivers retain the previous PHP check for those legacy rows only.
        return match ($driver) {
            'pgsql' => "attempts.started_at + assessments.duration_minutes * INTERVAL '1 minute' <= ?",
            'sqlite' => "datetime(attempts.started_at, '+' || assessments.duration_minutes || ' minutes') <= datetime(?)",
            'mysql', 'mariadb' => 'DATE_ADD(attempts.started_at, INTERVAL assessments.duration_minutes MINUTE) <= ?',
            'sqlsrv' => 'DATEADD(minute, assessments.duration_minutes, attempts.started_at) <= ?',
            default => null,
        };
    }
}
