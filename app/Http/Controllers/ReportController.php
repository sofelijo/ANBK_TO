<?php

namespace App\Http\Controllers;

use App\Enums\AttemptStatus;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\CompetencyResult;
use App\Services\AnalyticsCache;
use App\Services\AuditLogger;
use App\Services\ItemAnalysisService;
use App\Services\SubAdminContentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, ItemAnalysisService $itemAnalysisService): Response
    {
        $request->validate([
            'assessment_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'show_analysis' => ['nullable', 'boolean'],
        ]);
        $assessments = Assessment::query()
            ->latest()
            ->get(['id', 'title', 'grade_level']);
        $assessment = $this->selectedAssessment($request);

        if (! $assessment) {
            return Inertia::render('Reports/Index', [
                'assessments' => $assessments,
                'selectedAssessmentId' => null,
                'summary' => null,
                'students' => [],
                'competencies' => [],
                'items' => [],
                'itemAnalysis' => null,
            ]);
        }

        $attemptsQuery = $this->attemptsQuery($request, $assessment);
        $scope = $request->user()->canReadAdminData() ? 'all' : 'school:'.($request->user()->school_id ?? 'none');
        $cache = app(AnalyticsCache::class);
        $summary = $cache->remember("report:{$assessment->id}:{$scope}:summary", 120, function () use ($attemptsQuery): array {
            // Calculate the summary in SQL instead of hydrating every student's attempt.
            $percentage = 'CASE WHEN max_score > 0 THEN ROUND(score * 100.0 / max_score, 2) ELSE 0 END';
            $metrics = (clone $attemptsQuery)
                ->selectRaw("COUNT(*) as completed, AVG({$percentage}) as average, MAX({$percentage}) as highest, MIN({$percentage}) as lowest")
                ->first();

            return [
                'completed' => (int) $metrics->completed,
                'average' => round((float) $metrics->average, 2),
                'highest' => round((float) $metrics->highest, 2),
                'lowest' => round((float) $metrics->lowest, 2),
                'updatedAt' => now()->toIso8601String(),
            ];
        });
        $students = (clone $attemptsQuery)
            ->select(['id', 'user_id', 'score', 'max_score', 'duration_seconds', 'submitted_at'])
            ->with('student:id,name,student_identifier,grade_level')
            ->withCount('events')
            ->orderByDesc('score')
            ->orderBy('id')
            ->simplePaginate(50)
            ->withQueryString();

        $access = app(SubAdminContentAccess::class);
        $analysisAllowed = ! $access->restricted();
        $analysisLoaded = $analysisAllowed && $request->boolean('show_analysis');
        $itemAnalysis = $analysisLoaded
            ? $cache->remember("report:{$assessment->id}:items", 300, fn (): array => collect($itemAnalysisService->analyze($assessment))->toArray())
            : null;

        return Inertia::render('Reports/Index', [
            'assessments' => $assessments,
            'selectedAssessmentId' => $assessment->id,
            'summary' => $summary,
            'students' => $students->getCollection()->map(fn (Attempt $attempt): array => [
                'id' => $attempt->id,
                'name' => $attempt->student->name,
                'student_identifier' => $attempt->student->student_identifier,
                'grade_level' => $attempt->student->grade_level,
                'score' => (float) $attempt->score,
                'max_score' => (float) $attempt->max_score,
                'percentage' => $this->percentage($attempt),
                'duration_seconds' => $attempt->duration_seconds,
                'events_count' => $attempt->events_count,
                'submitted_at' => $attempt->submitted_at,
            ]),
            'studentPagination' => [
                'currentPage' => $students->currentPage(),
                'previousPageUrl' => $students->previousPageUrl(),
                'nextPageUrl' => $students->nextPageUrl(),
            ],
            'competencies' => $cache->remember(
                "report:{$assessment->id}:{$scope}:competencies", 120,
                fn (): array => $this->competencyStats($assessment, $request)->toArray(),
            ),
            'items' => $itemAnalysis['items'] ?? [],
            'itemAnalysis' => $itemAnalysis ? collect($itemAnalysis)->except('items')->all() : null,
            'analysisAllowed' => $analysisAllowed,
            'analysisLoaded' => $analysisLoaded,
        ]);
    }

    private function attemptsQuery(Request $request, Assessment $assessment): Builder
    {
        return Attempt::query()
            ->where('assessment_id', $assessment->id)
            ->when(
                ! $request->user()->canReadAdminData(),
                fn ($query) => $query->whereHas('student', fn ($students) => $students->where('school_id', $request->user()->school_id)),
            )
            ->where('status', AttemptStatus::Submitted);
    }

    public function export(Request $request, AuditLogger $auditLogger): StreamedResponse
    {
        $assessment = Assessment::query()
            ->findOrFail($request->integer('assessment_id'));
        $attempts = $this->attemptsQuery($request, $assessment)
            ->select(['id', 'user_id', 'score', 'max_score', 'duration_seconds', 'submitted_at'])
            ->with('student:id,name,student_identifier,grade_level');
        $auditLogger->log($request, 'report.exported', $assessment, ['format' => 'csv']);

        return response()->streamDownload(function () use ($attempts): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, ['NIS', 'Nama', 'Kelas', 'Nilai', 'Skor', 'Skor Maksimal', 'Durasi Detik', 'Selesai']);
            foreach ($attempts->lazyById(200) as $attempt) {
                fputcsv($stream, [
                    $attempt->student->student_identifier,
                    $attempt->student->name,
                    $attempt->student->grade_level,
                    $this->percentage($attempt),
                    $attempt->score,
                    $attempt->max_score,
                    $attempt->duration_seconds,
                    $attempt->submitted_at?->toIso8601String(),
                ]);
            }
            fclose($stream);
        }, "hasil-try-out-{$assessment->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function selectedAssessment(Request $request): ?Assessment
    {
        $id = $request->integer('assessment_id');
        if (! $id) {
            return null;
        }

        return Assessment::query()
            ->findOrFail($id);
    }

    private function competencyStats(Assessment $assessment, Request $request): Collection
    {
        return CompetencyResult::query()
            ->select('competency_id')
            ->selectRaw('AVG(percentage) as average_percentage')
            ->selectRaw('COUNT(*) as student_count')
            ->whereHas('attempt', fn ($query) => $query
                ->where('assessment_id', $assessment->id)
                ->where('status', AttemptStatus::Submitted)
                ->when(
                    ! $request->user()->canReadAdminData(),
                    fn ($query) => $query->whereHas('student', fn ($students) => $students->where('school_id', $request->user()->school_id)),
                ))
            ->with('competency:id,code,domain,name')
            ->groupBy('competency_id')
            ->orderBy('average_percentage')
            ->get()
            ->map(fn (CompetencyResult $result): array => [
                'competency' => $result->competency?->only(['id', 'code', 'domain', 'name']),
                'average_percentage' => round((float) $result->average_percentage, 2),
                'student_count' => (int) $result->student_count,
            ]);
    }

    private function percentage(Attempt $attempt): float
    {
        return (float) $attempt->max_score > 0
            ? round(((float) $attempt->score / (float) $attempt->max_score) * 100, 2)
            : 0;
    }
}
