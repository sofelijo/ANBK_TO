<?php

namespace App\Services;

use App\Enums\AttemptStatus;
use App\Enums\QuestionStatus;
use App\Jobs\GenerateAttemptSummary;
use App\Models\Attempt;
use App\Models\Question;
use Illuminate\Support\Facades\DB;

class AttemptSubmissionService
{
    public function __construct(
        private readonly QuestionScorer $scorer,
        private readonly QuestionSnapshotService $snapshotService,
        private readonly StudentChatService $chatService,
    ) {}

    public function submit(Attempt $attempt): Attempt
    {
        return DB::transaction(function () use ($attempt): Attempt {
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($attempt->status === AttemptStatus::Submitted) {
                return $attempt;
            }

            $attempt->load(['assessment', 'questions.options', 'answers']);
            $answers = $attempt->answers->keyBy('question_id');
            $score = 0.0;
            $maxScore = 0.0;
            $competencies = [];
            $answerRows = [];
            $scoredAt = now();

            foreach ($attempt->questions as $question) {
                $snapshot = $this->snapshotService->forQuestion($question);
                $points = (float) $question->pivot->points;
                $answer = $answers->get($question->id);
                $isCorrect = $this->scorer->isCorrect($question, $answer?->response, $snapshot);
                $awarded = $isCorrect ? $points : 0.0;

                $answerRows[] = [
                    'attempt_id' => $attempt->id, 'question_id' => $question->id,
                    'response' => $answer?->response === null ? null : json_encode($answer->response, JSON_THROW_ON_ERROR),
                    'is_correct' => $isCorrect, 'points_awarded' => $awarded,
                    'created_at' => $scoredAt, 'updated_at' => $scoredAt,
                ];

                $score += $awarded;
                $maxScore += $points;
                $competencyId = (int) $snapshot['competency_id'];
                $competencies[$competencyId] ??= ['correct' => 0, 'total' => 0];
                $competencies[$competencyId]['correct'] += $isCorrect ? 1 : 0;
                $competencies[$competencyId]['total']++;
            }

            if ($answerRows !== []) {
                DB::table('attempt_answers')->upsert($answerRows, ['attempt_id', 'question_id'], ['response', 'is_correct', 'points_awarded', 'updated_at']);
            }
            $attempt->load('answers');
            $attempt->competencyResults()->delete();
            $resultRows = [];
            foreach ($competencies as $competencyId => $result) {
                $percentage = $result['total'] > 0
                    ? round(($result['correct'] / $result['total']) * 100, 2)
                    : 0;

                $resultRows[] = [
                    'attempt_id' => $attempt->id, 'competency_id' => $competencyId,
                    'correct_count' => $result['correct'], 'question_count' => $result['total'],
                    'percentage' => $percentage, 'created_at' => $scoredAt, 'updated_at' => $scoredAt,
                ];
            }
            if ($resultRows !== []) {
                DB::table('competency_results')->insert($resultRows);
            }

            $attempt->update([
                'status' => AttemptStatus::Submitted,
                'submitted_at' => $attempt->submitted_at ?? now(),
                'grading_failed_at' => null,
                'duration_seconds' => $attempt->status === AttemptStatus::Processing ? $attempt->duration_seconds : (int) min(
                    $attempt->started_at->diffInSeconds(now()),
                    $attempt->started_at->diffInSeconds($attempt->expiresAt()),
                ),
                'score' => $score,
                'max_score' => $maxScore,
                'summary' => $this->fallbackSummary($score, $maxScore),
            ]);

            $this->buildRecommendations($attempt);
            $this->chatService->postAttemptSummary($attempt->fresh());
            GenerateAttemptSummary::dispatch($attempt->id)->afterCommit();

            return $attempt->refresh();
        });
    }

    private function buildRecommendations(Attempt $attempt): void
    {
        $attempt->recommendations()->delete();
        $results = $attempt->competencyResults()->orderBy('percentage')->get();
        $usedQuestionIds = $attempt->questions->pluck('id');
        $position = 1;

        foreach ($results as $result) {
            $question = Question::query()
                ->where('competency_id', $result->competency_id)
                ->where('grade_level', $attempt->assessment->grade_level)
                ->where('status', QuestionStatus::Published)
                ->whereNotIn('id', $usedQuestionIds)
                ->orderByRaw('ABS(difficulty - ?)', [$this->recommendedDifficulty((float) $result->percentage)])
                ->first();

            if (! $question) {
                $question = $attempt->questions
                    ->first(fn (Question $candidate): bool => $candidate->competency_id === $result->competency_id
                        && ! $attempt->answers->firstWhere('question_id', $candidate->id)?->is_correct
                    );
            }

            if (! $question || $attempt->recommendations()->where('question_id', $question->id)->exists()) {
                continue;
            }

            $attempt->recommendations()->create([
                'competency_id' => $result->competency_id,
                'question_id' => $question->id,
                'position' => $position,
                'reason' => "Latihan untuk kompetensi dengan capaian {$result->percentage}%",
            ]);

            if (++$position > 3) {
                break;
            }
        }
    }

    private function recommendedDifficulty(float $percentage): int
    {
        return match (true) {
            $percentage < 40 => 1,
            $percentage < 75 => 2,
            default => 3,
        };
    }

    private function fallbackSummary(float $score, float $maxScore): string
    {
        $percentage = $maxScore > 0 ? round(($score / $maxScore) * 100) : 0;

        return "Kamu menyelesaikan try out dengan capaian {$percentage}%. Lihat peta kompetensi dan kerjakan latihan yang direkomendasikan untuk memperkuat bagian yang masih lemah.";
    }
}
