<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\ChatMessage;
use App\Services\AuditLogger;
use App\Services\ManualRefreshCache;
use App\Services\StudentPresenceSnapshots;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttemptDeletionController extends Controller
{
    public function __invoke(Request $request, Assessment $assessment, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'school_id' => ['required', 'integer', 'exists:schools,id'],
            'attempt_ids' => ['required', 'array', 'min:1', 'max:500'],
            'attempt_ids.*' => ['required', 'integer', 'distinct'],
            'confirmation' => ['required', Rule::in(['HAPUS'])],
        ]);

        $count = DB::transaction(function () use ($request, $assessment, $audit, $data): int {
            $attempts = Attempt::query()
                ->where('assessment_id', $assessment->id)
                ->whereHas('student', fn ($students) => $students->where('school_id', $data['school_id']))
                ->whereIn('id', $data['attempt_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($attempts->count() !== count($data['attempt_ids'])) {
                throw ValidationException::withMessages([
                    'attempt_ids' => 'Sebagian pengerjaan sudah dihapus atau bukan milik sekolah dan paket yang dipilih. Muat ulang monitoring.',
                ]);
            }

            foreach ($attempts as $attempt) {
                $audit->log($request, 'attempt.deleted', $attempt, [
                    'school_id' => (int) $data['school_id'],
                    'assessment_id' => $assessment->id,
                    'user_id' => $attempt->user_id,
                    'public_id' => $attempt->public_id,
                    'status' => $attempt->status->value,
                    'score' => $attempt->score,
                    'max_score' => $attempt->max_score,
                ]);
            }

            // Chat messages otherwise keep their content with a null attempt_id.
            ChatMessage::query()->whereIn('attempt_id', $attempts->modelKeys())->delete();
            // Foreign keys cascade to answers, question snapshots, results,
            // recommendations, events, and AI generations for these attempts.
            Attempt::query()->whereKey($attempts->modelKeys())->delete();

            foreach ($attempts as $attempt) {
                Cache::forget(StudentPresenceSnapshots::key($attempt->user_id));
            }

            return $attempts->count();
        });

        ManualRefreshCache::forgetMonitoring((int) $data['school_id'], $assessment->id);

        return to_route('monitoring.index', [
            'school_id' => $data['school_id'],
            'assessment_id' => $assessment->id,
        ])->with('success', "{$count} riwayat pengerjaan berhasil dihapus. Siswa dapat memulai kembali sesuai jadwal yang berlaku.");
    }
}
