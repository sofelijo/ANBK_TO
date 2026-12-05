<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Services\AnalyticsCache;
use App\Services\TogetherRankingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RankingController extends Controller
{
    public function __invoke(Request $request, TogetherRankingService $ranking): Response
    {
        $request->validate([
            'assessment_id' => ['nullable', 'integer', 'min:1'],
            'subdistrict' => ['nullable', 'string', 'max:60'],
        ]);
        $subdistrict = in_array($request->input('subdistrict'), School::SUBDISTRICTS, true)
            ? $request->input('subdistrict') : null;
        $key = 'rankings:'.($request->integer('assessment_id') ?: 'all').':'.($subdistrict ?? 'all');

        return Inertia::render('Rankings/Index', app(AnalyticsCache::class)->remember(
            $key, 120, fn (): array => $this->rankingData($request, $ranking),
        ));
    }

    /** @return array<string, mixed> */
    private function rankingData(Request $request, TogetherRankingService $ranking): array
    {
        $togetherAssessments = $ranking->assessments();
        $assessments = $ranking->selectableAssessments();
        $selectedAssessment = $request->integer('assessment_id')
            ? $assessments->firstWhere('id', $request->integer('assessment_id'))
            : null;
        $selectedSubdistrict = in_array($request->string('subdistrict')->toString(), School::SUBDISTRICTS, true)
            ? $request->string('subdistrict')->toString()
            : null;

        if ($assessments->isEmpty()) {
            return [
                'assessments' => [],
                'selectedAssessment' => null,
                'selectedSubdistrict' => null,
                'subdistricts' => School::SUBDISTRICTS,
                'rankings' => [],
                'schoolRankings' => [],
                'districtRankings' => [],
                'cumulativeAssessmentCount' => 0,
            ];
        }

        $allAttempts = $ranking->attempts($selectedAssessment);
        $attempts = $selectedSubdistrict
            ? $allAttempts->where('school.subdistrict', $selectedSubdistrict)->values()
            : $allAttempts;

        return [
            'assessments' => $assessments->map(fn ($assessment): array => $ranking->assessmentData($assessment))->all(),
            'selectedAssessment' => $selectedAssessment
                ? $ranking->assessmentData($selectedAssessment)
                : null,
            'selectedSubdistrict' => $selectedSubdistrict,
            'subdistricts' => School::SUBDISTRICTS,
            'rankings' => $ranking->individuals($attempts)
                ->map(fn (array $row): array => collect($row)->except('attempts')->all())->all(),
            'schoolRankings' => $ranking->schools($attempts)->all(),
            'districtRankings' => $ranking->districts($allAttempts)->all(),
            'cumulativeAssessmentCount' => $togetherAssessments->count(),
            'updatedAt' => now()->toIso8601String(),
        ];
    }
}
