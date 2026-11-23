<?php

namespace App\Console\Commands;

use App\Services\StimulusFontNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JsonException;

class NormalizeStimulusFonts extends Command
{
    protected $signature = 'questions:normalize-stimulus-fonts {--apply : Simpan perubahan; tanpa opsi ini hanya pemeriksaan}';

    protected $description = 'Samakan jenis huruf stimulus lama dengan font soal tanpa mengubah jawaban atau ukuran huruf';

    public function handle(StimulusFontNormalizer $normalizer): int
    {
        $apply = (bool) $this->option('apply');
        $counts = [];
        DB::transaction(function () use ($normalizer, $apply, &$counts): void {
            foreach (['questions', 'ai_generations', 'assessment_question', 'attempt_question'] as $table) {
                $counts[$table] = 0;
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $columns = match ($table) {
                    'questions' => ['metadata', 'stimulus'],
                    'ai_generations' => ['request_payload', 'result_payload'],
                    default => ['snapshot'],
                };
                $query = DB::table($table)->select(['id', ...$columns]);
                $query->orderBy('id')->chunkById(100, function ($rows) use ($table, $columns, $normalizer, $apply, &$counts): void {
                    foreach ($rows as $row) {
                        // Read each row again under a lock so simultaneous edits are preserved.
                        if ($apply) {
                            $row = DB::table($table)->where('id', $row->id)->lockForUpdate()->first();
                            if ($row === null) {
                                continue;
                            }
                        }
                        $updates = [];
                        foreach ($columns as $column) {
                            $raw = $row->{$column};
                            if ($column === 'stimulus') {
                                $new = $normalizer->richText($raw);
                            } else {
                                if ($raw === null && ! ($table === 'questions' && $column === 'metadata')) {
                                    continue;
                                }
                                $old = $raw === null ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                                if ($old === null) {
                                    if ($column !== 'metadata') {
                                        continue;
                                    }
                                    $old = [];
                                }
                                if ($column === 'snapshot' && $old === []) {
                                    continue;
                                }
                                if (! is_array($old)) {
                                    throw new JsonException("{$table}.{$column}: expected JSON object or array");
                                }
                                $data = match ($column) {
                                    'metadata' => $normalizer->metadata($old),
                                    'snapshot' => $normalizer->snapshot($old),
                                    default => $normalizer->payload($old),
                                };
                                if ($data === $old) {
                                    continue;
                                }
                                $new = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            }
                            if ($new !== $raw) {
                                $updates[$column] = $new;
                            }
                        }
                        if ($updates !== []) {
                            $counts[$table]++;
                            if ($apply) {
                                DB::table($table)->where('id', $row->id)->update($updates);
                            }
                        }
                    }
                });
            }
        });
        $this->line(json_encode(['mode' => $apply ? 'applied' : 'dry-run', 'changed_rows' => $counts], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
