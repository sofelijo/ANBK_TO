<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class StudentQuestionPreview
{
    public function __construct(private StudentQuestionPresenter $presenter) {}

    public function attempt(Collection $questions, string $key, string $title): array
    {
        // Bank questions have no assessment duration or package-specific settings yet.
        return [
            'public_id' => $key,
            'remaining_seconds' => 3600,
            'assessment' => [
                'title' => $title,
                'duration_minutes' => 60,
                'type_label' => 'Try Out Adaptif',
                'show_navigation' => true,
                'require_all_answers' => false,
            ],
            'questions' => $questions->values()->map(fn (Question $question, int $index): array => $this->presenter->present($question, $index)),
        ];
    }

    public function render(Collection $questions, string $key, string $title): Response
    {
        abort_if($questions->isEmpty(), 409, 'Tambahkan soal sebelum membuka pratinjau siswa.');

        return Inertia::render('Attempts/Show', [
            'preview' => true,
            'attempt' => $this->attempt($questions, $key, $title),
        ]);
    }
}
