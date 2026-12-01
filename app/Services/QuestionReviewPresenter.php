<?php

namespace App\Services;

use App\Models\Question;

class QuestionReviewPresenter
{
    public function __construct(private StudentQuestionPresenter $student, private QuestionSnapshotService $snapshots) {}

    public function present(Question $question, int $index, string $key, bool $shuffle, ?array $response, bool $correct): array
    {
        $snapshot = $this->snapshots->forQuestion($question);
        $metadata = $snapshot['metadata'] ?? [];

        return $this->student->present($question, $index, $key, $shuffle, $response) + [
            'is_correct' => $correct,
            'correct_option_ids' => collect($snapshot['options'] ?? [])->where('is_correct', true)->pluck('id')->values()->all(),
            'accepted_answers' => $metadata['accepted_answers'] ?? [],
            'correct_matches' => collect($metadata['matching_pairs'] ?? [])->mapWithKeys(fn ($pair) => [(string) $pair['left_id'] => (string) $pair['right_id']])->all(),
            'correct_matrix_answers' => collect($metadata['matrix_rows'] ?? [])->mapWithKeys(fn ($row) => [(string) $row['id'] => (string) $row['correct_column_id']])->all(),
            'explanation' => $snapshot['explanation'] ?? null,
            'explanation_image_url' => $this->snapshots->explanationImageUrl($snapshot),
            'explanation_image_alt' => data_get($metadata, 'explanation_illustration.alt', 'Gambar pembahasan soal'),
        ];
    }
}
