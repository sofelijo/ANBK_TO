<?php

namespace App\Services;

use App\Enums\QuestionStatus;
use App\Models\Assessment;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class AttemptQuestionSelector
{
    public function select(Assessment $assessment, User $student): Collection
    {
        $settings = $assessment->settings ?? [];
        $mode = data_get($settings, 'selection_mode', 'manual');

        // Together exams use the published package and its frozen snapshots for every student.
        if ($assessment->requiresSchoolSchedule() || $mode === 'manual') {
            return $assessment->questions()->with('options')->get();
        }

        $targetCount = (int) data_get($settings, 'question_count', $assessment->questions()->count());
        $candidateIds = collect(data_get($settings, 'candidate_question_ids', []))->map(fn ($id): int => (int) $id);
        $baseQuery = Question::query()
            ->with('options')
            ->where('grade_level', $assessment->grade_level)
            ->when(
                $candidateIds->isNotEmpty(),
                fn (Builder $query) => $query->whereIn('id', $candidateIds),
                fn (Builder $query) => $query->where('status', QuestionStatus::Published),
            );

        if ($mode === 'competency') {
            $rows = data_get($settings, 'competency_rows', []);
            $baseQuery->whereIn('competency_id', array_column($rows, 'competency_id'));
        } elseif ($mode === 'blueprint') {
            $rows = data_get($settings, 'blueprint_rows', []);
            $baseQuery->where(function (Builder $query) use ($rows): void {
                foreach ($rows as $row) {
                    $query->orWhere(fn (Builder $match) => $match->where('competency_id', $row['competency_id'])
                        ->where('type', $row['type'])->where('difficulty', $row['difficulty']));
                }
            });
        }

        return app(BundleQuestionSelector::class)->select(
            $this->prioritizeForStudent($baseQuery, $student->id)->get(),
            $targetCount,
            $rows ?? [],
            $mode,
        );
    }

    private function prioritizeForStudent(Builder $query, int $studentId): Builder
    {
        $studentUsage = DB::table('attempt_question')
            ->join('attempts', 'attempts.id', '=', 'attempt_question.attempt_id')
            ->whereColumn('attempt_question.question_id', 'questions.id')
            ->where('attempts.user_id', $studentId)
            ->selectRaw('COUNT(attempts.id)');

        return $query
            ->orderBy($studentUsage)
            ->inRandomOrder();
    }
}
