<?php

namespace App\Services;

use App\Models\AiGeneration;
use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuestionDeletionService
{
    public function blockedReason(Question $question): ?string
    {
        if ($question->assessments()->exists()) {
            return 'Soal masih digunakan dalam paket ujian. Lepaskan soal dari paket terlebih dahulu.';
        }

        foreach (['attempt_question', 'attempt_answers', 'recommendations'] as $table) {
            if (DB::table($table)->where('question_id', $question->id)->exists()) {
                return 'Soal tidak dapat dihapus karena digunakan dalam riwayat ujian siswa.';
            }
        }

        return null;
    }

    public function delete(Request $request, Question $question, AuditLogger $auditLogger): void
    {
        abort_unless($question->author_id === $request->user()->id, 403, 'Hanya pembuat soal yang dapat menghapus soal.');

        DB::transaction(function () use ($request, $question, $auditLogger): void {
            $question = Question::query()->lockForUpdate()->findOrFail($question->id);
            if ($reason = $this->blockedReason($question)) {
                throw ValidationException::withMessages(['deletion' => $reason]);
            }

            if ($question->story_generation_id) {
                $generation = AiGeneration::query()->lockForUpdate()->find($question->story_generation_id);
                if ($generation) {
                    $payload = $generation->result_payload ?? [];
                    $payload['question_ids'] = collect($payload['question_ids'] ?? [])
                        ->reject(fn ($id): bool => (int) $id === $question->id)->values()->all();
                    $payload['question_count'] = count($payload['question_ids']);
                    $generation->update(['result_payload' => $payload]);
                }
            }

            $auditLogger->log($request, 'question.deleted', $question, [
                'status' => $question->status->value,
                'verification_count' => $question->verifications()->count(),
                'story_generation_id' => $question->story_generation_id,
            ]);
            $question->delete();
        });
    }
}
