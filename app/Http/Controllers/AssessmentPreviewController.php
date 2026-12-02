<?php

namespace App\Http\Controllers;

use App\Models\Assessment;
use App\Models\Question;
use App\Services\QuestionReviewPresenter;
use App\Services\QuestionScorer;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AssessmentPreviewController extends Controller
{
    public function saveAnswers(Request $request, Assessment $assessment, string $token): JsonResponse
    {
        $preview = $this->preview($request, $assessment, $token);
        if (isset($preview['result'])) {
            return response()->json(['code' => 'closed', 'message' => 'Coba paket sudah selesai.'], 409);
        }
        $data = $request->validate($this->answerRules() + [
            'answers.*.expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);
        $known = array_column($preview['questions'], 'id');
        $versions = [];
        foreach ($data['answers'] as $entry) {
            $entry['question_id'] = (int) $entry['question_id'];
            $entry['response'] ??= [];
            abort_unless(in_array($entry['question_id'], $known, true), 404);
            $previous = $preview['answers'][$entry['question_id']] ?? ['version' => 0, 'response' => null];
            $same = $previous['response'] === $entry['response'];
            if ((int) $entry['expected_version'] !== $previous['version'] && ! $same) {
                return response()->json(['code' => 'conflict', 'message' => 'Jawaban sudah berubah dari tab lain. Muat ulang halaman ini.'], 409);
            }
            $versions[$entry['question_id']] = $same ? $previous['version'] : $previous['version'] + 1;
            $preview['answers'][$entry['question_id']] = ['response' => $entry['response'], 'version' => $versions[$entry['question_id']]];
        }
        $request->session()->put("assessment_previews.{$token}", $preview);

        return response()->json(['versions' => (object) $versions]);
    }

    public function submit(Request $request, Assessment $assessment, string $token, QuestionScorer $scorer, QuestionSnapshotService $snapshots): RedirectResponse
    {
        $preview = $this->preview($request, $assessment, $token);
        if (! isset($preview['result'])) {
            $data = $request->validate($this->answerRules());
            $answers = collect($data['answers'])->keyBy('question_id');
            abort_unless($answers->keys()->diff(array_column($preview['questions'], 'id'))->isEmpty(), 422);
            $score = 0.0;
            $maxScore = 0.0;
            $competencies = [];
            $reviews = [];
            foreach ($preview['questions'] as $entry) {
                $snapshot = $entry['snapshot'];
                $correct = $scorer->isCorrect(new Question, $answers->get($entry['id'])['response'] ?? null, $snapshot);
                $score += $correct ? $entry['points'] : 0;
                $maxScore += $entry['points'];
                $id = $entry['competency']['id'];
                $competencies[$id] ??= ['id' => $id, 'competency' => $entry['competency'], 'correct_count' => 0, 'question_count' => 0];
                $competencies[$id]['correct_count'] += $correct ? 1 : 0;
                $competencies[$id]['question_count']++;
                $question = (new Question)->forceFill(['id' => $entry['id'], 'competency_id' => $snapshot['competency_id'], 'type' => $snapshot['type']]);
                $question->setRelation('pivot', new Pivot(['snapshot' => json_encode($snapshot)]));
                $original = collect($preview['attempt']['questions'])->firstWhere('id', $entry['id']);
                $review = app(QuestionReviewPresenter::class)->present(
                    $question, $entry['position'] - 1, "assessment-preview:{$assessment->id}", false,
                    $answers->get($entry['id'])['response'] ?? null, $correct,
                );
                // Preserve exactly the shuffled labels and statement order shown in this preview.
                foreach (['options', 'matching', 'matrix', 'numbered_options'] as $field) {
                    if (array_key_exists($field, $original ?? [])) {
                        $review[$field] = $original[$field];
                    }
                }
                $reviews[] = $review;
            }
            $percentage = $maxScore > 0 ? round($score / $maxScore * 100) : 0;
            $preview['result'] = [
                'preview' => true,
                'retryUrl' => route('assessments.preview', ['assessment' => $assessment, 'restart' => 1]),
                'attempt' => [
                    'public_id' => "assessment-preview:{$token}",
                    'assessment' => ['title' => $preview['title']],
                    'score' => $score, 'max_score' => $maxScore,
                    'summary' => "Kamu menyelesaikan coba paket dengan capaian {$percentage}%. Lihat peta kompetensi dan pembahasan soal untuk meninjau jawabanmu.",
                    'competency_results' => collect($competencies)->map(fn (array $result): array => $result + [
                        'percentage' => round($result['correct_count'] / $result['question_count'] * 100, 2),
                    ])->values()->all(),
                    'recommendations' => [],
                ],
                'questionReviews' => $reviews,
            ];
            $request->session()->put("assessment_previews.{$token}", $preview);
        }

        return to_route('assessments.preview.result', [$assessment, $token]);
    }

    public function result(Request $request, Assessment $assessment, string $token): Response
    {
        $preview = $this->preview($request, $assessment, $token);
        abort_unless(isset($preview['result']), 404);

        return Inertia::render('Attempts/Result', $preview['result']);
    }

    private function preview(Request $request, Assessment $assessment, string $token): array
    {
        abort_unless(preg_match('/^[a-f0-9-]{36}$/D', $token), 404);
        $preview = $request->session()->get("assessment_previews.{$token}");
        abort_unless(is_array($preview)
            && $preview['user_id'] === $request->user()->id
            && $preview['assessment_id'] === $assessment->id
            && $preview['expires_at'] > now()->timestamp, 404);

        return $preview;
    }

    private function answerRules(): array
    {
        return [
            'answers' => ['present', 'array', 'max:1000'],
            'answers.*.question_id' => ['required', 'integer', 'distinct'],
            'answers.*.response' => ['present', 'array'],
            'answers.*.response.option_ids' => ['sometimes', 'array', 'max:100'],
            'answers.*.response.option_ids.*' => ['integer'],
            'answers.*.response.text' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'answers.*.response.matches' => ['sometimes', 'array', 'max:100'],
            'answers.*.response.matches.*' => ['string', 'max:255'],
            'answers.*.response.matrix_answers' => ['sometimes', 'array', 'max:100'],
            'answers.*.response.matrix_answers.*' => ['string', 'max:255'],
        ];
    }
}
