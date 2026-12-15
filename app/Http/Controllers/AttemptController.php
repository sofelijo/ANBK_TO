<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\Question;
use App\Services\AI\AiManager;
use App\Services\AssessmentStartQueue;
use App\Services\AssessmentStartWindow;
use App\Services\AttemptGradingService;
use App\Services\AttemptQuestionSelector;
use App\Services\AttemptResultAccess;
use App\Services\ExamPacketService;
use App\Services\GradingWaitEstimate;
use App\Services\QuestionOrderService;
use App\Services\QuestionReviewPresenter;
use App\Services\QuestionScorer;
use App\Services\QuestionSnapshotService;
use App\Services\StudentChatService;
use App\Services\StudentQuestionPresenter;
use App\Services\TogetherRankingService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AttemptController extends Controller
{
    public function prepare(Request $request, Assessment $assessment, AssessmentStartQueue $startQueue): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless(
            $assessment->grade_level === $user->grade_level
            && $assessment->status === AssessmentStatus::Published,
            404,
        );

        $attempt = $assessment->attempts()->where('user_id', $user->id)->first();
        if ($attempt) {
            return $attempt->status === AttemptStatus::InProgress
                ? to_route('attempts.show', $attempt->public_id)
                : to_route('attempts.result', $attempt->public_id);
        }

        abort_if($assessment->starts_at?->isFuture(), 403, 'Try out belum dimulai.');
        abort_if($assessment->ends_at?->lte(now()), 403, 'Try out telah ditutup.');
        $startDeadline = $assessment->ends_at;
        $queuedUntil = null;
        $queuedAt = null;
        $scheduled = $assessment->requiresSchoolSchedule();
        $startWindow = null;
        if ($scheduled) {
            $startWindow = app(AssessmentStartWindow::class)->forSchool($assessment, $user->school()->value('npsn'));
            $schedule = $assessment->schedules()
                ->where('school_npsn', $user->school()->value('npsn'))
                ->where('starts_at', '<=', now())
                ->where('ends_at', '>', now())
                ->first();
            abort_if($schedule === null && $startWindow['next_schedule'] === null, 403, 'Sekolah Anda belum memiliki jadwal aktif untuk try out ini.');
            if ($schedule) {
                $queuedUntil = $startQueue->readyAt($schedule, $user->id);
                $queuedAt = $startQueue->joinedAt($schedule, $user->id);
                $sessionStartDeadline = $schedule->ends_at;
                if (! $startDeadline || $sessionStartDeadline->lt($startDeadline)) {
                    $startDeadline = $sessionStartDeadline;
                }
            }
        }

        $packet = null;
        try {
            ExamPacketController::authorizePreparation($request, $assessment);
            $packet = app(ExamPacketService::class)->packet($assessment);
        } catch (HttpException) {
            // Preserve the preparation screen while withholding the packet on invalid sessions.
        }

        return Inertia::render('Attempts/Prepare', [
            'packet' => $packet ? [...$packet['descriptor'], 'slotUrl' => route('exam-packets.assessment-slot', $assessment)] : null,
            'assessment' => [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'type_label' => config("assessment.types.{$assessment->assessmentType()}"),
                'duration_minutes' => $assessment->duration_minutes,
                'question_count' => $assessment->questions()->count(),
                'start_deadline' => $startDeadline?->toISOString(),
                'queued_until' => $queuedUntil?->toISOString(),
                'queued_at' => $queuedAt?->toISOString(),
                'session_limited' => $scheduled,
                'start_window' => $startWindow,
            ],
        ]);
    }

    public function start(
        Request $request,
        Assessment $assessment,
        AttemptQuestionSelector $questionSelector,
        QuestionSnapshotService $snapshotService,
        AssessmentStartQueue $startQueue,
    ): RedirectResponse {
        $user = $request->user();
        abort_unless(
            $assessment->grade_level === $user->grade_level
            && $assessment->status === AssessmentStatus::Published,
            404,
        );

        abort_if($assessment->starts_at?->isFuture(), 403, 'Try out belum dimulai.');
        abort_if($assessment->ends_at?->lte(now()), 403, 'Try out telah ditutup.');
        $attemptStartedAt = now();
        $scheduleId = null;
        $deadline = null;

        if ($assessment->requiresSchoolSchedule()) {
            $schoolNpsn = $user->school()->value('npsn');
            $schedule = $assessment->schedules()
                ->where('school_npsn', $schoolNpsn)
                ->where('starts_at', '<=', now())
                ->where('ends_at', '>', now())
                ->first();

            abort_if($schedule === null, 403, 'Sekolah Anda belum memiliki jadwal aktif untuk try out ini. Hubungi operator sekolah untuk mengambil jadwal terlebih dahulu.');
            abort_if(
                $assessment->scheduleUnavailableReason($schedule->starts_at, $schedule->ends_at) !== null,
                403,
                'Jadwal sekolah berada di luar periode atau tanggal yang diizinkan untuk paket ini. Hubungi operator sekolah.',
            );
            abort_unless(
                $schedule->isSessionAvailable(),
                403,
                'Jadwal tidak tersedia pada hari libur atau sesi salat Jumat. Hubungi operator sekolah untuk pemindahan jadwal.',
            );
            $existing = $assessment->attempts()->where('user_id', $user->id)->first();
            if ($existing) {
                return to_route(
                    $existing->status === AttemptStatus::InProgress ? 'attempts.show' : 'attempts.result',
                    $existing->public_id,
                );
            }

            if (! app(AssessmentStartWindow::class)->canStart($schedule)) {
                return to_route('attempts.prepare', $assessment);
            }

            try {
                $readyAt = $startQueue->readyAt($schedule, $user->id);
                if ($readyAt === null && $schedule->usesStartQueue()) {
                    $readyAt = $startQueue->join($schedule, $user->id);
                }
            } catch (LockTimeoutException) {
                throw ValidationException::withMessages(['start' => 'Antrean mulai sedang sibuk. Tekan Mulai untuk mencoba lagi.']);
            }

            $attemptStartedAt = now();
            if (! app(AssessmentStartWindow::class)->canStart($schedule)) {
                return to_route('attempts.prepare', $assessment);
            }
            if ($readyAt?->gt($attemptStartedAt)) {
                return to_route('attempts.prepare', $assessment);
            }
            $deadline = $attemptStartedAt->copy()->addMinutes($assessment->duration_minutes)->min($schedule->ends_at);
            $scheduleId = $schedule->id;
        }

        $preparedPacket = app(ExamPacketService::class)->packet($assessment);
        if (! $preparedPacket) {
            $snapshotService->snapshotAssessment($assessment);
        }

        $attempt = DB::transaction(function () use ($assessment, $user, $questionSelector, $snapshotService, $attemptStartedAt, $scheduleId, $deadline, $preparedPacket): Attempt {
            $attempt = Attempt::query()
                ->where('assessment_id', $assessment->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($attempt === null && $scheduleId !== null) {
                $schedule = AssessmentSchedule::query()->lockForUpdate()->findOrFail($scheduleId);
                if (! app(AssessmentStartWindow::class)->canStart($schedule)) {
                    throw ValidationException::withMessages(['start' => 'Sisa waktu sesi kurang dari 30 menit. Tunggu jadwal berikutnya atau hubungi operator sekolah.']);
                }
                $participantCount = Attempt::query()
                    ->where('assessment_schedule_id', $schedule->id)
                    ->count();

                if ($participantCount >= $schedule->student_count) {
                    throw ValidationException::withMessages([
                        'quota' => 'Seluruh tempat untuk sesi sekolahmu sudah terisi. Hubungi operator sekolah untuk memeriksa kuota atau jadwal sesi berikutnya.',
                    ]);
                }
            }

            if ($attempt === null) {
                $attempt = Attempt::create([
                    'public_id' => (string) Str::uuid(),
                    'assessment_id' => $assessment->id,
                    'assessment_schedule_id' => $scheduleId,
                    'user_id' => $user->id,
                    'status' => AttemptStatus::InProgress,
                    'started_at' => $attemptStartedAt,
                    'deadline_at' => $deadline,
                ]);
            }

            if ($attempt->status === AttemptStatus::InProgress && $attempt->questions()->doesntExist()) {
                // Prepared manual packets already own frozen snapshots, including grading data.
                $questions = $preparedPacket ? $assessment->questions()->get() : $questionSelector->select($assessment, $user);
                $attempt->questions()->attach(
                    $questions->values()->mapWithKeys(fn (Question $question, int $index): array => [
                        $question->id => [
                            'position' => $index + 1,
                            'points' => (float) ($question->pivot?->points ?? 1),
                            'snapshot' => json_encode($snapshotService->forQuestion($question), JSON_THROW_ON_ERROR),
                        ],
                    ])->all(),
                );
            }

            return $attempt;
        });

        return $attempt->status !== AttemptStatus::InProgress
            ? to_route('attempts.result', $attempt->public_id)
            : to_route('attempts.show', $attempt->public_id);
    }

    public function show(
        Request $request,
        Attempt $attempt,
        AttemptGradingService $submissionService,
        QuestionSnapshotService $snapshotService,
        QuestionOrderService $questionOrder,
    ): Response|RedirectResponse {
        $this->authorizeStudent($request, $attempt);

        if ($attempt->status !== AttemptStatus::InProgress) {
            return to_route('attempts.result', $attempt->public_id);
        }

        if ($attempt->isExpired() && ! ($request->isMethodSafe() && $request->user()->canReadAdminData())) {
            $submissionService->request($attempt);

            return to_route('attempts.result', $attempt->public_id);
        }

        $attempt->load(['assessment', 'answers']);
        $packet = $request->user()->hasRole(UserRole::Student) && $request->header('X-TOA-Packet') === '1'
            ? app(ExamPacketService::class)->packet($attempt) : null;
        if (! $packet) {
            $attempt->load(['questions.options', 'questions.competency.subject']);
        }
        $answers = $attempt->answers->keyBy('question_id');
        $settings = $attempt->assessment->settings ?? [];
        $shuffleQuestions = (bool) data_get($settings, 'shuffle_questions', false);
        $shuffleOptions = (bool) data_get($settings, 'shuffle_options', false);
        $questions = $packet ? collect() : $attempt->questions;

        if ($shuffleQuestions && ! $packet) {
            $questions = $questionOrder->shuffle($questions, $attempt->public_id);
        }

        return Inertia::render('Attempts/Show', [
            'preview' => $request->user()->canReadAdminData() && $attempt->user_id !== $request->user()->id,
            'attempt' => [
                'public_id' => $attempt->public_id,
                'started_at' => $attempt->started_at,
                'scheduled' => $attempt->assessment_schedule_id !== null,
                'remaining_seconds' => (int) ceil(max(
                    0,
                    now()->diffInSeconds($attempt->expiresAt(), false),
                )),
                'assessment' => [
                    'title' => $attempt->assessment->title,
                    'duration_minutes' => $attempt->assessment->duration_minutes,
                    'type_label' => data_get($settings, 'type_label', 'Try Out Adaptif'),
                    'show_navigation' => (bool) data_get($settings, 'show_navigation', true),
                    'require_all_answers' => (bool) data_get($settings, 'require_all_answers', false),
                ],
                'packet' => $packet ? [...app(ExamPacketService::class)->personalized($packet, $attempt), 'slotUrl' => route('exam-packets.attempt-slot', $attempt->public_id)] : null,
                'responses' => $packet ? $answers->map(fn ($answer) => $answer->response) : null,
                'answer_versions' => $answers->map(fn ($answer): int => (int) $answer->version),
                'questions' => $questions->values()->map(fn (Question $question, int $questionIndex): array => app(StudentQuestionPresenter::class)
                    ->present($question, $questionIndex, $attempt->public_id, $shuffleOptions, $answers->get($question->id)?->response)),
            ],
        ]);
    }

    public function saveAnswer(
        Request $request, Attempt $attempt, Question $question,
        QuestionScorer $scorer, QuestionSnapshotService $snapshotService,
    ): JsonResponse {
        $this->authorizeStudent($request, $attempt);
        $version = DB::transaction(function () use ($attempt, $question, $request, $scorer, $snapshotService): int {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            abort_unless($locked->status === AttemptStatus::InProgress, 409);
            abort_if($locked->isExpired(), 409, 'Waktu pengerjaan telah habis.');
            $assessmentQuestion = $locked->questions()->whereKey($question->id)->firstOrFail();
            $fields = $this->prepareAnswer($assessmentQuestion, $request->all(), $scorer, $snapshotService);
            $previous = $locked->answers()->where('question_id', $question->id)->first();
            $version = (int) ($previous?->version ?? 0) + 1;
            $locked->answers()->updateOrCreate(['question_id' => $question->id], $fields + ['version' => $version]);

            return $version;
        });

        return response()->json(['saved_at' => now()->toIso8601String(), 'version' => $version]);
    }

    public function saveAnswers(
        Request $request, Attempt $attempt,
        QuestionScorer $scorer, QuestionSnapshotService $snapshotService,
    ): JsonResponse {
        $this->authorizeStudent($request, $attempt);
        $data = $request->validate([
            'answers' => ['required', 'array', 'min:1', 'max:100'],
            'answers.*.question_id' => ['required', 'integer', 'distinct'],
            'answers.*.expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'answers.*.response' => ['present', 'array'],
        ]);

        return DB::transaction(function () use ($attempt, $data, $scorer, $snapshotService): JsonResponse {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($locked->status !== AttemptStatus::InProgress || $locked->isExpired()) {
                return response()->json(['code' => 'closed', 'message' => 'Waktu ujian habis atau ujian sudah dikirim. Cadangan browser tetap disimpan.'], 409);
            }
            $questions = $locked->questions()->whereKey(array_column($data['answers'], 'question_id'))->get()->keyBy('id');
            abort_unless($questions->count() === count($data['answers']), 404);
            $existing = $locked->answers()->whereIn('question_id', $questions->keys())->get()->keyBy('question_id');
            $versions = [];
            $changed = [];
            foreach ($data['answers'] as $entry) {
                $id = $entry['question_id'];
                $fields = $this->prepareAnswer($questions[$id], $entry['response'], $scorer, $snapshotService);
                $previous = $existing->get($id);
                $version = (int) ($previous?->version ?? 0);
                $same = ($previous?->response ?? null) == $fields['response'];
                if ($version !== (int) $entry['expected_version'] && ! $same) {
                    return response()->json(['code' => 'conflict', 'message' => 'Jawaban sudah berubah dari tab atau perangkat lain. Cadangan browser tetap disimpan.'], 409);
                }
                if (! $same) {
                    $version++;
                    $fields['response'] = $fields['response'] === null ? null : json_encode($fields['response'], JSON_THROW_ON_ERROR);
                    $changed[] = $fields + ['attempt_id' => $locked->id, 'question_id' => $id, 'version' => $version];
                }
                $versions[$id] = $version;
            }
            if ($changed !== []) {
                $locked->answers()->upsert($changed, ['attempt_id', 'question_id'], [
                    'response', 'is_correct', 'points_awarded', 'duration_seconds', 'answered_at', 'version',
                ]);
            }

            return response()->json(['saved_at' => now()->toIso8601String(), 'versions' => (object) $versions]);
        });
    }

    private function prepareAnswer(
        Question $assessmentQuestion, array $input,
        QuestionScorer $scorer, QuestionSnapshotService $snapshotService,
    ): array {
        $snapshot = $snapshotService->forQuestion($assessmentQuestion);
        $type = QuestionType::from($snapshot['type']);
        $metadata = $snapshot['metadata'] ?? [];

        $data = Validator::make($input, [
            'option_ids' => ['sometimes', 'array', 'max:10'],
            'option_ids.*' => ['integer', 'distinct'],
            'text' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'matches' => ['sometimes', 'array', 'max:8'],
            'matches.*' => ['string', 'max:64'],
            'matrix_answers' => ['sometimes', 'array', 'max:10'],
            'matrix_answers.*' => ['string', 'max:64'],
            'duration_seconds' => ['sometimes', 'integer', 'between:0,14400'],
        ])->validate();

        if (isset($data['option_ids'])) {
            $validOptionCount = collect($snapshot['options'] ?? [])->whereIn('id', $data['option_ids'])->count();
            if ($validOptionCount !== count($data['option_ids'])) {
                throw ValidationException::withMessages(['option_ids' => 'Pilihan jawaban tidak valid.']);
            }
        }

        if (isset($data['matches'])) {
            if ($type !== QuestionType::Matching) {
                throw ValidationException::withMessages(['matches' => 'Jawaban pasangan hanya valid untuk soal menjodohkan.']);
            }

            $pairs = collect($metadata['matching_pairs'] ?? []);
            $validLeftIds = $pairs->pluck('left_id')->map(fn (mixed $id): string => (string) $id)->all();
            $validRightIds = $pairs->pluck('right_id')
                ->merge(collect($metadata['matching_distractors'] ?? [])->pluck('id'))
                ->map(fn (mixed $id): string => (string) $id)
                ->all();
            $leftIds = array_map('strval', array_keys($data['matches']));
            $rightIds = array_map('strval', array_values($data['matches']));

            if (array_diff($leftIds, $validLeftIds)
                || array_diff($rightIds, $validRightIds)
                || count($rightIds) !== count(array_unique($rightIds))) {
                throw ValidationException::withMessages(['matches' => 'Pasangan jawaban tidak valid.']);
            }
        }

        if (isset($data['matrix_answers'])) {
            if ($type !== QuestionType::CategoryMatrix) {
                throw ValidationException::withMessages(['matrix_answers' => 'Jawaban kategori hanya valid untuk soal matriks.']);
            }

            $validRowIds = collect($metadata['matrix_rows'] ?? [])->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
            $validColumnIds = collect($metadata['matrix_columns'] ?? [])->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();

            if (array_diff(array_map('strval', array_keys($data['matrix_answers'])), $validRowIds)
                || array_diff(array_map('strval', array_values($data['matrix_answers'])), $validColumnIds)) {
                throw ValidationException::withMessages(['matrix_answers' => 'Jawaban kategori tidak valid.']);
            }
        }

        $response = array_filter([
            'option_ids' => $data['option_ids'] ?? null,
            'text' => $data['text'] ?? null,
            'matches' => $data['matches'] ?? null,
            'matrix_answers' => $data['matrix_answers'] ?? null,
        ], fn (mixed $value): bool => $value !== null);
        $hasCompleteResponse = $this->hasCompleteResponse($snapshot, $response ?: null);
        $isCorrect = $hasCompleteResponse
            ? $scorer->isCorrect($assessmentQuestion, $response, $snapshot)
            : null;

        return [
            'response' => $response ?: null,
            'is_correct' => $isCorrect,
            'points_awarded' => $isCorrect ? (float) $assessmentQuestion->pivot->points : 0,
            'duration_seconds' => $data['duration_seconds'] ?? 0,
            'answered_at' => now(),
        ];
    }

    public function submit(
        Request $request,
        Attempt $attempt,
        AttemptGradingService $submissionService,
        QuestionSnapshotService $snapshotService,
    ): RedirectResponse|JsonResponse {
        $this->authorizeStudent($request, $attempt);

        $received = $submissionService->request($attempt, function (Attempt $attempt) use ($request, $snapshotService): void {
            if ($request->has('answer_versions')) {
                $data = $request->validate(['answer_versions' => ['present', 'array', 'max:1000'], 'answer_versions.*' => ['integer', 'min:0']]);
                $versions = $attempt->answers()->pluck('version', 'question_id');
                foreach ($data['answer_versions'] as $id => $version) {
                    if ((int) ($versions[$id] ?? 0) !== (int) $version) {
                        throw ValidationException::withMessages(['attempt' => 'Jawaban berubah dari tab atau perangkat lain. Ujian belum dikirim; cadangan browser tetap disimpan.']);
                    }
                }
            }
            if ((bool) data_get($attempt->assessment->settings, 'require_all_answers', false) && ! $attempt->isExpired()) {
                $attempt->loadMissing(['questions', 'answers']);
                $answers = $attempt->answers->keyBy('question_id');
                $answeredCount = $attempt->questions->filter(
                    fn (Question $question): bool => $this->hasCompleteResponse(
                        $snapshotService->forQuestion($question),
                        $answers->get($question->id)?->response,
                    ),
                )->count();

                if ($answeredCount < $attempt->questions->count()) {
                    throw ValidationException::withMessages([
                        'attempt' => 'Semua soal wajib dijawab sebelum try out dikirim.',
                    ]);
                }
            }

        });

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'accepted' => true,
                'public_id' => $received->public_id,
                'received_at' => $received->submitted_at?->toIso8601String(),
                'status' => $received->status->value,
                'result_url' => route('attempts.result', $received->public_id),
            ], $received->status === AttemptStatus::Submitted ? 200 : 202)->header('Cache-Control', 'no-store');
        }

        return to_route('attempts.result', $attempt->public_id);
    }

    public function result(Request $request, Attempt $attempt, AttemptResultAccess $access): Response|RedirectResponse
    {
        $this->authorizeStudent($request, $attempt);
        if ($attempt->status === AttemptStatus::InProgress) {
            return to_route('attempts.show', $attempt->public_id);
        }
        $admission = $access->status($attempt);
        if (! $admission['result_ready']) {
            return $this->waitingForResult($attempt, $admission);
        }
        $attempt->loadMissing('assessment:id,title,duration_minutes');

        return Inertia::render('Attempts/Result', [
            'summaryOnly' => true,
            'detailsUrl' => route('attempts.result.details', $attempt->public_id),
            'attempt' => [
                'public_id' => $attempt->public_id, 'status' => $attempt->status->value,
                'score' => $attempt->score, 'max_score' => $attempt->max_score,
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                'assessment' => ['title' => $attempt->assessment->title],
                'summary' => 'Penilaian selesai. Jawaban dan nilai sudah tersimpan.',
                'competency_results' => [], 'recommendations' => [],
            ],
            'questionReviews' => [],
        ]);
    }

    private function waitingForResult(Attempt $attempt, array $admission): Response
    {
        return Inertia::render('Attempts/Processing', ['attempt' => [
            'public_id' => $attempt->public_id, 'title' => $attempt->assessment->title,
            'received_at' => $attempt->submitted_at?->toIso8601String(),
            'delayed' => $attempt->grading_failed_at !== null,
            'phase' => $attempt->status === AttemptStatus::Processing ? 'grading' : 'result_wait',
            'estimated_total_seconds' => $attempt->status === AttemptStatus::Processing
                ? app(GradingWaitEstimate::class)->seconds() : null,
            ...$admission,
        ]]);
    }

    public function resultDetails(Request $request, Attempt $attempt, QuestionSnapshotService $snapshotService, AttemptResultAccess $access): Response|RedirectResponse
    {
        $this->authorizeStudent($request, $attempt);
        if ($attempt->status === AttemptStatus::InProgress) {
            return to_route('attempts.show', $attempt->public_id);
        }
        $admission = $access->status($attempt);
        if (! $admission['result_ready']) {
            return $this->waitingForResult($attempt, $admission);
        }

        $attempt->loadMissing('assessment');
        $releaseAt = $attempt->assessment->reviewReleaseAt();
        if ($request->user()->hasRole(UserRole::Student) && ! $attempt->assessment->reviewIsReleased()) {
            // An explicit allowlist keeps snapshots, options, per-answer scores and
            // recommendation answer keys out of the Inertia/JSON response entirely.
            return Inertia::render('Attempts/Result', [
                'summaryOnly' => false,
                'attempt' => [
                    'public_id' => $attempt->public_id, 'score' => $attempt->score, 'max_score' => $attempt->max_score,
                    'started_at' => $attempt->started_at?->toIso8601String(),
                    'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                    'duration_seconds' => $attempt->duration_seconds,
                    'summary' => 'Penilaian selesai. Pembahasan dan kunci jawaban akan tersedia sesuai jadwal rilis paket.',
                    'assessment' => ['title' => $attempt->assessment->title, 'duration_minutes' => $attempt->assessment->duration_minutes],
                    'competency_results' => [], 'recommendations' => [],
                ],
                'questionReviews' => [],
                'reviewRelease' => ['locked' => true, 'release_at' => $releaseAt?->toIso8601String()],
            ]);
        }

        $attempt->load([
            'assessment:id,title,settings,duration_minutes',
            'competencyResults.competency:id,code,domain,name',
            'recommendations.competency:id,code,name',
            'recommendations.question.options',
        ]);

        $answers = $attempt->answers()->get()->keyBy('question_id');
        $questions = $attempt->questions()->with(['options', 'competency.subject'])->get();
        $settings = $attempt->assessment->settings ?? [];
        if (data_get($settings, 'shuffle_questions', false)) {
            $questions = app(QuestionOrderService::class)->shuffle($questions, $attempt->public_id);
        }
        $questionReviews = $questions->values()->map(fn (Question $question, int $index): array => app(QuestionReviewPresenter::class)->present(
            $question, $index, $attempt->public_id, (bool) data_get($settings, 'shuffle_options', false),
            $answers->get($question->id)?->response, (bool) $answers->get($question->id)?->is_correct,
        ));

        return Inertia::render('Attempts/Result', [
            'summaryOnly' => false,
            'attempt' => $attempt,
            'questionReviews' => $questionReviews,
            'pdfResult' => [
                'student_name' => $attempt->student->name,
                'school_name' => $attempt->student->school?->name,
                'score' => (float) $attempt->score,
                'max_score' => (float) $attempt->max_score,
                'ranking' => app(TogetherRankingService::class)->forAttempt($attempt),
            ],
            'reviewRelease' => ['locked' => false, 'release_at' => $releaseAt?->toIso8601String()],
        ]);
    }

    public function gradingStatus(Request $request, Attempt $attempt, AttemptResultAccess $access): JsonResponse
    {
        $this->authorizeStudent($request, $attempt);

        return response()->json([
            ...$access->status($attempt),
            'status' => $attempt->status->value,
            'delayed' => $attempt->grading_failed_at !== null,
            'estimated_total_seconds' => $attempt->status === AttemptStatus::Processing
                ? app(GradingWaitEstimate::class)->seconds() : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function practiceChat(
        Request $request,
        Attempt $attempt,
        StudentChatService $chatService,
        AiManager $manager,
    ): RedirectResponse {
        $this->authorizeStudent($request, $attempt);
        abort_unless($attempt->status === AttemptStatus::Submitted, 409);
        abort_unless($attempt->assessment->reviewIsReleased(), 403, 'Pembahasan belum dirilis. Latihan dari hasil ujian tersedia setelah jadwal rilis pembahasan.');

        $chatService->requestPracticeFor($attempt, $manager);

        return to_route('student-chat.show');
    }

    private function authorizeStudent(Request $request, Attempt $attempt): void
    {
        abort_unless($attempt->user_id === $request->user()->id || ($request->user()->canReadAdminData() && $request->isMethodSafe()), 404);
    }

    private function hasCompleteResponse(array $snapshot, ?array $response): bool
    {
        $type = QuestionType::from($snapshot['type']);
        $metadata = $snapshot['metadata'] ?? [];

        if ($type === QuestionType::Matching) {
            $pairCount = count($metadata['matching_pairs'] ?? []);

            return $pairCount > 0 && count($response['matches'] ?? []) === $pairCount;
        }

        if ($type === QuestionType::CategoryMatrix) {
            $rowCount = count($metadata['matrix_rows'] ?? []);

            return $rowCount > 0 && count($response['matrix_answers'] ?? []) === $rowCount;
        }

        if ($type === QuestionType::ShortAnswer) {
            return trim((string) data_get($response, 'text', '')) !== '';
        }

        return data_get($response, 'option_ids', []) !== [];
    }
}
