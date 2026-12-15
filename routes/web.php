<?php

use App\Http\Controllers\Admin\AiQuotaController;
use App\Http\Controllers\Admin\AttemptDeletionController;
use App\Http\Controllers\Admin\IndonesianBundleController;
use App\Http\Controllers\Admin\QuestionTypeSettingController;
use App\Http\Controllers\Admin\SchoolFollowUpController;
use App\Http\Controllers\Admin\SchoolSubdistrictController;
use App\Http\Controllers\Admin\TeacherQuestionAnalyticsController;
use App\Http\Controllers\Admin\TeacherVerificationAnalyticsController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\VerificationSettingController;
use App\Http\Controllers\AiQuestionController;
use App\Http\Controllers\AiQuestionReviewController;
use App\Http\Controllers\AiStoryIllustrationController;
use App\Http\Controllers\AiStoryQuestionController;
use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AssessmentMonitoringController;
use App\Http\Controllers\AssessmentPreviewController;
use App\Http\Controllers\AssessmentScheduleController;
use App\Http\Controllers\AttemptController;
use App\Http\Controllers\AttemptEventController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\CensoredWordController;
use App\Http\Controllers\ChatMessageController;
use App\Http\Controllers\CompetencyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExamPacketController;
use App\Http\Controllers\ManualIndonesianBundleController;
use App\Http\Controllers\MonitoringAiAnalysisController;
use App\Http\Controllers\MonitoringPackageQuestionsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuestionBlueprintController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\QuestionImportController;
use App\Http\Controllers\RankingController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RetakeRequestController;
use App\Http\Controllers\ScheduleQuotaRequestController;
use App\Http\Controllers\SchoolProfileController;
use App\Http\Controllers\SchoolStudentController;
use App\Http\Controllers\StudentAccountActionController;
use App\Http\Controllers\StudentChatController;
use App\Http\Controllers\StudentLoginCardController;
use App\Http\Controllers\StudentPresenceController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\TeacherChatController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/akses-dibatasi', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))
    ->name('access.restricted');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/{notification}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/assessments', [AssessmentController::class, 'index'])->name('assessments.index');

    Route::middleware('role:admin,teacher')->group(function () {
        Route::get('/rankings', RankingController::class)->name('rankings.index');
        Route::get('/student-chats', [TeacherChatController::class, 'index'])->name('teacher-chat.index');
        Route::get('/student-chats/{student}', [TeacherChatController::class, 'show'])->name('teacher-chat.show');
        Route::get('/censored-words', [CensoredWordController::class, 'index'])->name('censored-words.index');
        Route::post('/censored-words', [CensoredWordController::class, 'store'])->name('censored-words.store');
        Route::delete('/censored-words/{censoredWord}', [CensoredWordController::class, 'destroy'])->name('censored-words.destroy');
        Route::post('/censored-words/responses', [CensoredWordController::class, 'storeResponse'])->name('censored-words.responses.store');
        Route::put('/censored-words/responses/{censoredResponse}', [CensoredWordController::class, 'updateResponse'])->name('censored-words.responses.update');
        Route::delete('/censored-words/responses/{censoredResponse}', [CensoredWordController::class, 'destroyResponse'])->name('censored-words.responses.destroy');
        Route::post('/censored-words/test', [CensoredWordController::class, 'test'])->name('censored-words.test');
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('/questions/import', [QuestionImportController::class, 'create'])->name('questions.import.create');
        Route::post('/questions/import', [QuestionImportController::class, 'store'])->name('questions.import.store');
        Route::get('/questions/import/template', [QuestionImportController::class, 'template'])->name('questions.import.template');
        Route::get('/questions/manual-bundle/create', [ManualIndonesianBundleController::class, 'create'])->name('manual-story-bundles.create');
        Route::post('/questions/manual-bundle', [ManualIndonesianBundleController::class, 'store'])->name('manual-story-bundles.store');
        Route::get('/story-questions/create', [AiStoryQuestionController::class, 'create'])->name('story-questions.create');
        Route::get('/ai-questions/create', [AiStoryQuestionController::class, 'create'])->name('ai-questions.create');
        Route::get('/json-questions/create', [AiStoryQuestionController::class, 'create'])->name('json-questions.create');
        Route::post('/json-questions', [AiStoryQuestionController::class, 'storeJson'])->name('json-questions.store');
        Route::post('/story-questions', [AiStoryQuestionController::class, 'store'])->name('story-questions.store');
        Route::post('/ai-questions', [AiStoryQuestionController::class, 'store'])->name('ai-questions.store');
        Route::get('/story-questions/{generation}', [AiStoryQuestionController::class, 'show'])->name('story-questions.show');
        Route::get('/ai-questions/{generation}', [AiStoryQuestionController::class, 'show'])->name('ai-questions.show');
        Route::post('/story-questions/{generation}/retry', [AiStoryQuestionController::class, 'retry'])->name('story-questions.retry');
        Route::post('/ai-questions/{generation}/retry', [AiStoryQuestionController::class, 'retry'])->name('ai-questions.retry');
        Route::post('/story-questions/{generation}/publish', [AiStoryQuestionController::class, 'publishBundle'])->name('story-questions.publish');
        Route::post('/story-questions/{generation}/submit-review', [AiStoryQuestionController::class, 'submitForReview'])->name('story-questions.submit-review');
        Route::post('/story-questions/{generation}/revert-draft', [AiStoryQuestionController::class, 'revertToDraft'])->name('story-questions.revert-draft');
        Route::put('/story-questions/{generation}/stimulus', [AiStoryQuestionController::class, 'updateStimulus'])->name('story-questions.update-stimulus');
        Route::post('/ai-questions/{generation}/publish', [AiStoryQuestionController::class, 'publishBundle'])->name('ai-questions.publish');
        Route::post('/ai-questions/{generation}/submit-review', [AiStoryQuestionController::class, 'submitForReview'])->name('ai-questions.submit-review');
        Route::post('/ai-questions/{generation}/revert-draft', [AiStoryQuestionController::class, 'revertToDraft'])->name('ai-questions.revert-draft');
        Route::put('/ai-questions/{generation}/stimulus', [AiStoryQuestionController::class, 'updateStimulus'])->name('ai-questions.update-stimulus');
        Route::delete('/story-questions/{generation}', [AiStoryQuestionController::class, 'destroy'])->name('story-questions.destroy');
        Route::delete('/ai-questions/{generation}', [AiStoryQuestionController::class, 'destroy'])->name('ai-questions.destroy');
        Route::post('/story-questions/{generation}/questions', [AiStoryQuestionController::class, 'storeQuestion'])->name('story-questions.questions.store');
        Route::post('/ai-questions/{generation}/questions', [AiStoryQuestionController::class, 'storeQuestion'])->name('ai-questions.questions.store');
        Route::post('/story-questions/{generation}/questions/generate-ai', [AiStoryQuestionController::class, 'generateQuestion'])->name('story-questions.questions.generate-ai');
        Route::post('/ai-questions/{generation}/questions/generate-ai', [AiStoryQuestionController::class, 'generateQuestion'])->name('ai-questions.questions.generate-ai');
        Route::post('/story-questions/{generation}/questions/{question}/regenerate', [AiStoryQuestionController::class, 'regenerateQuestion'])->name('story-questions.questions.regenerate');
        Route::post('/ai-questions/{generation}/questions/{question}/regenerate', [AiStoryQuestionController::class, 'regenerateQuestion'])->name('ai-questions.questions.regenerate');
        Route::post('/story-questions/{generation}/illustration', [AiStoryIllustrationController::class, 'store'])->name('story-questions.illustration.store');
        Route::post('/ai-questions/{generation}/illustration', [AiStoryIllustrationController::class, 'store'])->name('ai-questions.illustration.store');
        Route::post('/questions/{question}/update-status', [QuestionController::class, 'updateStatus'])->name('questions.update-status');
        Route::post('/questions/{question}/request-revision', [QuestionController::class, 'requestRevision'])->name('questions.request-revision');
        Route::patch('/questions/{question}/review-comments/{comment}/resolve', [QuestionController::class, 'resolveReviewComment'])->name('questions.review-comments.resolve');
        Route::put('/generated-questions/{generation}/questions/{question}', [QuestionController::class, 'inlineUpdate'])->name('generated-questions.inline-update');
        Route::delete('/generated-questions/{generation}/questions/{question}', [QuestionController::class, 'destroyGenerated'])->name('generated-questions.destroy');
        Route::resource('questions', QuestionController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);
        Route::resource('subjects', SubjectController::class)->except('show');
        Route::resource('competencies', CompetencyController::class)->except('show');
        Route::resource('question-types', QuestionBlueprintController::class)
            ->parameters(['question-types' => 'questionType'])
            ->except('show');
        Route::post('/questions/{question}/approve', [QuestionController::class, 'approve'])->name('questions.approve');
        Route::post('/questions/{question}/duplicate-check', [QuestionController::class, 'duplicateCheck'])->name('questions.duplicate-check');
        Route::post('/questions/{question}/duplicate', [QuestionController::class, 'duplicate'])->name('questions.duplicate');
        Route::post('/questions/{question}/archive', [QuestionController::class, 'archive'])->name('questions.archive');
        Route::post('/questions/{question}/ai-variants', [AiQuestionController::class, 'store'])->name('questions.ai-variants.store');
        Route::post('/questions/{question}/ai-review', [AiQuestionReviewController::class, 'store'])->name('questions.ai-review.store');

        Route::get('/assessments/create', [AssessmentController::class, 'create'])->name('assessments.create');
        Route::post('/assessments', [AssessmentController::class, 'store'])->name('assessments.store');
        Route::get('/assessments/{assessment}', [AssessmentController::class, 'show'])->name('assessments.show');
        Route::get('/assessments/{assessment}/preview', [AssessmentController::class, 'preview'])->block()->name('assessments.preview');
        Route::put('/assessments/{assessment}/preview/{token}/answers', [AssessmentPreviewController::class, 'saveAnswers'])->block()->name('assessments.preview.answers');
        Route::post('/assessments/{assessment}/preview/{token}/submit', [AssessmentPreviewController::class, 'submit'])->block()->name('assessments.preview.submit');
        Route::get('/assessments/{assessment}/preview/{token}/result', [AssessmentPreviewController::class, 'result'])->name('assessments.preview.result');
        Route::get('/assessments/{assessment}/edit', [AssessmentController::class, 'edit'])->name('assessments.edit');
        Route::put('/assessments/{assessment}', [AssessmentController::class, 'update'])->name('assessments.update');
        Route::delete('/assessments/{assessment}', [AssessmentController::class, 'destroy'])->name('assessments.destroy');
        Route::post('/assessments/{assessment}/release-review-now', [AssessmentController::class, 'releaseReviewNow'])->name('assessments.release-review-now');
        Route::post('/assessments/{assessment}/publish', [AssessmentController::class, 'publish'])->name('assessments.publish');
        Route::post('/assessments/{assessment}/unpublish', [AssessmentController::class, 'unpublish'])->name('assessments.unpublish');
        Route::delete('/assessments/{assessment}/questions/{question}', [AssessmentController::class, 'removeQuestion'])->name('assessments.questions.remove');
        Route::post('/assessments/{assessment}/questions/swap', [AssessmentController::class, 'swapQuestion'])->name('assessments.questions.swap');
        Route::post('/assessments/{assessment}/questions/attach', [AssessmentController::class, 'attachQuestion'])->name('assessments.questions.attach');
    });

    Route::get('/attendance', AttendanceController::class)->middleware('role:operator')->name('attendance.index');

    Route::middleware('role:admin,operator')->group(function () {
        Route::get('/retake-requests', [RetakeRequestController::class, 'index'])->name('retakes.index');
        Route::post('/retake-requests', [RetakeRequestController::class, 'store'])->name('retakes.store');
        Route::get('/retake-requests/{retakeRequest}/evidence', [RetakeRequestController::class, 'evidence'])->name('retakes.evidence');
        Route::get('/monitoring/{assessment}/package-questions', MonitoringPackageQuestionsController::class)->middleware('throttle:5,1')->name('monitoring.package-questions');
        Route::get('/monitoring/export', [AssessmentMonitoringController::class, 'export'])->middleware('throttle:5,1')->name('monitoring.export');
        Route::get('/monitoring', AssessmentMonitoringController::class)->middleware('throttle:30,1,monitoring-read:')->name('monitoring.index');
        Route::post('/monitoring/{assessment}/ai-analysis', [MonitoringAiAnalysisController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('monitoring.ai-analysis.store');
        Route::get('/schedules/quota-requests', [ScheduleQuotaRequestController::class, 'index'])->name('schedules.quota.index');
        Route::post('/schedules/quota-requests', [ScheduleQuotaRequestController::class, 'store'])->name('schedules.quota.store');
        Route::get('/schedules/quota-requests/{quotaRequest}/evidence', [ScheduleQuotaRequestController::class, 'evidence'])->name('schedules.quota.evidence');
        Route::get('/schedules', [AssessmentScheduleController::class, 'index'])->name('schedules.index');
        Route::post('/schedules', [AssessmentScheduleController::class, 'store'])->name('schedules.store');
        Route::delete('/schedules/{schedule}', [AssessmentScheduleController::class, 'destroy'])->name('schedules.destroy');
        Route::patch('/school/subdistrict', [SchoolProfileController::class, 'updateSubdistrict'])->name('school.subdistrict.update');
        Route::get('/school/settings', [SchoolProfileController::class, 'edit'])->name('school.edit');
        Route::patch('/school/settings', [SchoolProfileController::class, 'update'])->name('school.update');
        Route::post('/school/students/actions', StudentAccountActionController::class)->middleware('throttle:30,1')->name('school.students.actions');
        Route::post('/school/students/login-cards', StudentLoginCardController::class)->middleware('throttle:10,1')->name('school.students.login-cards');
        Route::get('/school/students', SchoolStudentController::class)->middleware('throttle:30,1,student-directory:')->name('school.students.index');
        Route::post('/school/students', [SchoolStudentController::class, 'store'])->name('school.students.store');
        Route::get('/school/students/template', [SchoolStudentController::class, 'template'])->name('school.students.template');
        Route::post('/school/students/import', [SchoolStudentController::class, 'import'])->name('school.students.import');
        Route::get('/school/students/{student}/presence', [SchoolStudentController::class, 'presence'])->middleware('throttle:30,1')->name('school.students.presence');
        Route::patch('/school/students/{student}/approve', [SchoolStudentController::class, 'approve'])->name('school.students.approve');
        Route::patch('/school/students/{student}/login-access', [SchoolStudentController::class, 'updateLoginAccess'])->name('school.students.login-access.update');
    });

    Route::middleware('role:admin')->group(function () {
        Route::patch('/retake-requests/{retakeRequest}', [RetakeRequestController::class, 'review'])->name('retakes.review');
        Route::get('/admin/school-follow-up', [SchoolFollowUpController::class, 'index'])->name('admin.school-follow-up.index');
        Route::post('/admin/school-follow-up/sync', [SchoolFollowUpController::class, 'sync'])->middleware('throttle:1,1,aska-directory:')->name('admin.school-follow-up.sync');
        Route::post('/admin/school-subdistricts/{school}/sync', [SchoolSubdistrictController::class, 'sync'])->name('admin.school-subdistricts.sync');
        Route::get('/admin/school-subdistricts', [SchoolSubdistrictController::class, 'index'])->name('admin.school-subdistricts.index');
        Route::patch('/admin/school-subdistricts/{school}', [SchoolSubdistrictController::class, 'update'])->name('admin.school-subdistricts.update');
        Route::delete('/admin/assessments/{assessment}/attempts', AttemptDeletionController::class)
            ->name('admin.attempts.destroy');
        Route::patch('/schedules/quota-requests/{quotaRequest}', [ScheduleQuotaRequestController::class, 'review'])->name('schedules.quota.review');
        Route::patch('/schedules/capacity', [AssessmentScheduleController::class, 'updateCapacity'])->name('schedules.capacity.update');
        Route::patch('/schedules/special-days', [AssessmentScheduleController::class, 'updateSpecialDays'])->name('schedules.special-days.update');
        Route::patch('/schedules/session-duration', [AssessmentScheduleController::class, 'updateSessionDuration'])->name('schedules.duration.update');
        Route::patch('/schedules/availability-thresholds', [AssessmentScheduleController::class, 'updateAvailabilityThresholds'])->name('schedules.thresholds.update');
        Route::get('/admin/teacher-verifications', TeacherVerificationAnalyticsController::class)
            ->name('admin.teacher-verifications.index');
        Route::get('/admin/teacher-questions', TeacherQuestionAnalyticsController::class)
            ->name('admin.teacher-questions.index');
        Route::get('/admin/indonesian-bundles', [IndonesianBundleController::class, 'edit'])->name('admin.indonesian-bundles.edit');
        Route::patch('/admin/indonesian-bundles', [IndonesianBundleController::class, 'update'])->name('admin.indonesian-bundles.update');
        Route::get('/admin/ai-quotas', [AiQuotaController::class, 'edit'])->name('admin.ai-quotas.edit');
        Route::patch('/admin/ai-quotas', [AiQuotaController::class, 'update'])->name('admin.ai-quotas.update');
        Route::get('/admin/question-types', [QuestionTypeSettingController::class, 'edit'])->name('admin.question-types.edit');
        Route::patch('/admin/question-types', [QuestionTypeSettingController::class, 'update'])->name('admin.question-types.update');
        Route::get('/admin/verification-setting', [VerificationSettingController::class, 'edit'])->name('admin.verification-setting.edit');
        Route::patch('/admin/verification-setting', [VerificationSettingController::class, 'update'])->name('admin.verification-setting.update');
        Route::get('/admin/users', [AdminUserController::class, 'index'])->name('admin.users.index');
        Route::post('/admin/users', [AdminUserController::class, 'store'])->name('admin.users.store');
        Route::patch('/admin/users/{user}', [AdminUserController::class, 'update'])->name('admin.users.update');
        Route::patch('/admin/users/{user}/reset-password', [AdminUserController::class, 'resetPassword'])->name('admin.users.reset-password');
        Route::delete('/admin/users/{user}', [AdminUserController::class, 'destroy'])->name('admin.users.destroy');
        Route::patch('/admin/users/{user}/reject', [AdminUserController::class, 'reject'])->name('admin.users.reject');
        Route::patch('/admin/users/{user}/approve', [AdminUserController::class, 'approve'])->name('admin.users.approve');
        Route::patch('/admin/users/{user}/toggle-active', [AdminUserController::class, 'toggleActive'])->name('admin.users.toggle-active');
    });

    Route::middleware('role:student')->group(function () {
        Route::post('/assessments/{assessment}/packet-slot', [ExamPacketController::class, 'assessmentSlot'])->middleware('throttle:30,1')->name('exam-packets.assessment-slot');
        Route::post('/attempts/{attempt:public_id}/packet-slot', [ExamPacketController::class, 'attemptSlot'])->middleware('throttle:30,1')->name('exam-packets.attempt-slot');
        Route::delete('/student/packet-slots/{lease}', [ExamPacketController::class, 'release'])->whereUuid('lease')->name('exam-packets.release');
        Route::post('/student/presence', StudentPresenceController::class)->middleware('throttle:6,1')->name('student.presence');
        Route::get('/assessments/{assessment}/prepare', [AttemptController::class, 'prepare'])->name('attempts.prepare');
        Route::get('/chat', [StudentChatController::class, 'show'])->name('student-chat.show');
        Route::post('/chat/messages', [StudentChatController::class, 'store'])->middleware('throttle:20,1')->name('student-chat.messages.store');
        Route::post('/assessments/{assessment}/start', [AttemptController::class, 'start'])->name('attempts.start');
        Route::get('/attempts/{attempt:public_id}', [AttemptController::class, 'show'])->name('attempts.show');
        Route::put('/attempts/{attempt:public_id}/answers', [AttemptController::class, 'saveAnswers'])->middleware('throttle:120,1')->name('attempts.answers.batch');
        Route::put('/attempts/{attempt:public_id}/answers/{question}', [AttemptController::class, 'saveAnswer'])->middleware('throttle:120,1')->name('attempts.answers.update');
        Route::post('/attempts/{attempt:public_id}/events', [AttemptEventController::class, 'store'])->middleware('throttle:30,1')->name('attempts.events.store');
        Route::post('/attempts/{attempt:public_id}/submit', [AttemptController::class, 'submit'])->name('attempts.submit');
        Route::get('/attempts/{attempt:public_id}/grading-status', [AttemptController::class, 'gradingStatus'])->middleware('throttle:30,1,grading-status:')->name('attempts.grading-status');
        Route::get('/attempts/{attempt:public_id}/result', [AttemptController::class, 'result'])->middleware('throttle:30,1,result-summary:')->name('attempts.result');
        Route::get('/attempts/{attempt:public_id}/result/details', [AttemptController::class, 'resultDetails'])->middleware('throttle:10,1,result-details:')->name('attempts.result.details');
        Route::post('/attempts/{attempt:public_id}/practice-chat', [AttemptController::class, 'practiceChat'])->name('attempts.practice-chat');
    });

    Route::get('/chat-rooms/{room}/messages', [ChatMessageController::class, 'index'])
        ->middleware('throttle:120,1')
        ->name('chat.messages.index');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
