<?php

namespace App\Http\Controllers;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Competency;
use App\Models\Question;
use App\Models\QuestionBlueprint;
use App\Models\QuestionReviewComment;
use App\Models\QuestionVerification;
use App\Models\Subject;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AuditLogger;
use App\Services\EducationalGeometryTemplateSvgRenderer;
use App\Services\QuestionDeletionService;
use App\Services\QuestionDuplicateDetector;
use App\Services\QuestionEditingAccess;
use App\Services\QuestionTypeConfiguration;
use App\Services\QuestionVerificationService;
use App\Services\SharedStimulusService;
use App\Services\StimulusImageService;
use App\Services\StudentQuestionPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class QuestionController extends Controller
{
    public function __construct(
        private QuestionTypeConfiguration $questionTypeConfiguration,
        private EducationalGeometryTemplateSvgRenderer $geometryTemplateRenderer,
    ) {}

    public function index(Request $request): Response
    {
        $showArchived = $request->string('status')->toString() === QuestionStatus::Archived->value;

        $questions = Question::query()
            ->when(! $request->user()->hasRole(UserRole::Admin), function ($query) use ($request) {
                $query->where(function ($visibility) use ($request) {
                    $visibility
                        // Draft hanya terlihat oleh pembuatnya
                        ->where(function ($draft) use ($request) {
                            $draft->whereIn('status', [QuestionStatus::Draft, QuestionStatus::Archived])
                                ->where('author_id', $request->user()->id);
                        })
                        // Soal yang sudah diajukan atau diterbitkan bersifat global.
                        ->orWhereNotIn('status', [QuestionStatus::Draft, QuestionStatus::Archived]);
                });
            })
            ->whereNull('superseded_by_id')
            ->where('questions.status', $showArchived ? '=' : '!=', QuestionStatus::Archived)
            ->where(function ($query) use ($showArchived) {
                $query->whereNull('questions.story_generation_id')
                    ->orWhereHas('storyGeneration', fn ($generation) => $generation
                        ->where('request_payload->format', 'direct'))
                    ->orWhereNotExists(function ($subquery) use ($showArchived) {
                        $subquery->selectRaw('1')
                            ->from('questions as earlier_bundle_questions')
                            ->whereColumn('earlier_bundle_questions.story_generation_id', 'questions.story_generation_id')
                            ->whereNull('earlier_bundle_questions.superseded_by_id')
                            ->where('earlier_bundle_questions.status', $showArchived ? '=' : '!=', QuestionStatus::Archived)
                            ->whereColumn('earlier_bundle_questions.id', '<', 'questions.id');
                    });
            })
            ->with([
                'competency:id,subject_id,code,name',
                'competency.subject:id,code,name',
                'author:id,name',
                'storyGeneration:id,requested_by,request_payload,result_payload',
                'bundleQuestions' => fn ($query) => $query
                    ->select(['id', 'story_generation_id'])
                    ->orderBy('id'),
            ])
            ->withCount([
                'variants',
                'verifications',
                'reviewComments as open_review_comments_count' => fn ($query) => $query->whereNull('resolved_at'),
                'bundleQuestions as bundle_question_count',
                'bundleQuestions as bundle_draft_count' => fn ($query) => $query->where('status', QuestionStatus::Draft),
                'bundleQuestions as bundle_review_count' => fn ($query) => $query
                    ->where('status', QuestionStatus::Review)
                    ->whereDoesntHave('reviewComments', fn ($comments) => $comments->whereNull('resolved_at')),
                'bundleQuestions as bundle_published_count' => fn ($query) => $query->where('status', QuestionStatus::Published),
                'bundleQuestions as bundle_archived_count' => fn ($query) => $query->where('status', QuestionStatus::Archived),
                'bundleQuestions as bundle_revision_count' => fn ($query) => $query
                    ->whereHas('reviewComments', fn ($comments) => $comments->whereNull('resolved_at')),
            ])
            ->addSelect([
                // Total verifikasi dari semua soal dalam bundle yang sama
                'bundle_verifications_count' => QuestionVerification::query()
                    ->selectRaw('COUNT(*)')
                    ->whereIn(
                        'question_id',
                        Question::query()
                            ->from('questions as bundle_verification_questions')
                            ->select('bundle_verification_questions.id')
                            ->whereColumn('bundle_verification_questions.story_generation_id', 'questions.story_generation_id')
                            ->whereNull('bundle_verification_questions.superseded_by_id'),
                    ),
            ])
            ->when(trim($request->string('search')->toString()), function ($query, string $search) use ($request, $showArchived) {
                $explicitId = str_starts_with($search, '#');
                $idText = $explicitId ? trim(substr($search, 1)) : $search;
                if ($explicitId && preg_match('/^[0-9]+$/D', $idText)) {
                    $idText = ltrim($idText, '0') ?: '0';
                }
                $questionId = filter_var($idText, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1],
                ]);
                if ($explicitId && (! preg_match('/^[0-9]+$/D', $idText) || $questionId === false)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                if ($questionId !== false) {
                    $query->where(fn ($nested) => $nested
                        ->where('questions.id', $questionId)
                        ->orWhere(fn ($bundle) => $bundle
                            ->whereHas('storyGeneration', fn ($generation) => $generation
                                ->where(fn ($format) => $format
                                    ->where('request_payload->format', '!=', 'direct')
                                    ->orWhereNull('request_payload->format')))
                            ->whereHas('bundleQuestions', fn ($bundleQuestion) => $bundleQuestion
                                ->where('id', $questionId)
                                ->where('status', $showArchived ? '=' : '!=', QuestionStatus::Archived)
                                ->when(! $request->user()->hasRole(UserRole::Admin), fn ($visible) => $visible
                                    ->where(fn ($visibility) => $visibility
                                        ->where('author_id', $request->user()->id)
                                        ->orWhereNotIn('status', [QuestionStatus::Draft, QuestionStatus::Archived]))))));

                    return;
                }

                // Match words independently so formatting tags and paragraph
                // spacing do not prevent a stimulus title from being found.
                foreach (preg_split('/[\s\x{00a0}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $pattern = "%{$word}%";
                    $query->where(fn ($nested) => $nested
                        ->whereLike('questions.title', $pattern)
                        ->orWhereLike('questions.prompt', $pattern)
                        ->orWhereLike('questions.stimulus', $pattern)
                        ->orWhereHas('storyGeneration', fn ($generation) => $generation
                            ->whereLike('result_payload->title', $pattern)
                            ->orWhereLike('result_payload->story', $pattern)
                            ->orWhereLike('request_payload->theme', $pattern))
                        ->orWhere(fn ($storyBundle) => $storyBundle
                            ->whereHas('storyGeneration', fn ($generation) => $generation
                                ->where(fn ($format) => $format->where('request_payload->format', '!=', 'direct')
                                    ->orWhereNull('request_payload->format')))
                            ->whereHas('bundleQuestions', fn ($bundleQuestion) => $bundleQuestion
                                ->where('status', $showArchived ? '=' : '!=', QuestionStatus::Archived)
                                ->when(! $request->user()->hasRole(UserRole::Admin), fn ($visible) => $visible
                                    ->where(fn ($visibility) => $visibility
                                        ->where('author_id', $request->user()->id)
                                        ->orWhereNotIn('status', [QuestionStatus::Draft, QuestionStatus::Archived])))
                                ->where(fn ($content) => $content
                                    ->whereLike('title', $pattern)
                                    ->orWhereLike('prompt', $pattern)
                                    ->orWhereLike('stimulus', $pattern)))));
                }
            })
            ->when($request->string('status')->toString(), function ($query, string $status) {
                $query->where(fn ($filtered) => $filtered
                    ->where(fn ($standalone) => $standalone
                        ->where(fn ($source) => $source
                            ->whereNull('questions.story_generation_id')
                            ->orWhereHas('storyGeneration', fn ($generation) => $generation
                                ->where('request_payload->format', 'direct')))
                        ->where('questions.status', $status))
                    ->orWhere(fn ($bundle) => $bundle
                        ->whereNotNull('questions.story_generation_id')
                        ->whereHas('storyGeneration', fn ($generation) => $generation
                            ->where('request_payload->format', '!=', 'direct'))
                        ->whereHas('bundleQuestions', fn ($bundleQuestion) => $bundleQuestion->where('status', $status))));
            })
            ->when($request->integer('subject_id'), fn ($query, int $subjectId) => $query
                ->whereHas('competency', fn ($competency) => $competency->where('subject_id', $subjectId)))
            ->when($request->integer('author_id'), fn ($query, int $authorId) => $query
                ->where('questions.author_id', $authorId))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $questionIds = $questions->getCollection()
            ->flatMap(fn (Question $question) => [$question->id, ...$question->bundleQuestions->modelKeys()])
            ->unique();
        $packageUsage = DB::table('assessment_question')
            ->join('assessments', 'assessments.id', '=', 'assessment_question.assessment_id')
            ->whereIn('assessment_question.question_id', $questionIds)
            ->orderBy('assessments.title')
            ->orderBy('assessments.id')
            ->get(['assessment_question.question_id', 'assessments.id', 'assessments.title'])
            ->groupBy('question_id');

        $questions->through(function (Question $question) use ($request, $packageUsage) {
            $bundled = $question->story_generation_id !== null
                && data_get($question->storyGeneration?->request_payload, 'format') !== 'direct';
            $ids = $bundled ? $question->bundleQuestions->modelKeys() : [$question->id];
            $question->setAttribute('package_usage', collect($ids)
                ->flatMap(fn (int $id) => $packageUsage->get($id, collect()))
                ->unique('id')
                ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->map(fn (object $package): array => ['id' => (int) $package->id, 'title' => $package->title]));
            $question->setAttribute('can_archive_draft', $question->author_id === $request->user()->id
                && ($bundled
                    ? $question->storyGeneration?->requested_by === $request->user()->id
                        && $question->bundle_draft_count > 0
                        && $question->bundle_draft_count + $question->bundle_archived_count === $question->bundle_question_count
                    : $question->status === QuestionStatus::Draft));

            return $question;
        });

        return Inertia::render('Questions/Index', [
            'questions' => $questions,
            'subjects' => $this->subjects($request),
            'teachers' => User::query()
                ->where('role', UserRole::Teacher)
                ->whereHas('authoredQuestions')
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name']),
            'filters' => $request->only(['search', 'status', 'subject_id', 'author_id']),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $subjects = $this->subjects($request);
        $selectedSubjectId = $subjects->contains('id', $request->integer('subject_id'))
            ? $request->integer('subject_id')
            : null;

        if ($subjects->firstWhere('id', $selectedSubjectId)?->code === 'BIND') {
            return to_route('manual-story-bundles.create', ['subject_id' => $selectedSubjectId]);
        }

        return Inertia::render('Questions/Create', [
            'subjects' => $subjects,
            'competencies' => $this->competencies($request),
            'questionBlueprints' => $this->questionBlueprints($request),
            'assessments' => $this->assessmentsForQuestion($request),
            'questionTypes' => $request->user()->hasRole(UserRole::Admin)
                ? $this->questionTypeConfiguration->allOptions()
                : $this->questionTypeConfiguration->options($request->user()->school),
            'selectedSubjectId' => $selectedSubjectId,
            'stimulusSvgTemplates' => $this->stimulusSvgTemplates(),
            'requiredVerifications' => QuestionVerificationService::requiredGlobally(),
        ]);
    }

    public function store(Request $request, AuditLogger $auditLogger, StimulusImageService $imageService): RedirectResponse
    {
        $data = $this->validatedData($request);
        $intent = $request->input('intent') === 'review' ? QuestionStatus::Review : QuestionStatus::Draft;
        $illustration = null;
        $secondaryIllustration = null;
        $additionalIllustrations = [];
        $additionalTemplateIllustrations = [];
        $explanationIllustration = null;
        $matrixRowIllustrations = [];
        $optionIllustrations = [];

        try {
            $illustration = $this->storeStimulusImage($request, $data, $imageService);
            $secondaryIllustration = $this->storeSecondaryStimulusImage($request, $data, $imageService);
            $additionalIllustrations = $this->storeAdditionalStimulusImages($request, $data, $imageService);
            $additionalTemplateIllustrations = $this->storeAdditionalStimulusTemplates($request, $data);
            $explanationIllustration = $this->storeExplanationImage($request, $data, $imageService);
            $matrixRowIllustrations = $this->storeMatrixRowImages($request, $data, $imageService);
            $data = $this->withMatrixRowImages($data, [], $matrixRowIllustrations);
            $optionIllustrations = $this->storeOptionImages($request, $data, $imageService);
            $metadata = $this->withOptionImages($this->withExplanationImage(
                $this->withAdditionalStimulusImages($this->withSecondaryStimulusImage($this->withStimulusImage([], $data, $illustration), $data, $secondaryIllustration), $data, $additionalIllustrations),
                $data,
                $explanationIllustration,
            ), $data, $optionIllustrations);
            $metadata = $this->withAdditionalStimulusTemplates($metadata, $additionalTemplateIllustrations);
            if ($intent === QuestionStatus::Review) {
                $metadata['verification_locked'] = false;
            }
            $question = DB::transaction(function () use ($data, $request, $metadata, $intent): Question {
                $question = Question::create([
                    ...$this->attributes($data, $metadata),
                    'author_id' => $request->user()->id,
                    'status' => $intent,
                ]);
                $this->syncOptions($question, $data['options'] ?? []);

                return $question;
            });
        } catch (Throwable $exception) {
            $this->deleteStoredIllustration($illustration);
            $this->deleteStoredIllustration($secondaryIllustration);
            foreach ($additionalIllustrations as $additionalIllustration) {
                $this->deleteStoredIllustration($additionalIllustration);
            }
            foreach ($additionalTemplateIllustrations as $additionalTemplateIllustration) {
                $this->deleteStoredIllustration($additionalTemplateIllustration);
            }
            $this->deleteStoredIllustration($explanationIllustration);
            foreach ($matrixRowIllustrations as $matrixRowIllustration) {
                $this->deleteStoredIllustration($matrixRowIllustration);
            }
            foreach ($optionIllustrations as $optionIllustration) {
                $this->deleteStoredIllustration($optionIllustration);
            }

            throw $exception;
        }
        $auditLogger->log($request, 'question.created', $question);

        // Attach question to target assessment if specified
        $this->attachToAssessment($request, $question);

        $message = $intent === QuestionStatus::Review
            ? 'Soal disimpan dan diajukan untuk verifikasi guru.'
            : 'Soal berhasil disimpan sebagai draft.';

        return to_route('questions.show', $question)->with('success', $message);
    }

    public function show(Request $request, Question $question, QuestionDeletionService $deletionService): Response
    {
        $this->ensureAccessible($request, $question);
        if ($request->boolean('student_preview')) {
            return app(StudentQuestionPreview::class)->render(
                collect([$question->loadMissing('competency.subject')]), "question-preview:{$question->id}", $question->title ?: 'Pratinjau soal',
            );
        }

        $question->load([
            'competency:id,subject_id,code,domain,name',
            'competency.subject:id,code,name',
            'questionBlueprint:id,code,name',
            'author:id,name',
            'approver:id,name',
            'options',
            'verifications.verifier:id,name',
            'reviewComments.reviewer:id,name',
            'reviewComments.resolver:id,name',
            'variants' => fn ($query) => $query->with('competency:id,code,name')->latest(),
            'revisionOf:id,title,version,status',
            'supersededBy:id,title,version,status',
        ]);

        $packageUsage = $question->assessments()
            ->withCount('attempts')
            ->orderByDesc('assessments.created_at')
            ->get(['assessments.id', 'assessments.title', 'assessments.status'])
            ->map(fn (Assessment $assessment): array => [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'status' => $assessment->status->value,
                'position' => $assessment->pivot->position,
                'attemptsCount' => $assessment->attempts_count,
            ]);

        $availablePackages = Assessment::query()
            ->where('grade_level', $question->grade_level)
            ->whereIn('status', [AssessmentStatus::Draft, AssessmentStatus::Published])
            ->where(fn ($query) => $query
                ->whereNull('subject_id')
                ->orWhere('subject_id', $question->competency->subject_id))
            ->whereNotIn('id', $packageUsage->pluck('id'))
            ->withCount(['questions', 'attempts'])
            ->latest()
            ->get(['id', 'title', 'status'])
            ->map(fn (Assessment $assessment): array => [
                'id' => $assessment->id,
                'title' => $assessment->title,
                'status' => $assessment->status->value,
                'questionsCount' => $assessment->questions_count,
                'attemptsCount' => $assessment->attempts_count,
            ]);

        return Inertia::render('Questions/Show', [
            'question' => $question,
            'canEdit' => app(QuestionEditingAccess::class)->question($request->user(), $question),
            'canManageStatus' => $question->author_id === $request->user()->id,
            'isAuthor' => $question->author_id === $request->user()->id,
            'reviewComments' => $question->reviewComments->map(fn (QuestionReviewComment $comment): array => [
                'id' => $comment->id,
                'comment' => $comment->comment,
                'reviewer' => $comment->reviewer?->name ?? 'Guru tidak aktif',
                'reviewer_id' => $comment->reviewer_id,
                'created_at' => $comment->created_at?->toISOString(),
                'resolved_at' => $comment->resolved_at?->toISOString(),
                'resolved_by' => $comment->resolver?->name,
            ])->values(),
            'canRequestRevision' => $request->user()->hasRole(UserRole::Teacher)
                && $question->author_id !== $request->user()->id
                && $question->status === QuestionStatus::Review,
            'packageUsage' => $packageUsage,
            'canDelete' => $question->author_id === $request->user()->id,
            'deletionBlockedReason' => $question->author_id === $request->user()->id ? $deletionService->blockedReason($question) : null,
            'availablePackages' => $availablePackages,
            'canAddToPackage' => $question->superseded_by_id === null && ($question->status === QuestionStatus::Published || ($request->user()->hasRole(UserRole::Admin) && $question->status === QuestionStatus::Review)),
            'stimulusSvgTemplates' => $this->stimulusSvgTemplates(),
            'verification' => $this->verificationSummary($question, $request->user()),
            'latestGeneration' => ($latestGeneration = AiGeneration::query()
                ->where('source_question_id', $question->id)
                ->where('type', AiGenerationType::QuestionVariants)
                ->latest()
                ->first()) ? [
                    'status' => $latestGeneration->status,
                    'error' => $latestGeneration->status === AiGenerationStatus::Failed
                        ? 'Variasi soal belum berhasil dibuat. Silakan coba kembali.'
                        : null,
                ] : null,
        ]);
    }

    public function edit(Request $request, Question $question): Response
    {
        $this->ensureAccessible($request, $question);
        abort_unless($request->user()->hasRole(UserRole::Admin) || app(QuestionEditingAccess::class)->question($request->user(), $question), 403, 'Hanya pembuat soal atau guru verifikator yang dapat mengedit soal ini.');
        abort_if($question->superseded_by_id !== null, 409, 'Versi soal ini sudah digantikan oleh revisi yang lebih baru.');
        $question->load('options');
        $returnGeneration = $this->returnGeneration($request, $question);

        return Inertia::render('Questions/Create', [
            'subjects' => $this->subjects($request, $question),
            'competencies' => $this->competencies($request, $question),
            'questionBlueprints' => $this->questionBlueprints($request, $question),
            'assessments' => $this->assessmentsForQuestion($request),
            'questionTypes' => $request->user()->hasRole(UserRole::Admin)
                ? $this->questionTypeConfiguration->allOptions()
                : $this->questionTypeConfiguration->options($request->user()->school, $question->type),
            'question' => $question,
            'stimulusSvgTemplates' => $this->stimulusSvgTemplates(),
            'requiredVerifications' => QuestionVerificationService::requiredGlobally(),
            'reviewerEditing' => $question->author_id !== $request->user()->id,
            'returnGeneration' => $returnGeneration ? [
                'id' => $returnGeneration->id,
                'format' => data_get($returnGeneration->request_payload, 'format') === 'direct' ? 'direct' : 'story',
            ] : null,
        ]);
    }

    public function update(Request $request, Question $question, AuditLogger $auditLogger, StimulusImageService $imageService): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        abort_unless(app(QuestionEditingAccess::class)->question($request->user(), $question), 403, 'Hanya pembuat soal atau guru verifikator yang dapat mengedit soal ini.');
        abort_if($question->superseded_by_id !== null, 409, 'Versi soal ini sudah digantikan oleh revisi yang lebih baru.');
        $returnGeneration = $this->returnGeneration($request, $question);
        $data = $this->validatedData($request, $question);
        $preserveVerification = $request->user()->hasRole(UserRole::Admin);
        $intent = $question->author_id !== $request->user()->id || $request->input('intent') === 'review' ? QuestionStatus::Review : QuestionStatus::Draft;
        if ($preserveVerification) {
            $intent = $question->status;
        }
        $illustration = null;
        $secondaryIllustration = null;
        $additionalIllustrations = [];
        $additionalTemplateIllustrations = [];
        $explanationIllustration = null;
        $matrixRowIllustrations = [];
        $optionIllustrations = [];
        $createRevision = $question->status === QuestionStatus::Published
            || $question->assessments()->where(fn ($assessment) => $assessment
                ->where('assessments.status', AssessmentStatus::Published)
                ->orWhereHas('attempts')
                ->orWhereNotNull('assessment_question.snapshot'))->exists();

        try {
            $illustration = $this->storeStimulusImage($request, $data, $imageService);
            $secondaryIllustration = $this->storeSecondaryStimulusImage($request, $data, $imageService);
            $additionalIllustrations = $this->storeAdditionalStimulusImages($request, $data, $imageService);
            $additionalTemplateIllustrations = $this->storeAdditionalStimulusTemplates($request, $data);
            $explanationIllustration = $this->storeExplanationImage($request, $data, $imageService);
            $matrixRowIllustrations = $this->storeMatrixRowImages($request, $data, $imageService);
            $data = $this->withMatrixRowImages($data, $question->metadata['matrix_rows'] ?? [], $matrixRowIllustrations);
            $optionIllustrations = $this->storeOptionImages($request, $data, $imageService);
            $optionMetadata = $question->metadata ?? [];
            $optionMetadata['option_illustrations'] = $this->optionIllustrationsForData($question, $data['options'] ?? []);
            $metadata = $this->withOptionImages($this->withExplanationImage(
                $this->withAdditionalStimulusImages($this->withSecondaryStimulusImage($this->withStimulusImage($optionMetadata, $data, $illustration), $data, $secondaryIllustration), $data, $additionalIllustrations),
                $data,
                $explanationIllustration,
            ), $data, $optionIllustrations);
            $metadata = $this->withAdditionalStimulusTemplates($metadata, $additionalTemplateIllustrations);
            if ($intent === QuestionStatus::Review) {
                $metadata['verification_locked'] = false;
            }
            $savedQuestion = DB::transaction(function () use ($question, $data, $createRevision, $metadata, $intent, $preserveVerification): Question {
                if ($createRevision) {
                    $revision = Question::create([
                        ...$this->attributes($data, $metadata),
                        'author_id' => $question->author_id,
                        'parent_id' => $question->parent_id,
                        'revision_of_id' => $question->id,
                        'version' => $question->version + 1,
                        'story_generation_id' => $question->story_generation_id,
                        'status' => $intent,
                    ]);
                    $this->syncOptions($revision, $data['options'] ?? []);
                    if ($preserveVerification) {
                        app(QuestionVerificationService::class)->preserveForAdminRevision($question, $revision);
                    }
                    if (($intent === QuestionStatus::Review || $preserveVerification) && $question->story_generation_id) {
                        $generation = AiGeneration::query()->lockForUpdate()->find($question->story_generation_id);
                        if ($generation) {
                            $payload = $generation->result_payload ?? [];
                            $payload['question_ids'] = collect($payload['question_ids'] ?? [])
                                ->map(fn ($id) => (int) $id === $question->id ? $revision->id : $id)->all();
                            $generation->update(['result_payload' => $payload]);
                        }
                    }

                    return $revision;
                }

                $question->update([
                    ...$this->attributes($data, $metadata),
                    'status' => $intent,
                    'approved_by' => $preserveVerification ? $question->approved_by : null,
                    'approved_at' => $preserveVerification ? $question->approved_at : null,
                ]);
                if (! $preserveVerification) {
                    $question->verifications()->delete();
                }
                $this->syncOptions($question, $data['options'] ?? []);

                return $question;
            });
        } catch (Throwable $exception) {
            $this->deleteStoredIllustration($illustration);
            $this->deleteStoredIllustration($secondaryIllustration);
            foreach ($additionalIllustrations as $additionalIllustration) {
                $this->deleteStoredIllustration($additionalIllustration);
            }
            foreach ($additionalTemplateIllustrations as $additionalTemplateIllustration) {
                $this->deleteStoredIllustration($additionalTemplateIllustration);
            }
            $this->deleteStoredIllustration($explanationIllustration);
            foreach ($matrixRowIllustrations as $matrixRowIllustration) {
                $this->deleteStoredIllustration($matrixRowIllustration);
            }
            foreach ($optionIllustrations as $optionIllustration) {
                $this->deleteStoredIllustration($optionIllustration);
            }

            throw $exception;
        }
        $auditLogger->log($request, $createRevision ? 'question.revision_created' : 'question.updated', $savedQuestion, [
            'revision_of_id' => $createRevision ? $question->id : null,
        ]);

        // Attach (revised) question to target assessment if specified
        $this->attachToAssessment($request, $savedQuestion);

        $redirect = $returnGeneration
            ? to_route(
                data_get($returnGeneration->request_payload, 'format') === 'direct' ? 'ai-questions.show' : 'story-questions.show',
                $returnGeneration,
            )
            : to_route('questions.show', $savedQuestion);

        $draftMsg = $createRevision
            ? "Revisi versi {$savedQuestion->version} disimpan sebagai draft. Versi lama tetap aman untuk paket yang sudah terbit."
            : 'Perubahan disimpan sebagai draft dan perlu diterbitkan ulang.';
        $reviewMsg = $createRevision
            ? "Revisi versi {$savedQuestion->version} diajukan untuk verifikasi."
            : 'Perubahan disimpan dan diajukan untuk verifikasi.';

        return $redirect->with('success', $preserveVerification
            ? 'Perubahan admin disimpan. Status dan verifikasi sebelumnya tetap dipertahankan.'
            : ($intent === QuestionStatus::Review ? $reviewMsg : $draftMsg));
    }

    public function inlineUpdate(
        Request $request,
        AiGeneration $generation,
        Question $question,
        AuditLogger $auditLogger,
    ): RedirectResponse {
        $this->ensureAccessible($request, $question);
        abort_unless(app(QuestionEditingAccess::class)->question($request->user(), $question), 403, 'Hanya pembuat soal atau guru verifikator yang dapat mengedit soal ini.');
        abort_unless(
            $generation->type === AiGenerationType::StoryQuestions
            && $question->story_generation_id === $generation->id
            && in_array($question->id, data_get($generation->result_payload, 'question_ids', []), true),
            404,
        );
        abort_unless(
            in_array($question->status, [QuestionStatus::Draft, QuestionStatus::Review], true),
            409,
            'Hanya soal draft atau yang menunggu verifikasi yang dapat diedit langsung dari paket AI.',
        );

        $question->loadMissing('competency');
        $irrelevantAnswerFields = match ($question->type) {
            QuestionType::SingleChoice, QuestionType::MultipleChoice => ['matching_pairs', 'matching_distractors', 'matrix_columns', 'matrix_rows'],
            QuestionType::ShortAnswer => ['options', 'matching_pairs', 'matching_distractors', 'matrix_columns', 'matrix_rows'],
            QuestionType::Matching => ['options', 'accepted_answers', 'matrix_columns', 'matrix_rows'],
            QuestionType::CategoryMatrix => ['options', 'accepted_answers', 'matching_pairs', 'matching_distractors'],
        };
        foreach ($irrelevantAnswerFields as $field) {
            $request->request->remove($field);
        }
        $request->merge([
            'subject_id' => $question->competency->subject_id,
            'competency_id' => $question->competency_id,
            'question_blueprint_id' => $question->question_blueprint_id,
            'type' => $question->type->value,
            'title' => $question->title,
            'difficulty' => $request->input('difficulty', $question->difficulty),
            'grade_level' => $question->grade_level,
            'cognitive_level' => $question->cognitive_level,
        ]);
        if ($question->type === QuestionType::CategoryMatrix) {
            $columns = collect($request->input('matrix_columns', []))->pluck('id')->all();
            $request->merge(['matrix_rows' => collect($request->input('matrix_rows', []))->map(function ($row) use ($columns) {
                if (! is_array($row)) {
                    return $row;
                }
                if (! array_key_exists('correct_column_index', $row)) {
                    $index = array_search($row['correct_column_id'] ?? null, $columns, true);
                    $row['correct_column_index'] = $index === false ? -1 : $index;
                }

                return $row;
            })->all()]);
        }
        $data = $this->validatedData($request, $question);
        $data = $this->withMatrixRowImages($data, $question->metadata['matrix_rows'] ?? [], []);
        $metadata = $question->metadata ?? [];
        $metadata['option_illustrations'] = $this->optionIllustrationsForData($question, $data['options'] ?? []);
        $metadata = $this->withOptionImages($metadata, $data, []);
        $attributes = $this->attributes($data, $metadata);
        // Inline editing does not expose the visual editor. Preserve its saved content.
        foreach (['stimulus_visual', 'stimulus_visuals'] as $key) {
            if (array_key_exists($key, $metadata)) {
                $attributes['metadata'][$key] = $metadata[$key];
            }
        }

        $preserveVerification = $request->user()->hasRole(UserRole::Admin);
        $targetStatus = $question->author_id === $request->user()->id ? QuestionStatus::Draft : QuestionStatus::Review;
        DB::transaction(function () use ($question, $data, $attributes, $targetStatus, $request, $preserveVerification): void {
            $question = Question::query()->lockForUpdate()->findOrFail($question->id);
            abort_unless(app(QuestionEditingAccess::class)->question($request->user(), $question), 403);
            abort_unless(in_array($question->status, [QuestionStatus::Draft, QuestionStatus::Review], true), 409, 'Gunakan editor soal untuk membuat revisi soal yang sudah terbit.');
            $question->update([
                ...$attributes,
                'status' => $preserveVerification ? $question->status : $targetStatus,
                'approved_by' => $preserveVerification ? $question->approved_by : null,
                'approved_at' => $preserveVerification ? $question->approved_at : null,
            ]);
            if (! $preserveVerification) {
                $question->verifications()->delete();
            }
            $this->syncOptions($question, $data['options'] ?? []);
        });

        $auditLogger->log($request, 'question.inline_updated', $question, [
            'story_generation_id' => $generation->id,
        ]);

        return back()->with('success', 'Level soal, isi, jawaban, dan pembahasan berhasil diperbarui.');
    }

    public function destroyGenerated(
        Request $request,
        AiGeneration $generation,
        Question $question,
        AuditLogger $auditLogger,
        QuestionDeletionService $deletionService,
    ): RedirectResponse {
        $this->ensureGeneratedQuestion($request, $generation, $question);
        $deletionService->delete($request, $question, $auditLogger);

        return back()->with('success', 'Soal dihapus dari hasil pembuatan AI.');
    }

    public function destroy(Request $request, Question $question, QuestionDeletionService $deletionService, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        $deletionService->delete($request, $question, $auditLogger);

        return to_route('questions.index')->with('success', 'Soal berhasil dihapus.');
    }

    public function duplicateCheck(Request $request, Question $question, QuestionDuplicateDetector $detector): JsonResponse
    {
        $this->ensureAccessible($request, $question);
        $candidates = $detector->candidates($question);

        return response()->json([
            'blocking' => $candidates->contains('blocking', true),
            'candidates' => $candidates,
        ]);
    }

    public function duplicate(Request $request, Question $question, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        $question->load('options');

        $duplicate = DB::transaction(function () use ($question, $request): Question {
            $duplicate = $question->replicate([
                'revision_of_id', 'version', 'superseded_by_id', 'status', 'approved_by', 'approved_at', 'created_at', 'updated_at',
            ]);
            $duplicate->parent_id = $question->id;
            $duplicate->story_generation_id = null;
            $duplicate->author_id = $request->user()->id;
            $duplicate->revision_of_id = null;
            $duplicate->version = 1;
            $duplicate->superseded_by_id = null;
            $duplicate->status = QuestionStatus::Draft;
            $duplicate->title = trim(($question->title ?: 'Salinan soal').' - salinan');
            $duplicate->metadata = [
                ...($question->metadata ?? []),
                'duplicated_from' => $question->id,
            ];
            $duplicate->save();

            foreach ($question->options as $option) {
                $duplicate->options()->create($option->only(['label', 'content', 'is_correct', 'position']));
            }

            return $duplicate;
        });
        $auditLogger->log($request, 'question.duplicated', $duplicate, ['source_question_id' => $question->id]);

        return to_route('questions.edit', $duplicate)->with('success', 'Salinan soal dibuat sebagai draft.');
    }

    public function archive(Request $request, Question $question, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        abort_unless($question->author_id === $request->user()->id, 403, 'Hanya pembuat soal yang dapat mengarsipkan soal ini.');
        $request->validate(['archive_bundle' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($request, $question, $auditLogger): void {
            if ($request->boolean('archive_bundle')) {
                $generation = $question->storyGeneration()->lockForUpdate()->first();
                abort_unless($generation && $generation->requested_by === $request->user()->id
                    && data_get($generation->request_payload, 'format') !== 'direct', 403);
                $questions = Question::query()->where('story_generation_id', $generation->id)
                    ->whereNull('superseded_by_id')->lockForUpdate()->get();
                if ($questions->isEmpty() || $questions->contains(fn (Question $item) => $item->author_id !== $request->user()->id
                    || ! in_array($item->status, [QuestionStatus::Draft, QuestionStatus::Archived], true))) {
                    throw ValidationException::withMessages([
                        'archive_bundle' => 'Hanya bundel draft pribadi yang dapat diarsipkan sekaligus.',
                    ]);
                }
            } else {
                $questions = collect([$question->newQuery()->lockForUpdate()->findOrFail($question->id)]);
            }
            foreach ($questions as $item) {
                if ($item->status !== QuestionStatus::Archived) {
                    $item->update(['status' => QuestionStatus::Archived]);
                    $auditLogger->log($request, 'question.archived', $item);
                }
            }
        });

        return to_route('questions.index')->with('success', 'Soal dipindahkan ke arsip.');
    }

    public function approve(
        Request $request,
        Question $question,
        AuditLogger $auditLogger,
        QuestionDuplicateDetector $duplicateDetector,
        QuestionVerificationService $verificationService,
    ): RedirectResponse {
        $this->ensureAccessible($request, $question);
        abort_if($question->superseded_by_id !== null, 409, 'Versi soal ini sudah digantikan.');
        if ($question->status !== QuestionStatus::Published && $duplicateDetector->hasBlockingDuplicate($question)) {
            throw ValidationException::withMessages([
                'duplicate' => 'Soal belum dapat diverifikasi karena ditemukan soal lain yang sangat mirip. Edit atau hapus salah satunya terlebih dahulu.',
            ]);
        }

        $result = $verificationService->verify($question, $request->user());

        if ($result['created']) {
            $auditLogger->log($request, 'question.verified', $question, [
                'verification_count' => $result['count'],
                'published' => $result['published'],
            ]);
            if ($question->author_id !== $request->user()->id) {
                $question->author?->notify(new ActionNotification(
                    $result['published'] ? 'Soal sudah terbit' : 'Verifikasi baru',
                    $result['published']
                        ? "Soal #{$question->id} sudah memperoleh verifikasi yang cukup dan diterbitkan."
                        : "{$request->user()->name} memverifikasi soal #{$question->id} ({$result['count']}/".QuestionVerificationService::requiredFor($question).').',
                    route('questions.show', $question, absolute: false),
                    $result['published'] ? 'success' : 'info',
                ));
            }
        }

        if ($result['published']) {
            $auditLogger->log($request, 'question.published', $question, [
                'verification_count' => $result['count'],
            ]);

            return back()->with('success', 'Verifikasi guru ke-3 tercatat. Soal otomatis diterbitkan dan siap masuk paket ujian.');
        }

        if ($result['already_published']) {
            return back()->with(
                'success',
                $result['created']
                    ? "Verifikasi tambahan Anda tercatat. Soal tetap terbit dengan total {$result['count']} verifikator guru."
                    : "Anda sudah memverifikasi soal ini. Total verifikator tetap {$result['count']} guru.",
            );
        }

        if (! $result['created']) {
            return back()->with('success', "Anda sudah memverifikasi soal ini. Progres tetap {$result['count']} guru.");
        }

        $total = $result['remaining'] + $result['count'];

        return back()->with(
            'success',
            "Verifikasi Anda tercatat ({$result['count']}/{$total}). Masih diperlukan {$result['remaining']} guru lagi.",
        );
    }

    public function requestRevision(Request $request, Question $question, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        abort_unless($request->user()->hasRole(UserRole::Teacher), 403);
        abort_if($question->author_id === $request->user()->id, 422, 'Pembuat soal tidak dapat meminta perbaikan pada soalnya sendiri.');
        abort_unless($question->status === QuestionStatus::Review, 409, 'Permintaan perbaikan hanya dapat diberikan saat soal menunggu verifikasi.');

        $data = $request->validate([
            'comment' => ['required', 'string', 'min:5', 'max:3000'],
        ], ['comment.required' => 'Komentar perbaikan wajib diisi.', 'comment.min' => 'Komentar perbaikan minimal 5 karakter.']);

        $comment = $question->reviewComments()->create([
            'reviewer_id' => $request->user()->id,
            'comment' => trim($data['comment']),
        ]);
        $question->verifications()->where('verifier_id', $request->user()->id)->delete();

        $question->author?->notify(new ActionNotification(
            'Soal perlu diperbaiki',
            "{$request->user()->name} memberikan komentar perbaikan pada soal #{$question->id}.",
            route('questions.show', $question, absolute: false),
            'warning',
        ));
        $auditLogger->log($request, 'question.revision_requested', $question, ['comment_id' => $comment->id]);

        return back()->with('success', 'Status soal menjadi Perlu perbaikan. Pembuat soal sudah diberi notifikasi.');
    }

    public function resolveReviewComment(Request $request, Question $question, QuestionReviewComment $comment, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureAccessible($request, $question);
        abort_unless($question->author_id === $request->user()->id, 403, 'Hanya pembuat soal yang dapat menindaklanjuti komentar.');
        abort_unless($comment->question_id === $question->id, 404);
        abort_if($comment->resolved_at !== null, 409, 'Komentar ini sudah ditindaklanjuti.');

        $comment->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);
        $comment->reviewer?->notify(new ActionNotification(
            'Perbaikan soal ditindaklanjuti',
            "{$request->user()->name} menandai komentar Anda pada soal #{$question->id} sudah ditindaklanjuti. Verifikasi dapat dilanjutkan setelah semua komentar selesai.",
            route('questions.show', $question, absolute: false),
            'success',
        ));
        $auditLogger->log($request, 'question.review_comment_resolved', $question, ['comment_id' => $comment->id]);

        return back()->with('success', 'Komentar ditandai sudah ditindaklanjuti.');
    }

    public function updateStatus(
        Request $request,
        Question $question,
        AuditLogger $auditLogger,
        QuestionDuplicateDetector $duplicateDetector,
        QuestionVerificationService $verificationService,
    ): RedirectResponse {
        $this->ensureAccessible($request, $question);
        abort_unless($question->author_id === $request->user()->id, 403, 'Hanya pembuat soal yang dapat mengubah status soal ini.');
        abort_if($question->status === QuestionStatus::Published, 409, 'Soal yang sudah terbit tidak dapat diubah statusnya.');

        $targetStatus = $request->input('status') === 'review' ? QuestionStatus::Review : QuestionStatus::Draft;
        $metadata = $question->metadata ?? [];
        $metadata['verification_locked'] = $targetStatus === QuestionStatus::Draft;
        $isAuthorSubmitting = $targetStatus === QuestionStatus::Review && $question->author_id === $request->user()->id;

        if ($isAuthorSubmitting && $duplicateDetector->hasBlockingDuplicate($question)) {
            throw ValidationException::withMessages([
                'duplicate' => 'Soal belum dapat diajukan karena ditemukan soal lain yang sangat mirip. Edit atau hapus salah satunya terlebih dahulu.',
            ]);
        }

        $verificationResult = null;
        DB::transaction(function () use ($question, $targetStatus, $metadata, $isAuthorSubmitting, $request, $verificationService, &$verificationResult): void {
            $question->update([
                'status' => $targetStatus,
                'metadata' => $metadata,
            ]);

            if ($targetStatus === QuestionStatus::Draft) {
                $question->verifications()->delete();
            } elseif ($isAuthorSubmitting) {
                $verificationResult = $verificationService->verify($question->fresh(), $request->user(), allowAuthor: true);
            }
        });

        $auditLogger->log($request, 'question.status_changed', $question, [
            'status' => $question->fresh()->status->value,
        ]);

        if ($verificationResult && $verificationResult['created']) {
            $auditLogger->log($request, 'question.verified', $question, [
                'verification_count' => $verificationResult['count'],
                'published' => $verificationResult['published'],
            ]);
        }

        $message = $verificationResult
            ? "Soal diajukan dan verifikasi Anda tercatat ({$verificationResult['count']}/".QuestionVerificationService::requiredFor($question).').'
            : ($targetStatus === QuestionStatus::Review
                ? 'Soal diajukan ke status menunggu verifikasi guru.'
                : 'Soal dikembalikan ke status draft pribadi.');

        return back()->with('success', $message);
    }

    private function verificationSummary(Question $question, User $user): array
    {
        $count = $question->verifications->count();
        $required = QuestionVerificationService::requiredFor($question);
        $hasOpenComments = $question->reviewComments->contains(fn (QuestionReviewComment $comment): bool => $comment->resolved_at === null);

        return [
            'required' => $required,
            'count' => $count,
            'remaining' => max(0, $required - $count),
            'currentUserVerified' => $question->verifications->contains('verifier_id', $user->id),
            'canVerify' => $user->hasRole(UserRole::Admin, UserRole::Teacher)
                && in_array($question->status, [QuestionStatus::Review, QuestionStatus::Published], true)
                && $question->superseded_by_id === null
                && ! $hasOpenComments
                && ! (bool) data_get($question->metadata, 'verification_locked', false),
            'hasOpenComments' => $hasOpenComments,
            'verifiers' => $question->verifications->map(fn ($verification): array => [
                'id' => $verification->verifier_id,
                'name' => $verification->verifier?->name ?? 'Guru tidak aktif',
                'verifiedAt' => $verification->verified_at,
            ])->values(),
        ];
    }

    private function validatedData(Request $request, ?Question $existingQuestion = null): array
    {
        $allowedQuestionTypes = $request->user()->hasRole(UserRole::Admin)
            ? array_column(QuestionType::cases(), 'value')
            : $this->questionTypeConfiguration->enabledValues($request->user()->school);
        if ($existingQuestion) {
            $allowedQuestionTypes[] = $existingQuestion->type->value;
        }

        $data = $request->validate([
            'return_generation_id' => ['nullable', 'integer'],
            'subject_id' => ['required', 'integer'],
            'competency_id' => ['required', 'integer'],
            'question_blueprint_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in(array_unique($allowedQuestionTypes))],
            'title' => ['nullable', 'string', 'max:255'],
            ...app(SharedStimulusService::class)->rules(),
            'prompt' => ['required', 'string', 'max:10000'],
            'explanation' => ['nullable', 'string', 'max:10000'],
            'explanation_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'explanation_image_alt' => ['nullable', 'string', 'max:255'],
            'remove_explanation_image' => ['nullable', 'boolean'],
            'difficulty' => ['required', 'integer', 'between:1,3'],
            'grade_level' => ['required', 'integer', Rule::in([6, 9, 12])],
            'cognitive_level' => ['nullable', 'string', 'max:100'],
            'options' => ['exclude_unless:type,single_choice,multiple_choice', 'array', 'max:10'],
            'options.*.id' => ['nullable', 'integer', Rule::in($existingQuestion?->options()->pluck('id')->all() ?? [])],
            'options.*.content' => ['nullable', 'string', 'max:3000'],
            'options.*.is_correct' => ['required_with:options', 'boolean'],
            'options.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'options.*.image_alt' => ['nullable', 'string', 'max:255'],
            'options.*.remove_image' => ['nullable', 'boolean'],
            'accepted_answers' => ['array'],
            'accepted_answers.*' => ['nullable', 'string', 'max:500'],
            'matching_pairs' => ['exclude_unless:type,matching', 'required', 'array', 'between:2,8'],
            'matching_pairs.*.left_id' => ['nullable', 'uuid', 'distinct'],
            'matching_pairs.*.left' => ['required', 'string', 'max:1000'],
            'matching_pairs.*.right_id' => ['nullable', 'uuid', 'distinct'],
            'matching_pairs.*.right' => ['required', 'string', 'max:1000'],
            'matching_distractors' => ['exclude_unless:type,matching', 'array', 'max:4'],
            'matching_distractors.*.id' => ['nullable', 'uuid', 'distinct'],
            'matching_distractors.*.content' => ['required_with:matching_distractors', 'string', 'max:1000'],
            'matrix_columns' => ['exclude_unless:type,category_matrix', 'required', 'array', 'between:2,4'],
            'matrix_columns.*.id' => ['nullable', 'uuid', 'distinct'],
            'matrix_columns.*.label' => ['required', 'string', 'max:255'],
            'matrix_rows' => ['exclude_unless:type,category_matrix', 'required', 'array', 'between:2,10'],
            'matrix_rows.*.id' => ['nullable', 'uuid', 'distinct'],
            'matrix_rows.*.statement' => ['required', 'string', 'max:1000'],
            'matrix_rows.*.correct_column_index' => ['required', 'integer', 'between:0,3'],
            'matrix_rows.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'matrix_rows.*.image_alt' => ['nullable', 'string', 'max:255'],
            'matrix_rows.*.remove_image' => ['nullable', 'boolean'],
            'target_assessment_id' => ['nullable', 'integer', 'exists:assessments,id'],
        ], [
            'options.*.content.max' => 'Pilihan jawaban ke-:position maksimal 3.000 karakter.',
            'options.*.is_correct.required_with' => 'Status kunci pilihan jawaban ke-:position belum ditentukan.',
            'stimulus_pie_items.*.label.required' => 'Label kategori diagram ke-:position belum diisi.',
            'stimulus_pie_items.*.label.max' => 'Label kategori diagram ke-:position maksimal 60 karakter.',
            'stimulus_pie_items.*.value.required' => 'Nilai kategori diagram ke-:position belum diisi.',
            'stimulus_pie_items.*.value.numeric' => 'Nilai kategori diagram ke-:position harus berupa angka.',
            'stimulus_pie_items.*.value.min' => 'Nilai kategori diagram ke-:position tidak boleh negatif.',
        ]);

        $data = app(SharedStimulusService::class)->normalize($data);

        $usingExistingSubject = $existingQuestion && (int) $existingQuestion->competency->subject_id === (int) $data['subject_id'];
        $subjectExists = Subject::query()
            ->whereKey($data['subject_id'])
            ->when(
                ! $request->user()->hasRole(UserRole::Admin) && ! $usingExistingSubject,
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('school_id')
                    ->orWhere('school_id', $request->user()->school_id)),
            )
            ->exists();

        if (! $subjectExists) {
            throw ValidationException::withMessages([
                'subject_id' => 'Mata pelajaran tidak tersedia.',
            ]);
        }

        $competency = Competency::query()
            ->whereKey($data['competency_id'])
            ->when(
                ! $request->user()->hasRole(UserRole::Admin) && ! $usingExistingSubject,
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('school_id')
                    ->orWhere('school_id', $request->user()->school_id)),
            )
            ->firstOrFail();

        if ($competency->subject_id !== (int) $data['subject_id']) {
            throw ValidationException::withMessages([
                'competency_id' => 'Kompetensi harus berasal dari mata pelajaran yang dipilih.',
            ]);
        }

        if ($competency->grade_level !== (int) $data['grade_level']) {
            throw ValidationException::withMessages([
                'grade_level' => 'Jenjang soal harus sama dengan jenjang kompetensi.',
            ]);
        }

        $blueprintId = (int) ($data['question_blueprint_id'] ?? 0);
        if ($blueprintId > 0) {
            $blueprintExists = QuestionBlueprint::query()
                ->whereKey($blueprintId)
                ->where('subject_id', $competency->subject_id)
                ->when(
                    ! $request->user()->hasRole(UserRole::Admin) && ! $usingExistingSubject,
                    fn ($query) => $query->where(fn ($scope) => $scope
                        ->whereNull('school_id')
                        ->orWhere('school_id', $request->user()->school_id)),
                )
                ->exists();
            if (! $blueprintExists) {
                throw ValidationException::withMessages([
                    'question_blueprint_id' => 'Tipe soal tidak tersedia untuk kompetensi ini.',
                ]);
            }
        }

        $type = QuestionType::from($data['type']);
        $data['accepted_answers'] = array_values(array_filter($data['accepted_answers'] ?? [], fn ($answer): bool => is_string($answer) && trim($answer) !== ''));
        $correctCount = collect($data['options'] ?? [])->where('is_correct', true)->count();
        $bundleFormat = data_get($existingQuestion?->metadata, 'bundle_answer_format');
        if ($bundleFormat !== null) {
            $expectedType = $bundleFormat === 'true_false' ? QuestionType::CategoryMatrix->value : $bundleFormat;
            if ($data['type'] !== $expectedType) {
                throw ValidationException::withMessages(['type' => 'Bentuk soal harus mengikuti komposisi bundle.']);
            }
            if ($bundleFormat === 'true_false' && (count($data['matrix_rows'] ?? []) !== 3 || count($data['matrix_columns'] ?? []) !== 2)) {
                throw ValidationException::withMessages(['matrix_rows' => 'Benar/Salah pada bundle wajib memiliki tepat tiga pernyataan dan dua kategori.']);
            }
            if ($bundleFormat === 'single_choice' && count($data['options'] ?? []) !== 4) {
                throw ValidationException::withMessages(['options' => 'Pilihan Ganda pada bundle wajib memiliki tepat empat pilihan jawaban.']);
            }
        }

        if (in_array($type, [QuestionType::SingleChoice, QuestionType::MultipleChoice], true)) {
            $existingOptionIllustrations = $this->optionIllustrationsForData($existingQuestion, $data['options'] ?? []);
            $emptyOptionIndex = collect($data['options'] ?? [])->search(function (array $option, int $index) use ($request, $existingOptionIllustrations): bool {
                $hasText = trim((string) ($option['content'] ?? '')) !== '';
                $hasUpload = $request->hasFile("options.{$index}.image");
                $keepsExistingImage = ! ($option['remove_image'] ?? false) && is_array($existingOptionIllustrations[$index] ?? null);

                return ! $hasText && ! $hasUpload && ! $keepsExistingImage;
            });

            if ($emptyOptionIndex !== false) {
                throw ValidationException::withMessages([
                    "options.{$emptyOptionIndex}.content" => 'Isi teks atau upload gambar untuk pilihan jawaban ini.',
                ]);
            }
        }

        if ($type === QuestionType::SingleChoice && (count($data['options'] ?? []) < 2 || $correctCount !== 1)) {
            throw ValidationException::withMessages([
                'options' => 'Pilihan tunggal membutuhkan minimal dua opsi dan tepat satu jawaban benar.',
            ]);
        }

        if ($type === QuestionType::MultipleChoice && (count($data['options'] ?? []) < 2 || $correctCount < 2)) {
            throw ValidationException::withMessages([
                'options' => 'Pilihan kompleks membutuhkan minimal dua opsi dan dua jawaban benar.',
            ]);
        }

        if ($type === QuestionType::ShortAnswer && empty($data['accepted_answers'])) {
            throw ValidationException::withMessages([
                'accepted_answers' => 'Isian singkat membutuhkan minimal satu jawaban yang diterima.',
            ]);
        }

        if ($type === QuestionType::Matching) {
            $leftItems = collect($data['matching_pairs'])->pluck('left')->map(fn (string $value): string => mb_strtolower(trim($value)));
            $rightItems = collect($data['matching_pairs'])->pluck('right')
                ->merge(collect($data['matching_distractors'] ?? [])->pluck('content'))
                ->map(fn (string $value): string => mb_strtolower(trim($value)));

            if ($leftItems->unique()->count() !== $leftItems->count() || $rightItems->unique()->count() !== $rightItems->count()) {
                throw ValidationException::withMessages([
                    'matching_pairs' => 'Isi pada setiap lajur harus unik agar pasangan tidak ambigu.',
                ]);
            }
        }

        if ($type === QuestionType::CategoryMatrix) {
            $columnLabels = collect($data['matrix_columns'])->pluck('label')->map(fn (string $value): string => mb_strtolower(trim($value)));
            $statements = collect($data['matrix_rows'])->pluck('statement')->map(fn (string $value): string => mb_strtolower(trim($value)));
            $invalidColumn = collect($data['matrix_rows'])->contains(
                fn (array $row): bool => $row['correct_column_index'] >= count($data['matrix_columns']),
            );

            if ($columnLabels->unique()->count() !== $columnLabels->count()
                || $statements->unique()->count() !== $statements->count()
                || $invalidColumn) {
                throw ValidationException::withMessages([
                    'matrix_rows' => 'Kategori dan pernyataan harus unik serta setiap kunci harus memilih kategori yang tersedia.',
                ]);
            }
        }

        if (! in_array($type, [QuestionType::SingleChoice, QuestionType::MultipleChoice], true)) {
            $data['options'] = [];
        }

        return $data;
    }

    private function returnGeneration(Request $request, Question $question): ?AiGeneration
    {
        $generationId = $request->integer('return_generation_id');
        if ($generationId === 0 || $question->story_generation_id !== $generationId) {
            return null;
        }

        return AiGeneration::query()
            ->whereKey($generationId)
            ->where('type', AiGenerationType::StoryQuestions)
            ->first();
    }

    private function ensureGeneratedQuestion(Request $request, AiGeneration $generation, Question $question): void
    {
        $this->ensureAccessible($request, $question);
        abort_unless(
            $generation->type === AiGenerationType::StoryQuestions
            && $question->story_generation_id === $generation->id
            && in_array($question->id, data_get($generation->result_payload, 'question_ids', []), true),
            404,
        );
    }

    private function attributes(array $data, array $existingMetadata = []): array
    {
        $type = QuestionType::from($data['type']);
        $metadata = $existingMetadata;

        if ($type === QuestionType::ShortAnswer) {
            $metadata['accepted_answers'] = $data['accepted_answers'];
        } else {
            unset($metadata['accepted_answers']);
        }

        if ($type === QuestionType::Matching) {
            $metadata['matching_pairs'] = collect($data['matching_pairs'])->map(fn (array $pair): array => [
                'left_id' => $pair['left_id'] ?? (string) Str::uuid(),
                'left' => trim($pair['left']),
                'right_id' => $pair['right_id'] ?? (string) Str::uuid(),
                'right' => trim($pair['right']),
            ])->all();
            $metadata['matching_distractors'] = collect($data['matching_distractors'] ?? [])->map(fn (array $distractor): array => [
                'id' => $distractor['id'] ?? (string) Str::uuid(),
                'content' => trim($distractor['content']),
            ])->all();
        } else {
            unset($metadata['matching_pairs'], $metadata['matching_distractors']);
        }

        if ($type === QuestionType::CategoryMatrix) {
            $columns = collect($data['matrix_columns'])->map(fn (array $column): array => [
                'id' => $column['id'] ?? (string) Str::uuid(),
                'label' => trim($column['label']),
            ])->values();
            $metadata['matrix_columns'] = $columns->all();
            $metadata['matrix_rows'] = collect($data['matrix_rows'])->map(fn (array $row): array => [
                'id' => $row['id'] ?? (string) Str::uuid(),
                'statement' => trim($row['statement']),
                'correct_column_id' => $columns[$row['correct_column_index']]['id'],
                ...(isset($row['_illustration']) ? ['illustration' => $row['_illustration']] : []),
            ])->all();
        } else {
            unset($metadata['matrix_columns'], $metadata['matrix_rows']);
        }

        $metadata = app(SharedStimulusService::class)->visualMetadata($data, $metadata);

        return [
            'competency_id' => $data['competency_id'],
            'question_blueprint_id' => $data['question_blueprint_id'] ?? null,
            'type' => $type,
            'title' => $data['title'] ?? null,
            'stimulus' => $data['stimulus'] ?? null,
            'prompt' => $data['prompt'],
            'explanation' => $data['explanation'] ?? null,
            'difficulty' => $data['difficulty'],
            'grade_level' => $data['grade_level'],
            'cognitive_level' => $data['cognitive_level'] ?? null,
            'metadata' => $metadata ?: null,
        ];
    }

    private function storeStimulusImage(Request $request, array $data, StimulusImageService $imageService): ?array
    {
        return app(SharedStimulusService::class)->storeStimulusImage($request, $data, $imageService);
    }

    private function withStimulusImage(array $metadata, array $data, ?array $illustration): array
    {
        return app(SharedStimulusService::class)->withStimulusImage($metadata, $data, $illustration);
    }

    private function storeSecondaryStimulusImage(Request $request, array $data, StimulusImageService $imageService): ?array
    {
        return app(SharedStimulusService::class)->storeSecondaryStimulusImage($request, $data, $imageService);
    }

    private function withSecondaryStimulusImage(array $metadata, array $data, ?array $illustration): array
    {
        return app(SharedStimulusService::class)->withSecondaryStimulusImage($metadata, $data, $illustration);
    }

    private function storeAdditionalStimulusImages(Request $request, array $data, StimulusImageService $imageService): array
    {
        return app(SharedStimulusService::class)->storeAdditionalStimulusImages($request, $data, $imageService);
    }

    private function withAdditionalStimulusImages(array $metadata, array $data, array $uploaded): array
    {
        return app(SharedStimulusService::class)->withAdditionalStimulusImages($metadata, $data, $uploaded);
    }

    private function storeAdditionalStimulusTemplates(Request $request, array $data): array
    {
        return app(SharedStimulusService::class)->storeAdditionalStimulusTemplates($request, $data);
    }

    private function withAdditionalStimulusTemplates(array $metadata, array $templates): array
    {
        return app(SharedStimulusService::class)->withAdditionalStimulusTemplates($metadata, $templates);
    }

    private function storeExplanationImage(Request $request, array $data, StimulusImageService $imageService): ?array
    {
        $file = $request->file('explanation_image');

        if ($file === null) {
            return null;
        }

        return $imageService->store(
            $file,
            $request->user()->school_id,
            trim($data['explanation_image_alt'] ?? '') ?: 'Gambar pembahasan soal',
            'explanation_image',
            'question-explanations',
        );
    }

    private function withExplanationImage(array $metadata, array $data, ?array $illustration): array
    {
        if ($illustration !== null) {
            $metadata['explanation_illustration'] = $illustration;
        } elseif ($data['remove_explanation_image'] ?? false) {
            unset($metadata['explanation_illustration']);
        } elseif (isset($metadata['explanation_illustration']) && trim($data['explanation_image_alt'] ?? '') !== '') {
            $metadata['explanation_illustration']['alt'] = trim($data['explanation_image_alt']);
        }

        return $metadata;
    }

    private function storeMatrixRowImages(Request $request, array $data, StimulusImageService $imageService): array
    {
        if (($data['type'] ?? null) !== QuestionType::CategoryMatrix->value) {
            return [];
        }

        return collect($request->file('matrix_rows', []))->mapWithKeys(function (array $rowFiles, int $index) use ($data, $request, $imageService): array {
            $file = $rowFiles['image'] ?? null;
            if ($file === null) {
                return [];
            }

            return [$index => $imageService->store(
                $file,
                $request->user()->school_id,
                trim(data_get($data, "matrix_rows.{$index}.image_alt", '')) ?: 'Gambar pernyataan '.($index + 1),
                "matrix_rows.{$index}.image",
                'question-matrix-rows',
            )];
        })->all();
    }

    private function withMatrixRowImages(array $data, array $existingRows, array $uploaded): array
    {
        if (($data['type'] ?? null) !== QuestionType::CategoryMatrix->value) {
            return $data;
        }

        $existingById = collect($existingRows)->keyBy('id');
        $data['matrix_rows'] = collect($data['matrix_rows'])->map(function (array $row, int $index) use ($existingById, $uploaded): array {
            $illustration = $uploaded[$index]
                ?? (($row['remove_image'] ?? false) ? null : data_get($existingById->get($row['id'] ?? ''), 'illustration'));

            if (is_array($illustration)) {
                $illustration['alt'] = trim($row['image_alt'] ?? '') ?: ($illustration['alt'] ?? 'Gambar pernyataan '.($index + 1));
                $row['_illustration'] = $illustration;
            }

            return $row;
        })->all();

        return $data;
    }

    private function storeOptionImages(Request $request, array $data, StimulusImageService $imageService): array
    {
        if (! in_array($data['type'] ?? null, [QuestionType::SingleChoice->value, QuestionType::MultipleChoice->value], true)) {
            return [];
        }

        return collect($request->file('options', []))->mapWithKeys(function (array $optionFiles, int $index) use ($data, $request, $imageService): array {
            $file = $optionFiles['image'] ?? null;
            if ($file === null) {
                return [];
            }

            return [$index => $imageService->store(
                $file,
                $request->user()->school_id,
                trim(data_get($data, "options.{$index}.image_alt", '')) ?: 'Gambar pilihan '.chr(65 + $index),
                "options.{$index}.image",
                'question-options',
            )];
        })->all();
    }

    private function optionIllustrationsForData(?Question $question, array $options): array
    {
        $existing = data_get($question?->metadata, 'option_illustrations', []);
        $ids = $question?->options()->orderBy('position')->pluck('id')->all() ?? [];

        return collect($options)->map(function (array $option, int $index) use ($existing, $ids): ?array {
            if (array_key_exists('id', $option)) {
                $index = $option['id'] === null ? false : array_search((int) $option['id'], $ids, true);
                if ($index === false) {
                    return null;
                }
            }

            return $existing[$index] ?? null;
        })->all();
    }

    private function withOptionImages(array $metadata, array $data, array $uploaded): array
    {
        if (! in_array($data['type'] ?? null, [QuestionType::SingleChoice->value, QuestionType::MultipleChoice->value], true)) {
            unset($metadata['option_illustrations']);

            return $metadata;
        }

        $existing = $metadata['option_illustrations'] ?? [];
        $metadata['option_illustrations'] = collect($data['options'] ?? [])->map(function (array $option, int $index) use ($existing, $uploaded): ?array {
            $illustration = $uploaded[$index]
                ?? (($option['remove_image'] ?? false) ? null : ($existing[$index] ?? null));

            if (! is_array($illustration)) {
                return null;
            }

            $illustration['alt'] = trim($option['image_alt'] ?? '') ?: ($illustration['alt'] ?? 'Gambar pilihan '.chr(65 + $index));

            return $illustration;
        })->all();

        if (! collect($metadata['option_illustrations'])->contains(fn (mixed $illustration): bool => is_array($illustration))) {
            unset($metadata['option_illustrations']);
        }

        return $metadata;
    }

    private function deleteStoredIllustration(?array $illustration): void
    {
        app(SharedStimulusService::class)->deleteStoredIllustration($illustration);
    }

    private function stimulusSvgTemplates(): array
    {
        return app(SharedStimulusService::class)->stimulusSvgTemplates();
    }

    private function syncOptions(Question $question, array $options): void
    {
        $question->options()->delete();
        foreach ($options as $index => $option) {
            $question->options()->create([
                'label' => chr(65 + $index),
                'content' => trim((string) ($option['content'] ?? '')),
                'is_correct' => $option['is_correct'],
                'position' => $index + 1,
            ]);
        }
    }

    private function competencies(Request $request, ?Question $existingQuestion = null)
    {
        return Competency::query()
            ->when(
                ! $request->user()->hasRole(UserRole::Admin),
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('school_id')
                    ->orWhere('school_id', $request->user()->school_id)
                    ->when($existingQuestion !== null, fn ($scope) => $scope->orWhere('subject_id', $existingQuestion?->competency?->subject_id))),
            )
            ->orderBy('grade_level')
            ->orderBy('domain')
            ->orderBy('name')
            ->get(['id', 'subject_id', 'parent_id', 'code', 'domain', 'name', 'grade_level']);
    }

    private function subjects(Request $request, ?Question $existingQuestion = null)
    {
        return Subject::query()
            ->when(
                ! $request->user()->hasRole(UserRole::Admin),
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('school_id')
                    ->orWhere('school_id', $request->user()->school_id)
                    ->when($existingQuestion !== null, fn ($scope) => $scope->orWhere('id', $existingQuestion?->competency?->subject_id))),
            )
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'ai_question_format']);
    }

    private function questionBlueprints(Request $request, ?Question $existingQuestion = null)
    {
        return QuestionBlueprint::query()
            ->when(
                ! $request->user()->hasRole(UserRole::Admin),
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->whereNull('school_id')
                    ->orWhere('school_id', $request->user()->school_id)
                    ->when($existingQuestion !== null, fn ($scope) => $scope->orWhere('subject_id', $existingQuestion?->competency?->subject_id))),
            )
            ->with('competencies:id')
            ->orderBy('name')
            ->get(['id', 'subject_id', 'code', 'name'])
            ->map(fn (QuestionBlueprint $blueprint): array => [
                ...$blueprint->only(['id', 'subject_id', 'code', 'name']),
                'competency_ids' => $blueprint->competencies->pluck('id'),
            ]);
    }

    private function assessmentsForQuestion(Request $request): Collection
    {
        return Assessment::query()
            ->whereIn('status', [AssessmentStatus::Draft, AssessmentStatus::Published])
            ->with(['questions:id,competency_id', 'questions.competency:id,parent_id,code,name'])
            ->oldest() // oldest first — so frontend can suggest the earliest package that still needs coverage
            ->get(['id', 'title', 'grade_level', 'subject_id', 'created_at'])
            ->map(fn (Assessment $a): array => [
                'id' => $a->id,
                'title' => $a->title,
                'grade_level' => $a->grade_level,
                'subject_id' => $a->subject_id,
                'created_at' => $a->created_at,
                // competency_id (sub-competency) => count of questions already in this assessment
                'competency_coverage' => $a->questions
                    ->pluck('competency')
                    ->filter()
                    ->groupBy('id')
                    ->map->count()
                    ->toArray(),
            ]);
    }

    private function attachToAssessment(Request $request, Question $question): void
    {
        $assessmentId = (int) ($request->input('target_assessment_id') ?? 0);
        if ($assessmentId === 0 || $question->status === QuestionStatus::Draft) {
            return;
        }

        $assessment = Assessment::query()
            ->whereIn('status', [AssessmentStatus::Draft, AssessmentStatus::Published])
            ->find($assessmentId);

        if (! $assessment) {
            return;
        }

        // Only attach if not already in the assessment
        if (! $assessment->questions()->whereKey($question->id)->exists()) {
            $nextPosition = $assessment->questions()->count() + 1;
            $assessment->questions()->attach($question->id, [
                'position' => $nextPosition,
                'points' => 1,
                'snapshot' => null,
            ]);
        }
    }

    private function ensureAccessible(Request $request, Question $question): void
    {
        $isPrivateDraft = in_array($question->status, [QuestionStatus::Draft, QuestionStatus::Archived], true);

        abort_unless(
            ! $isPrivateDraft
            || $question->author_id === $request->user()->id
            || $request->user()->hasRole(UserRole::Admin),
            404,
        );
    }
}
