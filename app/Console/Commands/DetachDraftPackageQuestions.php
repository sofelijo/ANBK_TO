<?php

namespace App\Console\Commands;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Models\Assessment;
use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DetachDraftPackageQuestions extends Command
{
    protected $signature = 'assessments:detach-drafts {--apply : Lepas relasi draft dari paket penyusunan yang belum dipakai}';

    protected $description = 'Memeriksa atau melepas soal draft dari paket draft tanpa menghapus isi soal maupun riwayat ujian';

    public function handle(): int
    {
        $count = DB::transaction(function (): int {
            $count = 0;
            $assessments = Assessment::query()
                ->where('status', AssessmentStatus::Draft)
                ->whereDoesntHave('attempts')
                ->whereHas('questions', fn ($query) => $query->where('status', QuestionStatus::Draft))
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($assessments as $assessment) {
                $ids = $assessment->questions()
                    ->where('status', QuestionStatus::Draft)
                    ->wherePivotNull('snapshot')
                    ->lockForUpdate()->get()->modelKeys();
                $count += count($ids);
                if (! $this->option('apply') || $ids === []) {
                    continue;
                }

                $assessment->questions()->detach($ids);
                AuditLog::create([
                    'action' => 'assessment.draft_questions_detached',
                    'auditable_type' => $assessment->getMorphClass(),
                    'auditable_id' => $assessment->id,
                    'metadata' => ['question_ids' => $ids],
                    'created_at' => now(),
                ]);
            }

            return $count;
        });

        $this->info($this->option('apply') ? "{$count} relasi soal draft dilepas; isi soal tetap tersimpan." : "{$count} relasi soal draft dapat dilepas. Gunakan --apply untuk menerapkan.");

        return self::SUCCESS;
    }
}
