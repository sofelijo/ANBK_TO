<?php

namespace App\Console\Commands;

use App\Enums\AttemptStatus;
use App\Models\Attempt;
use App\Services\AttemptGradingService;
use Illuminate\Console\Command;

class RetryAttemptGrading extends Command
{
    protected $signature = 'attempts:retry-grading {--failed : Coba ulang juga penilaian yang gagal permanen}';

    protected $description = 'Memulihkan antrean penilaian dari bukti penerimaan yang tersimpan';

    public function handle(AttemptGradingService $grading): int
    {
        $count = 0;
        $attempts = Attempt::where('status', AttemptStatus::Processing)
            ->when(! $this->option('failed'), fn ($query) => $query->whereNull('grading_failed_at'))
            ->where(fn ($query) => $query->whereNull('grading_queued_at')->orWhere('grading_queued_at', '<=', now()->subMinutes(5))->when($this->option('failed'), fn ($query) => $query->orWhereNotNull('grading_failed_at')))
            ->orderBy('id')->limit(100)->get();
        foreach ($attempts as $attempt) {
            $count += (int) $grading->retry($attempt, (bool) $this->option('failed'));
        }
        $this->info("{$count} penilaian dijadwalkan ulang.");

        return self::SUCCESS;
    }
}
