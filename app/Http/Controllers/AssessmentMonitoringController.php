<?php

namespace App\Http\Controllers;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\AttemptStatus;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\School;
use App\Services\AssessmentAiAnalysisData;
use App\Services\ManualRefreshCache;
use App\Services\MonitoringExcelExport;
use App\Services\QuestionScorer;
use App\Services\QuestionSnapshotService;
use App\Services\StudentQuestionPresenter;
use App\Services\SubAdminContentAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssessmentMonitoringController extends Controller
{
    public function __invoke(
        Request $request,
        QuestionScorer $scorer,
        QuestionSnapshotService $snapshotService,
        AssessmentAiAnalysisData $analysisData,
    ): Response {
        return Inertia::render('Monitoring/Index', $this->pageData($request, $scorer, $snapshotService, $analysisData));
    }

    public function export(
        Request $request,
        QuestionScorer $scorer,
        QuestionSnapshotService $snapshotService,
        AssessmentAiAnalysisData $analysisData,
        MonitoringExcelExport $export,
    ): StreamedResponse {
        $request->validate(['assessment_id' => ['required', 'integer', 'min:1']]);
        $data = $this->pageData($request, $scorer, $snapshotService, $analysisData);
        abort_unless($data['selectedAssessmentId'] === $request->integer('assessment_id'), 404);
        abort_if($data['contentLocked'], 403);
        abort_unless($data['monitor'], 404);

        return $export->download($data['monitor'], $data['selectedSchool']);
    }

    private function pageData(
        Request $request,
        QuestionScorer $scorer,
        QuestionSnapshotService $snapshotService,
        AssessmentAiAnalysisData $analysisData,
    ): array {
        $isAdmin = $request->user()->canReadAdminData();
        $schools = $isAdmin
            ? School::query()->whereNotNull('npsn')->orderBy('name')->get(['id', 'name', 'npsn'])
            : collect();
        $selectedSchool = $isAdmin
            ? ($request->filled('school_id')
                ? $schools->firstWhere('id', $request->integer('school_id'))
                : $schools->first())
            : $request->user()->school;

        if ($isAdmin && $request->filled('school_id')) {
            abort_unless($selectedSchool, 404);
        }

        $schoolId = $selectedSchool?->id;
        $schoolNpsn = (string) ($selectedSchool?->npsn ?? '');

        $assessments = collect($schoolId
            ? app(ManualRefreshCache::class)->get("monitoring:overview:v1:{$schoolId}", 120,
                fn (): array => ['assessments' => $this->schoolAssessments($schoolId, $schoolNpsn)], $schoolNpsn)['assessments']
            : []);
        $selectedAssessmentId = $request->integer('assessment_id');
        if (! $assessments->contains('id', $selectedAssessmentId)) {
            $selectedAssessmentId = data_get($assessments->first(fn (array $assessment): bool => collect($assessment['schedules'])->contains(
                fn (array $schedule): bool => CarbonImmutable::parse($schedule['starts_at'])->lte(now())
                    && CarbonImmutable::parse($schedule['ends_at'])->gt(now()),
            )), 'id')
                ?? data_get($assessments->firstWhere('in_progress_count', '>', 0), 'id')
                ?? data_get($assessments->first(), 'id');
        }

        $contentLocked = app(SubAdminContentAccess::class)->restricted()
            && in_array($selectedAssessmentId, app(SubAdminContentAccess::class)->lockedAssessmentIds(), true);

        $reviewReleased = $isAdmin || ($selectedAssessmentId
            && Assessment::query()->findOrFail($selectedAssessmentId)->reviewIsReleased());

        return [
            'contentLocked' => $contentLocked,
            'canChooseSchool' => $isAdmin,
            'canDeleteAttempts' => $isAdmin,
            'schools' => $schools,
            'selectedSchoolId' => $schoolId,
            'selectedSchool' => $selectedSchool?->only(['id', 'name', 'npsn']),
            'assessments' => $assessments->map(fn (array $assessment): array => collect($assessment)->except('schedules')->all()),
            'selectedAssessmentId' => $selectedAssessmentId,
            'monitor' => $selectedAssessmentId && ! $contentLocked
                ? $this->presentMonitor(app(ManualRefreshCache::class)->get("monitoring:matrix:v1:{$schoolId}:{$selectedAssessmentId}", 120,
                    fn (): array => $this->monitor($selectedAssessmentId, $schoolId, $scorer, $snapshotService)), $isAdmin, $reviewReleased)
                : null,
            'aiAnalysis' => fn () => config('assessment.monitoring_analysis_enabled') && $selectedAssessmentId && ! $contentLocked && $reviewReleased
                ? app(ManualRefreshCache::class)->get("monitoring:analysis:v1:{$schoolId}:{$selectedAssessmentId}", 120,
                    fn (): array => $this->aiAnalysis($selectedAssessmentId, $schoolId, $analysisData))
                : null,
        ];
    }

    private function presentMonitor(array $monitor, bool $isAdmin, bool $reviewReleased): array
    {
        // Apply access rules after reading the shared cache, using the current release time.
        $monitor['correctness_released'] = $reviewReleased;
        $monitor['rows'] = array_map(function (array $row) use ($isAdmin, $reviewReleased): array {
            $row['correctness_visible'] = $isAdmin || ($reviewReleased && $row['achievement_is_final']);
            if (! $row['correctness_visible']) {
                $row['correct_count'] = null;
                $row['incorrect_count'] = null;
                $row['cells'] = array_map(function (array $cell): array {
                    $cell['status'] = $cell['answered'] ? 'answered' : 'unanswered';

                    return $cell;
                }, $row['cells']);
            }
            if (! $isAdmin && ! $row['achievement_is_final']) {
                $row['score'] = null;
                $row['max_score'] = null;
                $row['achievement_percentage'] = null;
            }

            return $row;
        }, $monitor['rows']);

        $finalRows = collect($monitor['rows'])->where('achievement_is_final', true);
        $monitor['school_average_count'] = $finalRows->count();
        $monitor['school_average_percentage'] = $finalRows->isEmpty() ? null : round(
            $finalRows->avg(fn (array $row): float => $row['max_score'] > 0
                ? $row['score'] / $row['max_score'] * 100
                : 0),
            2,
        );

        return $monitor;
    }

    private function schoolAssessments(int $schoolId, string $schoolNpsn): array
    {
        return Assessment::query()
            ->where(function ($query) use ($schoolId, $schoolNpsn): void {
                $query->whereHas('schedules', fn ($schedules) => $schedules->where('school_npsn', $schoolNpsn))
                    ->orWhereHas('attempts.student', fn ($students) => $students->where('school_id', $schoolId));
            })
            ->withCount([
                'attempts as school_attempts_count' => fn ($attempts) => $attempts
                    ->whereHas('student', fn ($students) => $students->where('school_id', $schoolId)),
                'attempts as school_in_progress_count' => fn ($attempts) => $attempts
                    ->where('status', AttemptStatus::InProgress)
                    ->whereHas('student', fn ($students) => $students->where('school_id', $schoolId)),
            ])
            ->with(['schedules' => fn ($schedules) => $schedules->where('school_npsn', $schoolNpsn)->latest('starts_at')])
            ->latest('updated_at')->get(['id', 'title', 'grade_level', 'duration_minutes'])
            ->map(fn (Assessment $assessment): array => [
                'id' => $assessment->id, 'title' => $assessment->title,
                'grade_level' => $assessment->grade_level, 'duration_minutes' => $assessment->duration_minutes,
                'attempts_count' => $assessment->school_attempts_count,
                'in_progress_count' => $assessment->school_in_progress_count,
                'schedule' => $assessment->schedules->first()?->only(['starts_at', 'ends_at', 'session_number']),
                // Keep every school schedule for choosing the currently active package at request time.
                'schedules' => $assessment->schedules->map(fn ($schedule): array => $schedule->only(['starts_at', 'ends_at']))->all(),
            ])->all();
    }

    private function aiAnalysis(
        int $assessmentId,
        int $schoolId,
        AssessmentAiAnalysisData $analysisData,
    ): array {
        $assessment = Assessment::query()->findOrFail($assessmentId);
        $context = $analysisData->build($assessment, $schoolId);
        $ids = array_column($context['difficult_questions'], 'question_id');
        // Use the same first submitted snapshot as the aggregate statistics.
        $firstSnapshots = DB::table('attempt_question')
            ->join('attempts', 'attempts.id', '=', 'attempt_question.attempt_id')
            ->join('users', 'users.id', '=', 'attempts.user_id')
            ->where('attempts.assessment_id', $assessmentId)->where('users.school_id', $schoolId)
            ->where('attempts.archive_slot', 0)
            ->where('attempts.status', AttemptStatus::Submitted->value)
            ->whereIn('attempt_question.question_id', $ids)
            ->groupBy('attempt_question.question_id')->selectRaw('MIN(attempts.id) as first_attempt_id')->pluck('first_attempt_id');
        $snapshots = DB::table('attempt_question')->whereIn('attempt_id', $firstSnapshots)->whereIn('question_id', $ids)
            ->orderBy('attempt_id')->get()->unique('question_id')->keyBy('question_id');
        $previewQuestions = Question::with(['options', 'competency.subject'])->whereIn('id', $ids)->get()->keyBy('id');
        $previews = [];
        foreach ($ids as $index => $id) {
            if (! isset($previewQuestions[$id], $snapshots[$id])) {
                continue;
            }
            $question = $previewQuestions[$id];
            $question->setRelation('pivot', new Pivot(['snapshot' => $snapshots[$id]->snapshot]));
            $previews[$id] = app(StudentQuestionPresenter::class)->present($question, $index);
        }
        $generation = AiGeneration::query()
            ->where('school_id', $schoolId)
            ->where('assessment_id', $assessmentId)
            ->where('type', AiGenerationType::SchoolAssessmentAnalysis)
            ->latest('id')
            ->first();

        return [
            'sample_size' => $context['sample_size'],
            'weak_competencies' => $context['weak_competencies'],
            'difficult_questions' => collect($context['difficult_questions'])->map(fn (array $question): array => [
                'question_id' => $question['question_id'],
                'title' => $question['title'],
                'competency_code' => $question['competency_code'],
                'competency_name' => $question['competency_name'],
                'response_count' => $question['response_count'],
                'incorrect_count' => $question['incorrect_count'],
                'incorrect_percentage' => $question['incorrect_percentage'],
                'preview' => $previews[$question['question_id']] ?? null,
            ])->all(),
            'generation' => $generation ? [
                'id' => $generation->id,
                'status' => $generation->status->value,
                'provider' => $generation->provider,
                'model' => $generation->model,
                'is_stale' => $generation->input_hash !== $analysisData->hash($context),
                'result' => $generation->status === AiGenerationStatus::Completed
                    ? $generation->result_payload
                    : null,
                'error' => $generation->status === AiGenerationStatus::Failed
                    ? 'Analisis AI gagal diproses. Silakan jalankan ulang.'
                    : null,
                'created_at' => $generation->created_at,
                'completed_at' => $generation->status === AiGenerationStatus::Completed
                    ? $generation->updated_at
                    : null,
            ] : null,
        ];
    }

    private function monitor(
        int $assessmentId,
        int $schoolId,
        QuestionScorer $scorer,
        QuestionSnapshotService $snapshotService,
    ): array {
        $assessment = Assessment::query()->findOrFail($assessmentId);
        $attempts = Attempt::query()
            ->where('assessment_id', $assessmentId)
            ->whereHas('student', fn ($students) => $students->where('school_id', $schoolId))
            ->with([
                'student:id,name,student_identifier,grade_level',
                'questions.options',
                'answers:id,attempt_id,question_id,response,is_correct,answered_at',
            ])
            ->orderBy('started_at')
            ->get();
        $shuffleQuestions = (bool) data_get($assessment->settings, 'shuffle_questions', false);
        $questionCount = max(
            (int) data_get($assessment->settings, 'question_count', 0),
            $attempts->max(fn (Attempt $attempt): int => $attempt->questions->count()) ?? 0,
        );

        $rows = $attempts->map(function (Attempt $attempt) use ($scorer, $snapshotService, $shuffleQuestions): array {
            $answers = $attempt->answers->keyBy('question_id');
            $questions = $this->orderedQuestions($attempt, $shuffleQuestions);
            $cells = $questions->values()->map(function (Question $question, int $index) use ($answers, $attempt, $scorer, $snapshotService): array {
                $answer = $answers->get($question->id);
                $answered = $this->hasResponse($answer?->response);
                $isCorrect = $answer?->is_correct;

                if ($answered && $isCorrect === null) {
                    $isCorrect = $scorer->isCorrect($question, $answer->response, $snapshotService->forQuestion($question));
                }

                $status = match (true) {
                    $answered && $isCorrect === true => 'correct',
                    $answered || $attempt->status === AttemptStatus::Submitted => 'incorrect',
                    default => 'unanswered',
                };

                return [
                    'position' => $index + 1,
                    'question_id' => $question->id,
                    'label' => $question->title ?: $question->prompt,
                    'answered' => $answered,
                    'status' => $status,
                ];
            });

            $final = $attempt->status === AttemptStatus::Submitted;
            $correctIds = $cells->where('status', 'correct')->pluck('question_id');
            $score = $final ? (float) $attempt->score
                : (float) $questions->whereIn('id', $correctIds)->sum(fn (Question $question) => (float) $question->pivot->points);
            $maxScore = $final ? (float) $attempt->max_score
                : (float) $questions->sum(fn (Question $question) => (float) $question->pivot->points);

            return [
                'attempt_id' => $attempt->id,
                'student' => [
                    'name' => $attempt->student->name,
                    'nisn' => $attempt->student->student_identifier,
                    'grade_level' => $attempt->student->grade_level,
                ],
                'status' => $attempt->status->value,
                'started_at' => $attempt->started_at,
                'submitted_at' => $attempt->submitted_at,
                'answered_count' => $cells->where('answered', true)->count(),
                'correct_count' => $cells->where('status', 'correct')->count(),
                'incorrect_count' => $cells->where('status', 'incorrect')->count(),
                'score' => $score,
                'max_score' => $maxScore,
                'achievement_percentage' => $maxScore > 0 ? (int) round($score / $maxScore * 100) : 0,
                'achievement_is_final' => $final,
                'cells' => $cells,
            ];
        });

        return [
            'assessment' => [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'grade_level' => $assessment->grade_level,
                'duration_minutes' => $assessment->duration_minutes,
            ],
            'question_count' => $questionCount,
            'participant_count' => $rows->count(),
            'in_progress_count' => $rows->where('status', AttemptStatus::InProgress->value)->count(),
            'submitted_count' => $rows->whereIn('status', [AttemptStatus::Submitted->value, AttemptStatus::Processing->value])->count(),
            'rows' => $rows,
            'refreshed_at' => now()->toIso8601String(),
        ];
    }

    private function orderedQuestions(Attempt $attempt, bool $shuffleQuestions): Collection
    {
        if (! $shuffleQuestions) {
            return $attempt->questions;
        }

        return $attempt->questions->sortBy(
            fn (Question $question): string => hash('sha256', "{$attempt->public_id}:question:{$question->id}"),
        )->values();
    }

    private function hasResponse(?array $response): bool
    {
        return collect($response ?? [])->contains(function (mixed $value): bool {
            if (is_array($value)) {
                return $value !== [];
            }

            return trim((string) $value) !== '';
        });
    }
}
