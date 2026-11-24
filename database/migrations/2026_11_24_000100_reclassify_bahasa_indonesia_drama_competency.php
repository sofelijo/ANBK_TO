<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $competencies = DB::table('competencies')
            ->whereIn('subject_id', DB::table('subjects')->select('id')->where('code', 'BIND'))
            ->whereNull('parent_id')
            ->where('grade_level', 6)
            ->where('code', 'BIND-INFO-PIDATO')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('competencies as canonical')
                ->where('canonical.code', 'BIND-FIKSI-DRAMA')
                ->where(fn ($scope) => $scope->whereColumn('canonical.school_id', 'competencies.school_id')
                    ->orWhere(fn ($global) => $global->whereNull('canonical.school_id')->whereNull('competencies.school_id'))));

        $ids = $competencies->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table('competencies')->whereIn('id', $ids)->update([
            'code' => 'BIND-FIKSI-DRAMA',
            'domain' => 'Fiksi',
            'name' => 'Fiksi – Drama',
            'updated_at' => now(),
        ]);

        DB::table('ai_generations')
            ->where('request_payload->competency_code', 'BIND-INFO-PIDATO')
            ->lockForUpdate()
            ->chunkById(100, function ($generations) use ($ids): void {
                foreach ($generations as $generation) {
                    $payload = json_decode($generation->request_payload, true, flags: JSON_THROW_ON_ERROR);
                    if (! $ids->contains($payload['competency_id'] ?? null)) {
                        continue;
                    }

                    $payload['competency_code'] = 'BIND-FIKSI-DRAMA';
                    $payload['competency_name'] = 'Fiksi – Drama';

                    DB::table('ai_generations')->where('id', $generation->id)->update([
                        'request_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    ]);
                }
            }, 'id');
    }

    public function down(): void
    {
        // The previous label differed across installations.
    }
};
