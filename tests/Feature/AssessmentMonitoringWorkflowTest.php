<?php

namespace Tests\Feature;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Jobs\GenerateAttemptSummary;
use App\Jobs\GenerateStudentChatReply;
use App\Jobs\GradeAttempt;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\AuditLog;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use App\Services\AI\AiManager;
use App\Services\AI\AiProvider;
use App\Services\AI\AiResponse;
use App\Services\QuestionSnapshotService;
use App\Services\StudentChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AssessmentMonitoringWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_exports_excel_for_own_school_with_text_identifiers_and_hidden_provisional_results(): void
    {
        [$operator, $student, , $otherStudent, $assessment, $question] = $this->scenario();
        $student->update(['name' => '=1+1']);
        $attempt = $this->attempt($assessment, $student, $question);
        $attempt->answers()->create([
            'question_id' => $question->id,
            'response' => ['option_ids' => [$question->options()->where('is_correct', true)->sole()->id]],
            'is_correct' => true,
        ]);
        $this->attempt($assessment, $otherStudent, $question);
        $response = $this->actingAs($operator)->get(route('monitoring.export', [
            'assessment_id' => $assessment->id, 'school_id' => $otherStudent->school_id,
        ]))->assertOk()->assertDownload("toa-monitoring-10000002-{$assessment->id}.xlsx")
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $file = tempnam(sys_get_temp_dir(), 'toa-monitoring-');
        try {
            file_put_contents($file, $response->streamedContent());
            $book = IOFactory::load($file);
            $sheet = $book->getActiveSheet();
            $this->assertSame('Sekolah Peserta', $sheet->getCell('B2')->getValue());
            $this->assertSame('10000002', $sheet->getCell('B3')->getValue());
            $this->assertSame(9, $sheet->getHighestDataRow());
            $this->assertSame('=1+1', $sheet->getCell('A9')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A9')->getDataType());
            $this->assertSame('0010000001', $sheet->getCell('B9')->getValue());
            $this->assertSame(1, $sheet->getCell('G9')->getValue());
            foreach (['I9', 'J9', 'K9', 'L9', 'M9'] as $cell) {
                $this->assertNull($sheet->getCell($cell)->getValue());
            }
            $this->assertSame('Terjawab', $sheet->getCell('N9')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }

    public function test_operator_export_hides_correctness_until_review_release_even_when_admin_populates_cache(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $assessment->update(['settings' => ['type' => Assessment::TYPE_TOGETHER, 'review_release_at' => now()->addHours(4)->toIso8601String()]]);
        $attempt = $this->attempt($assessment, $student, $question);
        $attempt->update(['status' => AttemptStatus::Submitted, 'score' => 1, 'max_score' => 1, 'submitted_at' => now()]);
        $attempt->answers()->create([
            'question_id' => $question->id,
            'response' => ['option_ids' => [$question->options()->where('is_correct', true)->sole()->id]],
            'is_correct' => true,
        ]);
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $this->actingAs($admin)->get(route('monitoring.index', ['assessment_id' => $assessment->id, 'school_id' => $operator->school_id]))->assertOk();
        foreach ([false, true] as $released) {
            if ($released) {
                $this->travel(5)->hours();
            }
            $response = $this->actingAs($operator)->get(route('monitoring.export', ['assessment_id' => $assessment->id]))->assertOk();
            $file = tempnam(sys_get_temp_dir(), 'toa-monitoring-');
            try {
                file_put_contents($file, $response->streamedContent());
                $book = IOFactory::load($file);
                $sheet = $book->getActiveSheet();
                $this->assertSame($released ? 'Benar' : 'Terjawab', $sheet->getCell('N9')->getValue());
                $this->assertSame($released ? 1 : null, $sheet->getCell('I9')->getValue());
                $this->assertSame(100, $sheet->getCell('M9')->getValue());
                $book->disconnectWorksheets();
            } finally {
                unlink($file);
            }
        }
    }

    public function test_monitoring_export_rejects_unavailable_packages_and_unauthorized_roles(): void
    {
        [$operator, $student, , $otherStudent, $assessment, $question] = $this->scenario();
        $this->attempt($assessment, $otherStudent, $question);
        $this->actingAs($operator)->get(route('monitoring.export', ['assessment_id' => $assessment->id]))->assertNotFound();
        $this->get(route('monitoring.export'))->assertRedirect()->assertSessionHasErrors('assessment_id');
        $this->actingAs($student)->get(route('monitoring.export', ['assessment_id' => $assessment->id]))->assertForbidden();
        $teacher = $this->user($operator->school, 'Guru Ekspor', 'guru-ekspor@example.com', UserRole::Teacher);
        $this->actingAs($teacher)->get(route('monitoring.export', ['assessment_id' => $assessment->id]))->assertForbidden();
    }

    public function test_school_average_uses_only_final_results_at_the_operators_school(): void
    {
        [$operator, $student, $pending, $otherStudent, $assessment, $question] = $this->scenario();
        $finished = $this->attempt($assessment, $student, $question);
        $finished->update(['status' => AttemptStatus::Submitted, 'score' => 8, 'max_score' => 29]);
        $processing = $this->attempt($assessment, $pending, $question);
        $processing->update(['status' => AttemptStatus::Processing, 'score' => 10, 'max_score' => 10]);
        $other = $this->attempt($assessment, $otherStudent, $question);
        $other->update(['status' => AttemptStatus::Submitted, 'score' => 10, 'max_score' => 10]);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.school_average_count', 1)
            ->where('monitor.school_average_percentage', 27.59));
        $finished->update(['status' => AttemptStatus::Processing]);
        $this->travel(121)->seconds();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.school_average_count', 0)
            ->where('monitor.school_average_percentage', null));
    }

    public function test_monitoring_achievement_is_only_available_after_grading_finishes(): void
    {
        [$operator, $student, $pending, , $assessment, $question] = $this->scenario();
        $finished = $this->attempt($assessment, $student, $question);
        $finished->update(['status' => AttemptStatus::Submitted, 'score' => 8, 'max_score' => 29, 'submitted_at' => now()]);
        $processing = $this->attempt($assessment, $pending, $question);
        $processing->update(['status' => AttemptStatus::Processing, 'score' => 9, 'max_score' => 10]);
        $this->actingAs($operator)->get(route('monitoring.index', ['assessment_id' => $assessment->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('monitor.rows.0.achievement_percentage', 28)
                ->where('monitor.rows.0.score', 8)->where('monitor.rows.0.max_score', 29)
                ->where('monitor.rows.0.achievement_is_final', true)
                ->where('monitor.rows.1.achievement_percentage', null)
                ->where('monitor.rows.1.score', null)->where('monitor.rows.1.max_score', null)
                ->where('monitor.rows.1.achievement_is_final', false));
        $finished->update(['score' => 0, 'max_score' => 0]);
        $this->travel(121)->seconds();
        $this->get(route('monitoring.index', ['assessment_id' => $assessment->id]))
            ->assertInertia(fn (Assert $page) => $page->where('monitor.rows.0.achievement_percentage', 0));
    }

    public function test_operator_sees_live_answer_matrix_only_for_students_at_their_school(): void
    {
        [$operator, $studentCorrect, $studentIncorrect, $otherStudent, $assessment, $question] = $this->scenario();
        $correctOption = $question->options()->where('is_correct', true)->firstOrFail();
        $incorrectOption = $question->options()->where('is_correct', false)->firstOrFail();

        $correctAttempt = $this->attempt($assessment, $studentCorrect, $question);
        $incorrectAttempt = $this->attempt($assessment, $studentIncorrect, $question);
        $this->attempt($assessment, $otherStudent, $question);

        $this->actingAs($studentCorrect)->putJson(
            route('attempts.answers.update', [$correctAttempt->public_id, $question]),
            ['option_ids' => [$correctOption->id]],
        )->assertOk()->assertJsonMissing(['is_correct']);

        $this->actingAs($studentIncorrect)->putJson(
            route('attempts.answers.update', [$incorrectAttempt->public_id, $question]),
            ['option_ids' => [$incorrectOption->id]],
        )->assertOk()->assertJsonMissing(['is_correct']);

        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $correctAttempt->id,
            'question_id' => $question->id,
            'is_correct' => true,
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $incorrectAttempt->id,
            'question_id' => $question->id,
            'is_correct' => false,
        ]);

        $this->actingAs($operator)
            ->get(route('monitoring.index', ['assessment_id' => $assessment->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Monitoring/Index')
                ->where('selectedAssessmentId', $assessment->id)
                ->where('monitor.participant_count', 2)
                ->where('monitor.in_progress_count', 2)
                ->has('monitor.rows', 2)
                ->where('monitor.rows.0.student.name', 'Siswa Benar')
                ->where('monitor.rows.0.achievement_percentage', null)
                ->where('monitor.rows.0.correct_count', null)
                ->where('monitor.rows.0.cells.0.status', 'answered')
                ->where('monitor.rows.1.student.name', 'Siswa Salah')
                ->where('monitor.rows.1.cells.0.status', 'answered'));
    }

    public function test_operator_cannot_infer_correct_answers_from_provisional_achievement(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        $answerUrl = route('attempts.answers.update', [$attempt->public_id, $question]);
        foreach ([true, false] as $correct) {
            $option = $question->options()->where('is_correct', $correct)->sole();
            $this->actingAs($student)->putJson($answerUrl, ['option_ids' => [$option->id]])->assertOk();
            $this->travel(121)->seconds();
            $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
                ->where('monitor.rows.0.achievement_percentage', null)
                ->where('monitor.rows.0.score', null)->where('monitor.rows.0.max_score', null)
                ->where('monitor.rows.0.correct_count', null)->where('monitor.rows.0.incorrect_count', null)
                ->where('monitor.rows.0.answered_count', 1)->where('monitor.rows.0.cells.0.status', 'answered'));
        }
    }

    public function test_operator_correctness_follows_current_review_release_even_with_admin_cached_data(): void
    {
        config(['assessment.monitoring_analysis_enabled' => true]);
        [$operator, $student, $pending, , $assessment, $question] = $this->scenario();
        $this->freezeTime();
        $assessment->update([
            'starts_at' => now()->subDay(), 'ends_at' => now()->subHour(),
            'settings' => ['type' => Assessment::TYPE_TOGETHER, 'review_release_at' => now()->addSeconds(30)->toIso8601String()],
        ]);
        $finished = $this->attempt($assessment, $student, $question);
        $finished->update(['started_at' => now()->subHours(4), 'status' => AttemptStatus::Submitted,
            'score' => 1, 'max_score' => 1, 'submitted_at' => now()]);
        $option = $question->options()->where('is_correct', true)->sole();
        $finished->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => [$option->id]], 'is_correct' => true]);
        $blank = $question->replicate();
        $blank->save();
        $finished->questions()->attach($blank->id, ['position' => 2, 'points' => 1]);
        $active = $this->attempt($assessment, $pending, $question);
        $active->update(['started_at' => now()->subHours(4)]);
        $active->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => [$option->id]], 'is_correct' => true]);
        $admin = User::findOrFail($assessment->created_by);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id, 'school_id' => $operator->school_id]);
        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.rows.0.cells.0.status', 'correct')
            ->where('monitor.rows.1.score', 1));
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.correctness_released', false)
            ->where('monitor.rows.0.correct_count', null)->where('monitor.rows.0.incorrect_count', null)
            ->where('monitor.rows.0.cells.0.status', 'answered')->where('monitor.rows.0.cells.1.status', 'unanswered')
            ->where('monitor.rows.0.achievement_percentage', 100)->where('monitor.rows.0.score', 1)
            ->where('monitor.rows.1.score', null)->where('aiAnalysis', null));
        $this->post(route('monitoring.ai-analysis.store', $assessment))->assertForbidden();
        $this->assertDatabaseCount('ai_generations', 0);
        $this->travel(31)->seconds();
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'Monitoring/Index', 'X-Inertia-Partial-Data' => 'monitor,aiAnalysis'];
        $this->get($url, $headers)->assertOk()
            ->assertJsonPath('props.monitor.correctness_released', true)
            ->assertJsonPath('props.monitor.rows.0.cells.0.status', 'correct')
            ->assertJsonPath('props.monitor.rows.0.cells.1.status', 'incorrect')
            ->assertJsonPath('props.monitor.rows.0.correct_count', 1)
            ->assertJsonPath('props.monitor.rows.1.cells.0.status', 'answered')
            ->assertJsonPath('props.monitor.rows.1.score', null);
        $assessment->update(['settings' => [...$assessment->settings, 'review_release_at' => now()->addHour()->toIso8601String()]]);
        $this->get($url, $headers)->assertOk()
            ->assertJsonPath('props.monitor.correctness_released', false)
            ->assertJsonPath('props.monitor.rows.0.cells.0.status', 'answered')
            ->assertJsonPath('props.monitor.rows.0.correct_count', null)
            ->assertJsonPath('props.aiAnalysis', null);
    }

    public function test_difficult_question_preview_uses_the_exam_snapshot_without_answer_keys(): void
    {
        config(['assessment.monitoring_analysis_enabled' => true]);
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $question->update(['stimulus' => 'Stimulus saat ujian.', 'prompt' => 'Pertanyaan saat ujian.']);
        $snapshot = app(QuestionSnapshotService::class)->build($question);
        $attempt = $this->attempt($assessment, $student, $question);
        $attempt->questions()->updateExistingPivot($question->id, ['snapshot' => $snapshot]);
        $attempt->update(['status' => AttemptStatus::Submitted]);
        $question->update(['stimulus' => 'Stimulus di bank diubah.', 'prompt' => 'Pertanyaan di bank diubah.']);
        $this->actingAs($operator)->get(route('monitoring.index', ['assessment_id' => $assessment->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('aiAnalysis.difficult_questions.0.preview.prompt', 'Pertanyaan saat ujian.')
                ->where('aiAnalysis.difficult_questions.0.preview.stimulus', 'Stimulus saat ujian.')
                ->has('aiAnalysis.difficult_questions.0.preview.options', 2)
                ->missing('aiAnalysis.difficult_questions.0.preview.options.0.is_correct')
                ->missing('aiAnalysis.difficult_questions.0.preview.correct_option_ids'));
    }

    public function test_monitoring_is_not_available_to_teacher_or_student(): void
    {
        [$operator, $student] = $this->scenario();
        $teacher = $this->user($operator->school, 'Guru Sekolah', 'guru-monitor@example.com', UserRole::Teacher);

        $this->actingAs($teacher)->get(route('monitoring.index'))->assertForbidden();
        $this->actingAs($student)->get(route('monitoring.index'))->assertForbidden();
    }

    public function test_admin_can_monitor_students_across_selected_schools(): void
    {
        [$operator, $studentCorrect, $studentIncorrect, $otherStudent, $assessment, $question] = $this->scenario();
        $this->attempt($assessment, $studentCorrect, $question);
        $this->attempt($assessment, $studentIncorrect, $question);
        $this->attempt($assessment, $otherStudent, $question);
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Global Monitoring',
            'email' => 'admin-global-monitoring@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('monitoring.index', [
                'school_id' => $operator->school_id,
                'assessment_id' => $assessment->id,
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canChooseSchool', true)
                ->where('selectedSchoolId', $operator->school_id)
                ->where('selectedSchool.npsn', '10000002')
                ->has('schools', 3)
                ->where('monitor.participant_count', 2)
                ->has('monitor.rows', 2));

        $this->actingAs($admin)
            ->get(route('monitoring.index', [
                'school_id' => $otherStudent->school_id,
                'assessment_id' => $assessment->id,
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedSchoolId', $otherStudent->school_id)
                ->where('monitor.participant_count', 1)
                ->where('monitor.rows.0.student.name', 'Siswa Sekolah Lain'));

        $this->actingAs($admin)
            ->get(route('monitoring.index', ['school_id' => 999999]))
            ->assertNotFound();
    }

    public function test_admin_can_delete_selected_results_and_related_data_without_affecting_other_participants(): void
    {
        [, $student, $secondStudent, $otherStudent, $assessment, $question] = $this->scenario();
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $attempt = $this->attempt($assessment, $student, $question);
        $second = $this->attempt($assessment, $secondStudent, $question);
        $other = $this->attempt($assessment, $otherStudent, $question);
        $unselectedStudent = User::factory()->create(['school_id' => $student->school_id, 'role' => UserRole::Student]);
        $unselected = $this->attempt($assessment, $unselectedStudent, $question);
        $attempt->update(['status' => AttemptStatus::Submitted, 'score' => 1, 'max_score' => 1]);
        $attempt->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => []]]);
        $attempt->competencyResults()->create(['competency_id' => $question->competency_id, 'correct_count' => 1, 'question_count' => 1, 'percentage' => 100]);
        $attempt->recommendations()->create(['question_id' => $question->id, 'competency_id' => $question->competency_id, 'position' => 1, 'reason' => 'Latihan']);
        $attempt->events()->create(['event_type' => 'tab_hidden', 'occurred_at' => now()]);
        $generation = AiGeneration::create([
            'school_id' => $student->school_id, 'requested_by' => $student->id,
            'attempt_id' => $attempt->id, 'type' => AiGenerationType::AttemptSummary,
            'status' => AiGenerationStatus::Pending, 'provider' => 'fake', 'model' => 'fake',
            'input_hash' => str_repeat('a', 64), 'request_payload' => [],
        ]);
        $message = app(StudentChatService::class)->postAttemptSummary($attempt);
        $unrelated = $message->room->messages()->create(['sender_type' => 'student', 'content' => 'Pesan umum']);

        $this->actingAs($admin)->delete(route('admin.attempts.destroy', $assessment), [
            'school_id' => $student->school_id, 'attempt_ids' => [$attempt->id, $second->id], 'confirmation' => 'HAPUS',
        ])->assertRedirect(route('monitoring.index', ['school_id' => $student->school_id, 'assessment_id' => $assessment->id]))
            ->assertSessionHas('success');

        foreach (['attempts', 'attempt_answers', 'competency_results', 'recommendations', 'attempt_events', 'attempt_question', 'ai_generations', 'chat_messages'] as $table) {
            $this->assertDatabaseMissing($table, [$table === 'attempts' ? 'id' : 'attempt_id' => $attempt->id]);
        }
        $this->assertDatabaseMissing('attempts', ['id' => $second->id]);
        $this->assertDatabaseHas('attempts', ['id' => $other->id]);
        $this->assertDatabaseHas('attempts', ['id' => $unselected->id]);
        $this->assertDatabaseHas('chat_messages', ['id' => $unrelated->id, 'content' => 'Pesan umum']);
        $this->assertDatabaseMissing('ai_generations', ['id' => $generation->id]);
        $this->assertDatabaseHas('users', ['id' => $student->id]);
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
        $this->assertDatabaseHas('questions', ['id' => $question->id]);
        $log = AuditLog::where('action', 'attempt.deleted')->where('auditable_id', $attempt->id)->firstOrFail();
        $this->assertEquals($student->school_id, $log->metadata['school_id']);
        $this->assertEquals($admin->id, $log->actor_id);
        $this->assertEquals($student->id, $log->metadata['user_id']);

        // Jobs queued before deletion must finish without recreating results.
        app()->call([new GenerateAttemptSummary($attempt->id), 'handle']);
        app()->call([new GradeAttempt($attempt->id), 'handle']);
        app()->call([new GenerateStudentChatReply($generation->id, $message->id), 'handle']);
        $this->assertDatabaseMissing('attempts', ['id' => $attempt->id]);
    }

    public function test_summary_running_during_deletion_does_not_recreate_chat_or_results(): void
    {
        [, $student, , , $assessment, $question] = $this->scenario();
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $attempt = $this->attempt($assessment, $student, $question);
        $provider = \Mockery::mock(AiProvider::class);
        $provider->shouldReceive('name')->andReturn('fake');
        $provider->shouldReceive('model')->andReturn('fake');
        $provider->shouldReceive('generateJson')->once()->andReturnUsing(function () use ($admin, $assessment, $student, $attempt) {
            $this->actingAs($admin)->delete(route('admin.attempts.destroy', $assessment), [
                'school_id' => $student->school_id, 'attempt_ids' => [$attempt->id], 'confirmation' => 'HAPUS',
            ])->assertSessionHasNoErrors();

            return new AiResponse(['summary' => 'Ringkasan hasil try out.']);
        });
        $manager = \Mockery::mock(AiManager::class);
        $manager->shouldReceive('provider')->once()->andReturn($provider);

        (new GenerateAttemptSummary($attempt->id))->handle($manager, app(StudentChatService::class));

        $this->assertDatabaseMissing('attempts', ['id' => $attempt->id]);
        $this->assertDatabaseMissing('chat_messages', ['attempt_id' => $attempt->id]);
        $this->assertDatabaseMissing('ai_generations', ['attempt_id' => $attempt->id]);
    }

    public function test_non_admin_roles_cannot_delete_results(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $teacher = User::factory()->create(['school_id' => $student->school_id, 'role' => UserRole::Teacher]);
        foreach ([$operator, $student, $teacher] as $user) {
            $this->actingAs($user)->delete(route('admin.attempts.destroy', $assessment), [
                'school_id' => $student->school_id, 'attempt_ids' => [$attempt->id], 'confirmation' => 'HAPUS',
            ])->assertForbidden();
        }
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id]);
    }

    public function test_deletion_rejects_mixed_school_or_package_ids_atomically(): void
    {
        [, $student, , $otherStudent, $assessment, $question] = $this->scenario();
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $attempt = $this->attempt($assessment, $student, $question);
        $other = $this->attempt($assessment, $otherStudent, $question);
        $otherAssessment = $assessment->replicate();
        $otherAssessment->save();
        $otherPackageAttempt = $this->attempt($otherAssessment, $student, $question);
        foreach ([$other->id, $otherPackageAttempt->id, 999999] as $invalidId) {
            $this->actingAs($admin)->delete(route('admin.attempts.destroy', $assessment), [
                'school_id' => $student->school_id, 'attempt_ids' => [$attempt->id, $invalidId], 'confirmation' => 'HAPUS',
            ])->assertSessionHasErrors('attempt_ids');
            $this->assertDatabaseHas('attempts', ['id' => $attempt->id]);
        }
        $this->assertDatabaseCount('attempts', 3);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'attempt.deleted']);
    }

    public function test_deletion_requires_explicit_confirmation_and_valid_selection(): void
    {
        [, $student, , , $assessment, $question] = $this->scenario();
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $attempt = $this->attempt($assessment, $student, $question);
        $payload = ['school_id' => $student->school_id, 'attempt_ids' => [$attempt->id], 'confirmation' => 'HAPUS'];
        foreach ([['confirmation' => ''], ['confirmation' => 'hapus'], ['attempt_ids' => []], ['attempt_ids' => [$attempt->id, $attempt->id]], ['school_id' => 999999]] as $invalid) {
            $this->actingAs($admin)->delete(route('admin.attempts.destroy', $assessment), array_replace($payload, $invalid))
                ->assertSessionHasErrors();
            $this->assertDatabaseHas('attempts', ['id' => $attempt->id]);
        }
    }

    public function test_monitoring_snapshot_is_reused_on_reload_and_partial_refresh_until_two_minutes_pass(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.rows.0.answered_count', 0)->where('monitor.refresh_after_seconds', 120));
        $attempt->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => [$question->options()->where('is_correct', true)->sole()->id]], 'is_correct' => true]);
        $this->travel(119)->seconds();
        DB::enableQueryLog();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.rows.0.answered_count', 0)->where('monitor.refresh_after_seconds', 1));
        $answerQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "attempt_answers"'));
        DB::disableQueryLog();
        $this->assertCount(0, $answerQueries);
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'Monitoring/Index', 'X-Inertia-Partial-Data' => 'monitor,aiAnalysis'];
        $this->withHeaders($headers)->get($url)->assertOk()->assertJsonPath('props.monitor.rows.0.answered_count', 0)
            ->assertJsonPath('props.monitor.refresh_after_seconds', 1);
        $this->travel(2)->seconds();
        $this->get($url)->assertOk()->assertJsonPath('props.monitor.rows.0.answered_count', 1)
            ->assertJsonPath('props.monitor.refresh_after_seconds', 120);
    }

    public function test_monitoring_reload_spam_is_rate_limited_on_the_server(): void
    {
        [$operator, , , , $assessment] = $this->scenario();
        $this->actingAs($operator);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        for ($i = 0; $i < 30; $i++) {
            $this->get($url)->assertOk();
        }
        $this->get($url)->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_monitoring_overview_reuses_counts_for_other_operators_and_refreshes_after_two_minutes(): void
    {
        [$operator, $student, $secondStudent, , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.attempts_count', 1)->where('assessments.0.in_progress_count', 1));
        $attempt->update(['status' => AttemptStatus::Submitted]);
        $this->attempt($assessment, $secondStudent, $question);
        $secondOperator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $operator->school_id]);
        DB::enableQueryLog();
        $this->actingAs($secondOperator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.attempts_count', 1)->where('assessments.0.in_progress_count', 1));
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertFalse($queries->contains(fn (array $query): bool => str_contains($query['query'], 'from "attempts"')
            || str_contains($query['query'], 'from "assessment_schedules"')));
        $this->travel(121)->seconds();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.attempts_count', 2)->where('assessments.0.in_progress_count', 1));
    }

    public function test_overview_chooses_the_current_session_when_the_clock_crosses_a_schedule_boundary(): void
    {
        [$operator, , , , $first] = $this->scenario();
        $this->travelTo(now()->startOfMinute());
        $second = $first->replicate();
        $second->title = 'Paket TOA sesi berikutnya';
        $second->save();
        foreach ([$first, $second] as $index => $assessment) {
            $assessment->schedules()->create(['school_npsn' => $operator->school->npsn, 'scheduled_date' => now()->toDateString(),
                'session_number' => $index + 1, 'student_count' => 30, 'created_by' => $operator->id,
                'starts_at' => $index ? now()->addMinute() : now()->subMinute(),
                'ends_at' => $index ? now()->addHour() : now()->addMinute()]);
        }
        $this->actingAs($operator)->get(route('monitoring.index'))->assertInertia(fn (Assert $page) => $page
            ->where('selectedAssessmentId', $first->id));
        $cachedAt = Cache::get("monitoring:overview:v1:{$operator->school_id}")['checked_at'];
        $this->travel(61)->seconds();
        $this->get(route('monitoring.index'))->assertInertia(fn (Assert $page) => $page->where('selectedAssessmentId', $second->id));
        $this->assertSame($cachedAt, Cache::get("monitoring:overview:v1:{$operator->school_id}")['checked_at']);
    }

    public function test_deleting_attempts_invalidates_the_cached_overview_immediately(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $url = route('monitoring.index', ['assessment_id' => $assessment->id, 'school_id' => $operator->school_id]);
        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page->where('assessments.0.attempts_count', 1));
        $this->delete(route('admin.attempts.destroy', $assessment), ['school_id' => $operator->school_id,
            'attempt_ids' => [$attempt->id], 'confirmation' => 'HAPUS'])->assertSessionHasNoErrors();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('assessments', 0)->where('monitor', null));
    }

    private function scenario(): array
    {
        $ownerSchool = School::create(['name' => 'Sekolah Pembuat', 'npsn' => '10000001']);
        $targetSchool = School::create(['name' => 'Sekolah Peserta', 'npsn' => '10000002']);
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '10000003']);
        $owner = $this->user($ownerSchool, 'Admin Pembuat', 'admin-monitor@example.com', UserRole::Admin);
        $operator = $this->user($targetSchool, 'Operator Sekolah', 'operator-monitor@example.com', UserRole::Operator);
        $studentCorrect = $this->user($targetSchool, 'Siswa Benar', 'benar-monitor@example.com', UserRole::Student, '0010000001');
        $studentIncorrect = $this->user($targetSchool, 'Siswa Salah', 'salah-monitor@example.com', UserRole::Student, '0010000002');
        $otherStudent = $this->user($otherSchool, 'Siswa Sekolah Lain', 'lain-monitor@example.com', UserRole::Student, '0010000003');
        $competency = Competency::create([
            'school_id' => $ownerSchool->id,
            'code' => 'TKA5-MONITOR',
            'domain' => 'Literasi',
            'name' => 'Monitoring pemahaman',
            'grade_level' => 6,
        ]);
        $question = Question::create([
            'school_id' => $ownerSchool->id,
            'author_id' => $owner->id,
            'competency_id' => $competency->id,
            'type' => QuestionType::SingleChoice,
            'status' => QuestionStatus::Published,
            'title' => 'Soal monitoring',
            'prompt' => 'Pilih jawaban yang benar.',
            'difficulty' => 1,
            'grade_level' => 6,
        ]);
        $question->options()->createMany([
            ['label' => 'A', 'content' => 'Benar', 'is_correct' => true, 'position' => 1],
            ['label' => 'B', 'content' => 'Salah', 'is_correct' => false, 'position' => 2],
        ]);
        $assessment = Assessment::create([
            'school_id' => $ownerSchool->id,
            'created_by' => $owner->id,
            'title' => 'Try Out Adaptif Serentak',
            'grade_level' => 6,
            'duration_minutes' => 150,
            'status' => AssessmentStatus::Published,
            'settings' => ['shuffle_questions' => true],
        ]);

        return [$operator, $studentCorrect, $studentIncorrect, $otherStudent, $assessment, $question];
    }

    private function attempt(Assessment $assessment, User $student, Question $question): Attempt
    {
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(),
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'status' => AttemptStatus::InProgress,
            'started_at' => now(),
        ]);
        $attempt->questions()->attach($question->id, [
            'position' => 1,
            'points' => 1,
        ]);

        return $attempt;
    }

    private function user(
        School $school,
        string $name,
        string $email,
        UserRole $role,
        ?string $nisn = null,
    ): User {
        return User::create([
            'school_id' => $school->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'student_identifier' => $nisn,
            'grade_level' => $role === UserRole::Student ? 6 : null,
            'email_verified_at' => now(),
        ]);
    }
}
