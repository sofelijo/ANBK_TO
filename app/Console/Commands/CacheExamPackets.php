<?php

namespace App\Console\Commands;

use App\Enums\AssessmentStatus;
use App\Models\Assessment;
use App\Services\ExamPacketService;
use App\Services\QuestionSnapshotService;
use Illuminate\Console\Command;

class CacheExamPackets extends Command
{
    protected $signature = 'exams:cache-packets {--assessment=* : ID paket; kosong berarti semua paket terbit}';

    protected $description = 'Siapkan berkas cache soal terenkripsi sebelum sesi ujian ramai';

    public function handle(ExamPacketService $packets, QuestionSnapshotService $snapshots): int
    {
        $failed = false;
        Assessment::query()->where('status', AssessmentStatus::Published)
            ->when($this->option('assessment'), fn ($query) => $query->whereIn('id', $this->option('assessment')))
            ->each(function (Assessment $assessment) use ($packets, $snapshots, &$failed): void {
                if (! $packets->eligible($assessment)) {
                    return;
                }
                $snapshots->snapshotAssessment($assessment);
                if ($packets->packet($assessment)) {
                    $this->info("Paket {$assessment->id} siap.");
                } else {
                    $failed = true;
                    $this->warn("Paket {$assessment->id} belum dapat disiapkan; alur biasa tetap tersedia.");
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
