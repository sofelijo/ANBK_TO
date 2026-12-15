<?php

namespace App\Console\Commands;

use App\Models\Assessment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncTogetherQuestionPools extends Command
{
    protected $signature = 'assessments:sync-together-question-pools {--apply : Selaraskan kandidat dengan soal paket tanpa mengubah riwayat pengerjaan}';

    protected $description = 'Memeriksa atau menyelaraskan kandidat soal Try Out Bersama dengan soal yang tercantum dalam paket';

    public function handle(): int
    {
        $changed = 0;
        Assessment::query()->where('settings->type', Assessment::TYPE_TOGETHER)->orderBy('id')->eachById(function (Assessment $assessment) use (&$changed): void {
            DB::transaction(function () use ($assessment, &$changed): void {
                $locked = Assessment::query()->lockForUpdate()->findOrFail($assessment->id);
                if (! $locked->requiresSchoolSchedule()) {
                    return;
                }
                $ids = $locked->questions()->get()->modelKeys();
                $candidates = array_map('intval', data_get($locked->settings, 'candidate_question_ids', []));
                if ($candidates === $ids) {
                    return;
                }
                $changed++;
                $this->line("Paket #{$locked->id}: ".count($candidates).' kandidat → '.count($ids).' soal paket.');
                if ($this->option('apply')) {
                    $locked->update(['settings' => [...($locked->settings ?? []), 'candidate_question_ids' => $ids]]);
                }
            });
        });
        $this->info($this->option('apply') ? "{$changed} paket diselaraskan. Riwayat pengerjaan tetap tersimpan." : "{$changed} paket perlu diselaraskan. Gunakan --apply untuk menerapkan.");

        return self::SUCCESS;
    }
}
