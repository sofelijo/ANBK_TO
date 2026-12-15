<?php

namespace Tests\Feature;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateAttemptSummary;
use App\Jobs\GradeAttempt;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttemptSubmissionService;
use App\Services\GradingWaitEstimate;
use App\Services\StimulusFontNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttemptWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_together_review_is_withheld_server_side_until_package_end_or_later_release(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $question->update(['explanation' => 'Pembahasan rahasia sampai paket selesai.']);
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $this->post(route('attempts.submit', $attempt->public_id));
        $end = now()->addHours(2);
        $assessment->update(['settings' => ['type' => 'together'], 'ends_at' => $end]);
        $url = route('attempts.result.details', $attempt->public_id);
        $this->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', true)
                ->where('questionReviews', [])->where('attempt.recommendations', [])->missing('attempt.answers')
                ->where('attempt.started_at', $attempt->fresh()->started_at->toIso8601String())
                ->where('attempt.submitted_at', $attempt->fresh()->submitted_at->toIso8601String())
                ->where('attempt.duration_seconds', $attempt->fresh()->duration_seconds)
                ->where('attempt.assessment.duration_minutes', $assessment->duration_minutes))
            ->assertDontSee('correct_option_ids')->assertDontSee('Pembahasan rahasia');
        $this->post(route('attempts.practice-chat', $attempt->public_id))->assertForbidden();
        $this->travelTo($end->copy()->subSecond());
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', true));
        $this->travelTo($end);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', false)->has('questionReviews', 2));
        $custom = $end->copy()->addHour();
        $assessment->update(['settings' => ['type' => 'together', 'review_release_at' => $custom->toIso8601String()]]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', true));
        $this->travelTo($custom);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', false)
            ->where('questionReviews.0.explanation', 'Pembahasan rahasia sampai paket selesai.'));
        $later = $custom->copy()->addHour();
        AssessmentSchedule::create([
            'assessment_id' => $assessment->id, 'school_npsn' => $student->school->npsn,
            'scheduled_date' => $custom->format('Y-m-d'), 'session_number' => 1, 'student_count' => 1,
            'starts_at' => $custom, 'ends_at' => $later, 'created_by' => $assessment->created_by,
        ]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', false)
            ->where('reviewRelease.release_at', $custom->toIso8601String()));
    }

    public function test_together_review_waits_for_full_participant_duration_beyond_package_end(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $this->post(route('attempts.submit', $attempt->public_id));
        $end = now()->addMinutes(10);
        $assessment->update(['settings' => ['type' => 'together'], 'ends_at' => $end, 'duration_minutes' => 120]);
        $deadline = $attempt->started_at->copy()->addMinutes(120);
        $url = route('attempts.result.details', $attempt->public_id);

        $this->travelTo($end);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', true)
            ->where('reviewRelease.release_at', $deadline->toIso8601String())
            ->has('questionReviews', 0))->assertDontSee('correct_option_ids');
        $assessment->update(['settings' => ['type' => 'together', 'review_release_at' => $end->toIso8601String()]]);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', false)->where('reviewRelease.release_at', $end->toIso8601String())
            ->has('questionReviews', 2));
        $assessment->update(['settings' => ['type' => 'together']]);
        $this->travelTo($deadline->copy()->subSecond());
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('reviewRelease.locked', true));
        $this->travelTo($deadline);
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', false)->has('questionReviews', 2));
    }

    public function test_together_review_without_a_closing_date_remains_locked_and_regular_review_is_immediate(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $this->post(route('attempts.submit', $attempt->public_id));
        $assessment->update(['settings' => ['type' => 'together']]);
        $this->get(route('attempts.result.details', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', true)->where('reviewRelease.release_at', null)->has('questionReviews', 0));
        $assessment->update(['settings' => ['type' => 'regular'], 'ends_at' => now()->addDay()]);
        $this->get(route('attempts.result.details', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', false)->has('questionReviews', 2));
    }

    public function test_review_release_can_be_saved_in_wib_before_package_end(): void
    {
        [, , , , , $teacher] = $this->scenario();
        $data = [
            'title' => 'Paket dengan jadwal pembahasan', 'grade_level' => 6, 'duration_minutes' => 45,
            'assessment_type' => 'together', 'selection_mode' => 'automatic', 'question_count' => 2,
            'starts_at' => '2026-08-09', 'ends_at' => '2026-08-10',
            'shuffle_questions' => true, 'shuffle_options' => true, 'show_navigation' => true, 'require_all_answers' => false,
            'review_release_at' => '2026-08-09T18:00',
        ];
        $this->actingAs($teacher)->post(route('assessments.store'), $data)
            ->assertSessionHasNoErrors()->assertRedirect();
        $created = Assessment::where('title', $data['title'])->sole();
        $this->assertSame('2026-08-09T18:00:00+07:00', $created->settings['review_release_at']);
        $this->get(route('assessments.edit', $created))->assertInertia(fn (Assert $page) => $page
            ->where('assessment.review_release_at', '2026-08-09T18:00'));
        $this->assertTrue($created->reviewReleaseAt()->eq(CarbonImmutable::parse('2026-08-09T18:00')));
        $this->travelTo(CarbonImmutable::parse('2026-08-09T17:59:59'));
        $this->assertFalse($created->reviewIsReleased());
        $this->travelTo(CarbonImmutable::parse('2026-08-09T18:00'));
        $this->assertTrue($created->reviewIsReleased());
        $this->assertNull($created->scheduleUnavailableReason(
            CarbonImmutable::parse('2026-08-09 17:00'), CarbonImmutable::parse('2026-08-09 19:00'),
        ));
    }

    public function test_review_preserves_stimulus_shuffled_order_response_and_original_key(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $question->update(['stimulus' => 'Stimulus saat ujian.']);
        $assessment->update(['settings' => ['shuffle_questions' => true, 'shuffle_options' => true]]);
        $correct = $question->options()->where('is_correct', true)->sole();
        $wrong = $question->options()->where('is_correct', false)->sole();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $shown = json_decode(json_encode($this->get(route('attempts.show', $attempt->public_id))
            ->viewData('page')['props']['attempt']['questions']), true);
        $this->putJson(route('attempts.answers.update', [$attempt->public_id, $question]), ['option_ids' => [$wrong->id]])->assertOk();
        $question->update(['stimulus' => 'Stimulus diubah setelah ujian.']);
        $wrong->update(['is_correct' => true, 'content' => 'Isi bank berubah']);
        $correct->update(['is_correct' => false]);
        $this->post(route('attempts.submit', $attempt->public_id))->assertRedirect();
        $review = json_decode(json_encode($this->get(route('attempts.result.details', $attempt->public_id))
            ->viewData('page')['props']['questionReviews']), true);
        $this->assertSame(array_column($shown, 'id'), array_column($review, 'id'));
        foreach ($shown as $index => $entry) {
            $this->assertSame($entry['options'], $review[$index]['options']);
        }
        $row = collect($review)->firstWhere('id', $question->id);
        $this->assertSame('Stimulus saat ujian.', $row['stimulus']);
        $this->assertSame([$wrong->id], $row['response']['option_ids']);
        $this->assertSame([$correct->id], $row['correct_option_ids']);
        $this->assertFalse($row['is_correct']);
    }

    public function test_grading_wait_estimate_requires_recent_completed_history(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $estimator = app(GradingWaitEstimate::class);
        $this->assertNull($estimator->seconds());
        foreach ([9, 15, 21] as $seconds) {
            $receipt = now()->subSeconds(30);
            $participant = User::factory()->create(['role' => UserRole::Student]);
            $attempt = Attempt::create([
                'public_id' => (string) Str::uuid(), 'user_id' => $participant->id,
                'assessment_id' => $assessment->id, 'status' => AttemptStatus::Submitted,
                'started_at' => $receipt->copy()->subMinutes(5), 'submitted_at' => $receipt,
                'grading_queued_at' => $receipt,
            ]);
            DB::table('competency_results')->insert([
                'attempt_id' => $attempt->id, 'competency_id' => $question->competency_id,
                'correct_count' => 1, 'question_count' => 1, 'percentage' => 100,
                'created_at' => $receipt->copy()->addSeconds($seconds), 'updated_at' => now(),
            ]);
        }
        Cache::forget(GradingWaitEstimate::CACHE_KEY);
        $this->assertSame(21, $estimator->seconds());
        $this->travel(2)->hours();
        Cache::forget(GradingWaitEstimate::CACHE_KEY);
        $this->assertNull($estimator->seconds());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-08-08 18:00'));
    }

    public function test_student_can_view_and_start_published_assessment_from_another_school(): void
    {
        [, $assessment] = $this->scenario();
        $this->assertNull($assessment->school_id);
        $otherSchool = School::create([
            'name' => 'Sekolah Lain',
            'npsn' => '10000002',
        ]);
        $otherStudent = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Siswa Sekolah Lain',
            'email' => 'siswa-lain@example.com',
            'password' => 'password',
            'role' => UserRole::Student,
            'student_identifier' => '0011111111',
            'grade_level' => 6,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($otherStudent)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Assessments/Index')
                ->where('assessments.0.id', $assessment->id));

        $this->actingAs($otherStudent)
            ->post(route('attempts.start', $assessment))
            ->assertRedirect();

        $this->assertDatabaseHas('attempts', [
            'assessment_id' => $assessment->id,
            'user_id' => $otherStudent->id,
            'status' => AttemptStatus::InProgress->value,
        ]);
    }

    public function test_teacher_can_manage_global_assessment_created_from_another_school(): void
    {
        [, $assessment] = $this->scenario();
        $otherSchool = School::create(['name' => 'Sekolah Guru Lain', 'npsn' => '10000012']);
        $otherTeacher = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Guru Sekolah Lain',
            'email' => 'guru-sekolah-lain@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
        ]);
        $globalCandidate = $assessment->questions()->first()->replicate();
        $globalCandidate->story_generation_id = null;
        $globalCandidate->title = 'Soal Global Lintas Sekolah';
        $globalCandidate->status = QuestionStatus::Published;
        $globalCandidate->save();

        $this->actingAs($otherTeacher)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessments.0.id', $assessment->id)
                ->where('assessments.0.can_manage', true));

        $this->actingAs($otherTeacher)
            ->get(route('assessments.show', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.id', $assessment->id)
                ->where('canManage', true)
                ->where('canPreview', true)
                ->where('availableBankQuestions', fn ($questions): bool => $questions
                    ->contains('id', $globalCandidate->id)));

        $this->actingAs($otherTeacher)
            ->post(route('assessments.questions.attach', $assessment), [
                'question_id' => $globalCandidate->id,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('assessment_question', [
            'assessment_id' => $assessment->id,
            'question_id' => $globalCandidate->id,
        ]);

        $this->actingAs($otherTeacher)
            ->get(route('assessments.preview', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Show')
                ->where('preview', true));

        $this->actingAs($otherTeacher)
            ->get(route('assessments.edit', $assessment))
            ->assertOk();

        $emptyAssessment = Assessment::create([
            'school_id' => $assessment->school_id,
            'created_by' => $assessment->created_by,
            'title' => 'Paket Publik Kosong',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);

        $this->actingAs($otherTeacher)
            ->get(route('assessments.show', $emptyAssessment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.id', $emptyAssessment->id)
                ->where('canManage', true)
                ->where('canPreview', false));

        $this->actingAs($otherTeacher)
            ->get(route('assessments.preview', $emptyAssessment))
            ->assertStatus(409);
    }

    public function test_assessment_list_can_be_filtered_by_single_subject_or_mixed_subjects(): void
    {
        [$student, $indonesianAssessment, $indonesianQuestion, $secondIndonesianQuestion, $mathematicsQuestion, $teacher] = $this->scenario();
        $indonesian = Subject::create(['school_id' => $teacher->school_id, 'code' => 'BIND', 'name' => 'Bahasa Indonesia']);
        $mathematics = Subject::create(['school_id' => $teacher->school_id, 'code' => 'MAT', 'name' => 'Matematika']);
        Subject::create(['school_id' => null, 'code' => 'MAT-MATRIX', 'name' => 'Matematika']);
        $indonesianQuestion->competency()->update(['subject_id' => $indonesian->id]);
        $indonesianAssessment->questions()->detach($secondIndonesianQuestion->id);
        $mathematicsQuestion->competency()->update(['subject_id' => $mathematics->id]);

        $mathematicsAssessment = Assessment::create([
            'school_id' => $teacher->school_id,
            'subject_id' => $mathematics->id,
            'created_by' => $teacher->id,
            'title' => 'Try Out Matematika',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $mathematicsAssessment->questions()->attach($mathematicsQuestion->id, ['position' => 1, 'points' => 1]);
        $mixedAssessment = Assessment::create([
            'school_id' => $teacher->school_id,
            'created_by' => $teacher->id,
            'title' => 'Try Out Campuran',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $mixedAssessment->questions()->attach([
            $indonesianQuestion->id => ['position' => 1, 'points' => 1],
            $mathematicsQuestion->id => ['position' => 2, 'points' => 1],
        ]);
        $otherSchool = School::create(['name' => 'Sekolah Pengguna Lain', 'npsn' => '90000009']);
        $otherSchoolStudent = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Siswa Sekolah Pengguna Lain',
            'email' => 'student-global-subject@example.com',
            'password' => 'password',
            'role' => UserRole::Student,
            'grade_level' => 6,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($student)
            ->get(route('assessments.index', ['subject' => $indonesian->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $indonesianAssessment->id)
                ->where('assessments.0.subject_label', 'Bahasa Indonesia'));
        $this->actingAs($student)
            ->get(route('assessments.index', ['subject' => 'subject:matematika']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $mathematicsAssessment->id)
                ->has('subjects', 2)
                ->where('subjects.1.value', 'subject:matematika')
                ->where('subjects.1.code', 'MAT'));
        $this->actingAs($student)
            ->get(route('assessments.index', ['subject' => 'mixed']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $mixedAssessment->id)
                ->where('assessments.0.subject_label', 'Campuran'));
        $this->actingAs($otherSchoolStudent)
            ->get(route('assessments.index', ['subject' => 'subject:matematika']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $mathematicsAssessment->id)
                ->where('subjects', fn ($subjects): bool => $subjects
                    ->where('value', 'subject:matematika')
                    ->count() === 1));
    }

    public function test_assessment_list_can_be_filtered_by_regular_or_together_type(): void
    {
        [$student, $regularAssessment] = $this->scenario();
        $togetherAssessment = $regularAssessment->replicate();
        $togetherAssessment->title = 'Try Out Bersama';
        $togetherAssessment->settings = [
            'type' => Assessment::TYPE_TOGETHER,
            'type_label' => 'Try Out Bersama',
        ];
        $togetherAssessment->save();

        $this->actingAs($student)
            ->get(route('assessments.index', ['type' => 'regular']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $regularAssessment->id)
                ->where('filters.type', 'regular'));

        $this->actingAs($student)
            ->get(route('assessments.index', ['type' => 'together']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->where('assessments.0.id', $togetherAssessment->id)
                ->where('filters.type', 'together'));
    }

    public function test_batch_autosave_is_versioned_idempotent_and_rejects_late_old_writes(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $options = $question->options()->pluck('id');
        $entry = ['question_id' => $question->id, 'expected_version' => 0, 'response' => ['option_ids' => [$options[0]]]];
        $url = route('attempts.answers.batch', $attempt->public_id);
        $this->putJson($url, ['answers' => [$entry]])->assertOk()->assertJsonPath('versions.'.$question->id, 1);
        // A timeout followed by a replay must not increment the version twice.
        $this->putJson($url, ['answers' => [$entry]])->assertOk()->assertJsonPath('versions.'.$question->id, 1);
        $new = array_replace($entry, ['expected_version' => 1, 'response' => ['option_ids' => [$options[1]]]]);
        $this->putJson($url, ['answers' => [$new]])->assertOk()->assertJsonPath('versions.'.$question->id, 2);
        $this->putJson($url, ['answers' => [$entry]])->assertConflict()->assertJsonPath('code', 'conflict');
        $answer = $attempt->answers()->firstOrFail();
        $this->assertSame(2, $answer->version);
        $this->assertSame([$options[1]], $answer->response['option_ids']);
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('attempt.answer_versions.'.$question->id, 2));
    }

    public function test_batch_conflict_or_invalid_answer_does_not_partially_save_other_answers(): void
    {
        [$student, $assessment, $first, $second] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $url = route('attempts.answers.batch', $attempt->public_id);
        $one = ['question_id' => $first->id, 'expected_version' => 0, 'response' => ['option_ids' => [$first->options()->first()->id]]];
        $two = ['question_id' => $second->id, 'expected_version' => 0, 'response' => ['option_ids' => [999999]]];
        $this->putJson($url, ['answers' => [$one, $two]])->assertUnprocessable();
        $this->assertSame(0, $attempt->answers()->count());
        $two['response']['option_ids'] = [$second->options()->first()->id];
        $this->putJson($url, ['answers' => [$two]])->assertOk();
        $two['response']['option_ids'] = [$second->options()->get()->last()->id];
        $this->putJson($url, ['answers' => [$one, $two]])->assertConflict();
        $this->assertSame(1, $attempt->answers()->count());
        $this->assertDatabaseMissing('attempt_answers', ['attempt_id' => $attempt->id, 'question_id' => $first->id]);
    }

    public function test_queued_submission_locks_answers_preserves_receipt_and_grades_once(): void
    {
        Queue::fake([GradeAttempt::class, GenerateAttemptSummary::class]);
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $this->putJson(route('attempts.answers.batch', $attempt->public_id), ['answers' => [[
            'question_id' => $question->id, 'expected_version' => 0,
            'response' => ['option_ids' => [$question->options()->where('is_correct', true)->first()->id]],
        ]]])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-08-08 18:00:01.750000'));
        $this->post(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 1]])
            ->assertRedirect(route('attempts.result', $attempt->public_id));
        $attempt->refresh();
        $receivedAt = $attempt->submitted_at->toIso8601String();
        $this->assertSame(AttemptStatus::Processing, $attempt->status);
        $this->assertSame(1, $attempt->duration_seconds);
        Queue::assertPushed(GradeAttempt::class, fn ($job) => $job->queue === 'grading');
        $this->get(route('attempts.result.details', $attempt->public_id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Processing')->where('attempt.received_at', $receivedAt));
        $this->getJson(route('attempts.grading-status', $attempt->public_id))->assertOk()->assertJsonPath('status', 'processing');
        $this->putJson(route('attempts.answers.update', [$attempt->public_id, $question]), ['text' => 'Perubahan terlambat'])->assertStatus(409);
        $this->post(route('attempts.submit', $attempt->public_id))->assertRedirect();
        Queue::assertPushed(GradeAttempt::class, 1);
        $this->travelTo(now()->addMinutes(20));
        $job = new GradeAttempt($attempt->id);
        $job->handle(app(AttemptSubmissionService::class));
        $job->handle(app(AttemptSubmissionService::class));
        $attempt->refresh();
        $this->assertSame(AttemptStatus::Submitted, $attempt->status);
        $this->assertSame(1, $attempt->duration_seconds);
        $this->assertSame($receivedAt, $attempt->submitted_at->toIso8601String());
        $this->assertSame('1.00', $attempt->score);
        $this->assertSame(1, $attempt->answers()->where('question_id', $question->id)->first()->version);
        Queue::assertPushed(GenerateAttemptSummary::class, 1);
        $this->getJson(route('attempts.grading-status', $attempt->public_id))->assertJsonPath('status', 'submitted');
    }

    public function test_json_submit_returns_a_durable_receipt_without_a_result_redirect_and_is_safe_to_repeat(): void
    {
        Queue::fake([GradeAttempt::class, GenerateAttemptSummary::class]);
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $url = route('attempts.submit', $attempt->public_id);
        $first = $this->postJson($url, ['answer_versions' => []])->assertAccepted()
            ->assertJsonPath('accepted', true)->assertJsonPath('public_id', $attempt->public_id)
            ->assertJsonPath('status', 'processing')->assertJsonPath('result_url', route('attempts.result', $attempt->public_id));
        $this->assertFalse($first->headers->has('Location'));
        $receivedAt = $first->json('received_at');
        $this->assertNotNull($receivedAt);
        $this->travel(20)->seconds();
        $this->postJson($url, ['answer_versions' => []])->assertAccepted()->assertJsonPath('received_at', $receivedAt);
        Queue::assertPushed(GradeAttempt::class, 1);
        (new GradeAttempt($attempt->id))->handle(app(AttemptSubmissionService::class));
        $this->postJson($url, ['answer_versions' => []])->assertOk()
            ->assertJsonPath('status', 'submitted')->assertJsonPath('received_at', $receivedAt);
        Queue::assertPushed(GradeAttempt::class, 1);
    }

    public function test_json_submit_does_not_acknowledge_unconfirmed_answer_versions(): void
    {
        Queue::fake();
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $response = $this->postJson(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 1]]);
        $response->assertUnprocessable();
        $this->assertArrayHasKey('attempt', $response->json('errors'));
        $this->assertNull($response->json('accepted'));
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->submitted_at);
        Queue::assertNothingPushed();
    }

    public function test_json_submit_keeps_receipt_when_queue_delivery_fails(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        $this->postJson(route('attempts.submit', $attempt->public_id))->assertAccepted()
            ->assertJsonPath('accepted', true)->assertJsonPath('received_at', $attempt->fresh()->submitted_at?->toIso8601String());
        $this->assertSame(AttemptStatus::Processing, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->grading_queued_at);
    }

    public function test_durable_receipt_survives_unavailable_queue_and_scheduler_can_recover(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        $this->post(route('attempts.submit', $attempt->public_id))->assertRedirect();
        $this->assertSame(AttemptStatus::Processing, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->grading_queued_at);
        $this->assertNotNull($attempt->fresh()->submitted_at);
    }

    public function test_stalled_and_failed_grading_can_be_recovered_without_reopening_answers(): void
    {
        Queue::fake();
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $this->post(route('attempts.submit', $attempt->public_id))->assertRedirect();
        $this->travelTo(now()->addMinutes(6));
        $this->artisan('attempts:retry-grading')->assertSuccessful();
        $this->artisan('attempts:retry-grading')->assertSuccessful();
        Queue::assertPushed(GradeAttempt::class, 2);
        (new GradeAttempt($attempt->id))->failed(new \RuntimeException('Worker failed'));
        $this->getJson(route('attempts.grading-status', $attempt->public_id))->assertJsonPath('delayed', true);
        $this->travelTo(now()->addMinutes(6));
        $this->artisan('attempts:retry-grading')->assertSuccessful();
        Queue::assertPushed(GradeAttempt::class, 2);
        $this->artisan('attempts:retry-grading', ['--failed' => true])->assertSuccessful();
        Queue::assertPushed(GradeAttempt::class, 3);
        $this->assertNull($attempt->fresh()->grading_failed_at);
        $this->assertSame(AttemptStatus::Processing, $attempt->fresh()->status);
    }

    public function test_legacy_autosave_still_works_and_advances_version_for_new_clients(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $options = $question->options()->pluck('id');
        $this->putJson(route('attempts.answers.update', [$attempt->public_id, $question->id]), ['option_ids' => [$options[0]]])
            ->assertOk()->assertJsonPath('version', 1);
        $this->putJson(route('attempts.answers.batch', $attempt->public_id), ['answers' => [
            ['question_id' => $question->id, 'expected_version' => 0, 'response' => ['option_ids' => [$options[1]]]],
        ]])->assertConflict();
        $this->assertSame([$options[0]], $attempt->answers()->firstOrFail()->response['option_ids']);
    }

    public function test_batch_cannot_write_foreign_questions_or_another_students_attempt(): void
    {
        [$student, $assessment, $question, , $foreign] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $url = route('attempts.answers.batch', $attempt->public_id);
        $entry = ['question_id' => $foreign->id, 'expected_version' => 0, 'response' => []];
        $this->putJson($url, ['answers' => [$entry]])->assertNotFound();
        $other = User::factory()->create(['role' => UserRole::Student, 'is_active' => true, 'email_verified_at' => now()]);
        $entry['question_id'] = $question->id;
        $this->actingAs($other)->putJson($url, ['answers' => [$entry]])->assertNotFound();
        $this->assertSame(0, $attempt->answers()->count());
    }

    public function test_batch_respects_deadline_and_rejects_duplicate_question_ids(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $url = route('attempts.answers.batch', $attempt->public_id);
        $entry = ['question_id' => $question->id, 'expected_version' => 0, 'response' => ['text' => 'Jawaban']];
        $this->putJson($url, ['answers' => [$entry, $entry]])->assertUnprocessable();
        $attempt->update(['started_at' => now()->subMinutes(31)]);
        $this->putJson($url, ['answers' => [$entry]])->assertConflict()->assertJsonPath('code', 'closed');
        $this->assertSame(0, $attempt->answers()->count());
    }

    public function test_submit_rejects_unconfirmed_versions_and_saved_batch_can_submit_without_resending_answers(): void
    {
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $url = route('attempts.answers.batch', $attempt->public_id);
        $entry = ['question_id' => $question->id, 'expected_version' => 0, 'response' => ['option_ids' => [$question->options()->first()->id]]];
        $this->putJson($url, ['answers' => [$entry]])->assertOk();
        $this->post(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 0]])->assertSessionHasErrors('attempt');
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->post(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 1]])
            ->assertSessionHasNoErrors()->assertRedirect(route('attempts.result', $attempt->public_id));
        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
        $this->putJson($url, ['answers' => [$entry]])->assertConflict()->assertJsonPath('code', 'closed');
    }

    public function test_submitted_duration_is_stored_as_whole_seconds(): void
    {
        config()->set('ai.driver', 'fake');
        config()->set('queue.default', 'sync');
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-08 18:00:01.750000'));
        $this->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));
        $this->assertSame(1, DB::table('attempts')->where('id', $attempt->id)->value('duration_seconds'));
    }

    public function test_student_attempt_is_scored_and_receives_weakness_recommendation(): void
    {
        config()->set('ai.driver', 'fake');
        config()->set('queue.default', 'sync');
        [$student, $assessment, $informationQuestion, $inferenceQuestion, $inferencePractice] = $this->scenario();

        $this->actingAs($student)
            ->post(route('attempts.start', $assessment))
            ->assertRedirect();

        $attempt = Attempt::firstOrFail();
        $correctOption = $informationQuestion->options()->where('is_correct', true)->firstOrFail();
        $wrongOption = $inferenceQuestion->options()->where('is_correct', false)->firstOrFail();

        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $informationQuestion]),
            ['option_ids' => [$correctOption->id]],
        )->assertOk();

        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $inferenceQuestion]),
            ['option_ids' => [$wrongOption->id]],
        )->assertOk();

        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));

        $attempt->refresh();
        $this->assertSame(AttemptStatus::Submitted, $attempt->status);
        $this->assertSame('1.00', $attempt->score);
        $this->assertSame('2.00', $attempt->max_score);
        $this->assertGreaterThanOrEqual(0, $attempt->duration_seconds);
        $this->assertDatabaseHas('competency_results', [
            'attempt_id' => $attempt->id,
            'competency_id' => $inferenceQuestion->competency_id,
            'percentage' => 0,
        ]);
        $this->assertDatabaseHas('recommendations', [
            'attempt_id' => $attempt->id,
            'question_id' => $inferencePractice->id,
            'position' => 1,
        ]);
        $this->assertDatabaseHas('chat_rooms', ['student_id' => $student->id]);
        $this->assertDatabaseHas('chat_messages', [
            'attempt_id' => $attempt->id,
            'sender_type' => 'assistant',
            'type' => 'attempt_summary',
            'status' => 'completed',
        ]);

        $this->actingAs($student)
            ->post(route('attempts.practice-chat', $attempt->public_id))
            ->assertRedirect(route('student-chat.show'));

        $practiceRequest = $attempt->student->chatRoom->messages()
            ->where('source_key', "attempt-practice-request:{$attempt->id}")
            ->firstOrFail();
        $practiceReply = $attempt->student->chatRoom->messages()
            ->where('source_key', "attempt-practice-reply:{$attempt->id}")
            ->firstOrFail();

        $this->assertStringContainsString('Membuat inferensi', $practiceRequest->content);
        $this->assertStringContainsString($inferenceQuestion->prompt, $practiceRequest->content);
        $this->assertSame('completed', $practiceReply->status);
        $this->assertStringContainsString('Contoh soal', $practiceReply->content);

        $this->actingAs($student)
            ->post(route('attempts.practice-chat', $attempt->public_id))
            ->assertRedirect(route('student-chat.show'));
        $this->assertSame(1, $attempt->student->chatRoom->messages()
            ->where('source_key', "attempt-practice-request:{$attempt->id}")
            ->count());
    }

    public function test_attempt_integrity_event_is_recorded(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();

        $this->actingAs($student)
            ->postJson(route('attempts.events.store', $attempt->public_id), [
                'event_type' => 'tab_hidden',
                'payload' => ['question_id' => 1],
            ])
            ->assertCreated();

        $this->assertDatabaseHas('attempt_events', [
            'attempt_id' => $attempt->id,
            'event_type' => 'tab_hidden',
        ]);
    }

    public function test_attempt_uses_frozen_question_snapshot_for_display_and_scoring(): void
    {
        config()->set('queue.default', 'sync');
        [$student, $assessment, $informationQuestion] = $this->scenario();
        $informationQuestion->update(['explanation' => 'Jawaban benar dipilih berdasarkan informasi pada soal.']);
        $originalCorrect = $informationQuestion->options()->where('is_correct', true)->firstOrFail();
        $originalWrong = $informationQuestion->options()->where('is_correct', false)->firstOrFail();

        $this->actingAs($student)
            ->post(route('attempts.start', $assessment))
            ->assertRedirect();

        $snapshot = json_decode(
            $assessment->questions()->whereKey($informationQuestion->id)->firstOrFail()->pivot->snapshot,
            true,
        );
        $this->assertSame('Pilih jawaban yang tepat.', $snapshot['prompt']);
        $this->assertTrue(collect($snapshot['options'])->firstWhere('id', $originalCorrect->id)['is_correct']);

        $informationQuestion->update(['prompt' => 'Pertanyaan hidup sudah berubah.']);
        $originalCorrect->update(['content' => 'Sekarang dianggap salah', 'is_correct' => false]);
        $originalWrong->update(['content' => 'Sekarang dianggap benar', 'is_correct' => true]);
        $attempt = Attempt::firstOrFail();

        $this->actingAs($student)
            ->get(route('attempts.show', $attempt->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('attempt.remaining_seconds', fn ($value) => is_int($value))
                ->where('attempt.questions.0.prompt', 'Pilih jawaban yang tepat.')
                ->where('attempt.questions.0.options.0.content', 'Jawaban benar')
                ->missing('attempt.questions.0.title'));

        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $informationQuestion]),
            ['option_ids' => [$originalCorrect->id]],
        )->assertOk();
        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));

        $this->actingAs($student)
            ->get(route('attempts.result.details', $attempt->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Result')
                ->where('questionReviews.0.prompt', 'Pilih jawaban yang tepat.')
                ->where('questionReviews.0.explanation', 'Jawaban benar dipilih berdasarkan informasi pada soal.')
                ->where('questionReviews.0.is_correct', true));

        $this->assertTrue($attempt->answers()->where('question_id', $informationQuestion->id)->firstOrFail()->is_correct);
    }

    public function test_matching_answer_is_autosaved_and_scored_without_exposing_answer_key(): void
    {
        config()->set('ai.driver', 'fake');
        config()->set('queue.default', 'sync');
        [$student, $assessment, $informationQuestion, , , $teacher] = $this->scenario();
        $matchingQuestion = Question::create([
            'school_id' => $teacher->school_id,
            'author_id' => $teacher->id,
            'competency_id' => $informationQuestion->competency_id,
            'type' => 'matching',
            'status' => QuestionStatus::Published,
            'title' => 'Menjodohkan tokoh',
            'prompt' => 'Pasangkan deskripsi dengan tokoh.',
            'difficulty' => 2,
            'grade_level' => 6,
            'metadata' => [
                'matching_pairs' => [
                    ['left_id' => '00000000-0000-4000-8000-000000000001', 'left' => 'Deskripsi satu', 'right_id' => '10000000-0000-4000-8000-000000000001', 'right' => 'Tokoh A'],
                    ['left_id' => '00000000-0000-4000-8000-000000000002', 'left' => 'Deskripsi dua', 'right_id' => '10000000-0000-4000-8000-000000000002', 'right' => 'Tokoh B'],
                    ['left_id' => '00000000-0000-4000-8000-000000000003', 'left' => 'Deskripsi tiga', 'right_id' => '10000000-0000-4000-8000-000000000003', 'right' => 'Tokoh C'],
                ],
                'matching_distractors' => [
                    ['id' => '20000000-0000-4000-8000-000000000001', 'content' => 'Bukan tokoh'],
                ],
            ],
        ]);
        $assessment->questions()->sync([
            $matchingQuestion->id => ['position' => 1, 'points' => 1],
        ]);
        $assessment->update(['settings' => ['require_all_answers' => true]]);

        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();

        $this->actingAs($student)
            ->get(route('attempts.show', $attempt->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('attempt.questions.0.type', 'matching')
                ->has('attempt.questions.0.matching.left_items', 3)
                ->has('attempt.questions.0.matching.right_items', 4)
                ->missing('attempt.questions.0.matching.answer_key'));

        $matches = [
            '00000000-0000-4000-8000-000000000001' => '10000000-0000-4000-8000-000000000001',
            '00000000-0000-4000-8000-000000000002' => '10000000-0000-4000-8000-000000000002',
            '00000000-0000-4000-8000-000000000003' => '10000000-0000-4000-8000-000000000003',
        ];
        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matchingQuestion]),
            ['matches' => [
                '00000000-0000-4000-8000-000000000001' => 'right-id-tidak-valid',
            ]],
        )->assertRedirect()->assertSessionHasErrors('matches');
        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matchingQuestion]),
            ['matches' => array_slice($matches, 0, 2, true)],
        )->assertOk();
        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertSessionHasErrors('attempt');

        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matchingQuestion]),
            ['matches' => $matches],
        )->assertOk();
        $this->assertSame($matches, $attempt->answers()->firstOrFail()->response['matches']);

        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));

        $attempt->refresh();
        $this->assertSame('1.00', $attempt->score);
        $this->assertSame('1.00', $attempt->max_score);
        $this->assertTrue($attempt->answers()->firstOrFail()->is_correct);
    }

    public function test_category_matrix_answer_is_autosaved_and_scored_without_exposing_answer_key(): void
    {
        config()->set('ai.driver', 'fake');
        config()->set('queue.default', 'sync');
        [$student, $assessment, $informationQuestion, , , $teacher] = $this->scenario();
        $matrixQuestion = Question::create([
            'school_id' => $teacher->school_id,
            'author_id' => $teacher->id,
            'competency_id' => $informationQuestion->competency_id,
            'type' => 'category_matrix',
            'status' => QuestionStatus::Published,
            'title' => 'Kebutuhan gambar pendukung',
            'stimulus' => 'Baca setiap pernyataan dengan teliti.',
            'prompt' => 'Pilih kategori untuk setiap pernyataan.',
            'difficulty' => 2,
            'grade_level' => 6,
            'metadata' => [
                'stimulus_text_style' => [
                    'font_family' => 'serif',
                    'font_size' => 'lg',
                    'text_align' => 'justify',
                    'line_spacing' => 'loose',
                ],
                'matrix_columns' => [
                    ['id' => '30000000-0000-4000-8000-000000000001', 'label' => 'Perlu'],
                    ['id' => '30000000-0000-4000-8000-000000000002', 'label' => 'Tidak Perlu'],
                ],
                'matrix_rows' => [
                    [
                        'id' => '40000000-0000-4000-8000-000000000001',
                        'statement' => 'Gambar makanan dari rempah.',
                        'correct_column_id' => '30000000-0000-4000-8000-000000000001',
                    ],
                    [
                        'id' => '40000000-0000-4000-8000-000000000002',
                        'statement' => 'Gambar penyakit akibat rempah.',
                        'correct_column_id' => '30000000-0000-4000-8000-000000000002',
                    ],
                ],
            ],
        ]);
        $assessment->questions()->sync([
            $matrixQuestion->id => ['position' => 1, 'points' => 1],
        ]);
        $assessment->update(['settings' => ['require_all_answers' => true]]);

        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();

        $this->actingAs($student)
            ->get(route('attempts.show', $attempt->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('attempt.questions.0.type', 'category_matrix')
                ->where('attempt.questions.0.stimulus_text_style.font_family', 'serif')
                ->where('attempt.questions.0.stimulus_text_style.font_size', 'lg')
                ->where('attempt.questions.0.stimulus_text_style.text_align', 'justify')
                ->where('attempt.questions.0.stimulus_text_style.line_spacing', 'loose')
                ->has('attempt.questions.0.matrix.columns', 2)
                ->has('attempt.questions.0.matrix.rows', 2)
                ->missing('attempt.questions.0.matrix.answer_key')
                ->missing('attempt.questions.0.matrix.rows.0.correct_column_id'));

        $answers = [
            '40000000-0000-4000-8000-000000000001' => '30000000-0000-4000-8000-000000000001',
            '40000000-0000-4000-8000-000000000002' => '30000000-0000-4000-8000-000000000002',
        ];
        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matrixQuestion]),
            ['matrix_answers' => [
                '40000000-0000-4000-8000-000000000001' => 'column-id-tidak-valid',
            ]],
        )->assertRedirect()->assertSessionHasErrors('matrix_answers');
        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matrixQuestion]),
            ['matrix_answers' => array_slice($answers, 0, 1, true)],
        )->assertOk();
        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertSessionHasErrors('attempt');

        $this->actingAs($student)->putJson(
            route('attempts.answers.update', [$attempt->public_id, $matrixQuestion]),
            ['matrix_answers' => $answers],
        )->assertOk();
        $this->assertSame($answers, $attempt->answers()->firstOrFail()->response['matrix_answers']);

        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));

        $attempt->refresh();
        $this->assertSame('1.00', $attempt->score);
        $this->assertSame('1.00', $attempt->max_score);
        $this->assertTrue($attempt->answers()->firstOrFail()->is_correct);
    }

    public function test_expired_attempt_is_submitted_on_open(): void
    {
        config()->set('queue.default', 'sync');
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();
        $attempt->update(['started_at' => now()->subMinutes(31)]);

        $this->actingAs($student)
            ->get(route('attempts.show', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));

        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
    }

    public function test_teacher_can_create_a_together_automatic_assessment_with_exact_settings(): void
    {
        [, , , , , $teacher] = $this->scenario();

        $this->actingAs($teacher)
            ->post(route('assessments.store'), [
                'title' => 'Seleksi Literasi Sekolah',
                'description' => 'Paket custom untuk seleksi internal.',
                'grade_level' => 6,
                'duration_minutes' => 45,
                'assessment_type' => 'together',
                'selection_mode' => 'automatic',
                'question_count' => 2,
                'starts_at' => now()->addDay()->format('Y-m-d H:i:s'),
                'ends_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'shuffle_questions' => true,
                'shuffle_options' => true,
                'show_navigation' => false,
                'require_all_answers' => true,
            ])
            ->assertRedirect(route('assessments.index'));

        $assessment = Assessment::query()->where('title', 'Seleksi Literasi Sekolah')->firstOrFail();
        $this->assertNull($assessment->school_id);
        $this->assertCount(2, $assessment->questions);
        $this->assertSame(45, $assessment->duration_minutes);
        $this->assertSame('Try Out Bersama', $assessment->settings['type_label']);
        $this->assertSame('automatic', $assessment->settings['selection_mode']);
        $this->assertTrue($assessment->settings['shuffle_questions']);
        $this->assertTrue($assessment->settings['shuffle_options']);
        $this->assertFalse($assessment->settings['show_navigation']);
        $this->assertTrue($assessment->settings['require_all_answers']);
    }

    public function test_automatic_assessment_prioritizes_questions_least_shown_to_the_school(): void
    {
        [$student, $existingAssessment, , , $neverShownQuestion, $teacher] = $this->scenario();

        $this->actingAs($student)
            ->post(route('attempts.start', $existingAssessment))
            ->assertRedirect();

        $this->actingAs($teacher)
            ->post(route('assessments.store'), [
                'title' => 'Paket Minim Pengulangan',
                'grade_level' => 6,
                'duration_minutes' => 30,
                'assessment_type' => 'regular',
                'selection_mode' => 'automatic',
                'question_count' => 1,
                'shuffle_questions' => false,
                'shuffle_options' => false,
                'show_navigation' => true,
                'require_all_answers' => false,
            ])
            ->assertRedirect(route('assessments.index'));

        $assessment = Assessment::query()->where('title', 'Paket Minim Pengulangan')->firstOrFail();
        $this->assertSame([$neverShownQuestion->id], $assessment->questions->pluck('id')->all());
    }

    public function test_each_student_receives_questions_based_on_their_own_usage_history(): void
    {
        [$firstStudent, $existingAssessment, $informationQuestion, $inferenceQuestion, $neverShownQuestion, $teacher] = $this->scenario();

        $this->actingAs($firstStudent)
            ->post(route('attempts.start', $existingAssessment))
            ->assertRedirect();

        $this->actingAs($teacher)->post(route('assessments.store'), [
            'title' => 'Paket Personal Siswa',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'assessment_type' => 'regular',
            'selection_mode' => 'automatic',
            'question_count' => 1,
            'shuffle_questions' => false,
            'shuffle_options' => false,
            'show_navigation' => true,
            'require_all_answers' => false,
        ]);
        $personalAssessment = Assessment::query()->where('title', 'Paket Personal Siswa')->firstOrFail();
        $personalAssessment->update(['status' => AssessmentStatus::Published]);

        $secondStudent = User::create([
            'school_id' => $firstStudent->school_id,
            'name' => 'Murid Kedua',
            'email' => 'murid-kedua@example.com',
            'password' => 'password',
            'role' => UserRole::Student,
            'grade_level' => 6,
            'email_verified_at' => now(),
        ]);
        $secondStudentHistory = Assessment::create([
            'school_id' => $teacher->school_id,
            'created_by' => $teacher->id,
            'title' => 'Riwayat Murid Kedua',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $secondStudentHistory->questions()->attach([
            $neverShownQuestion->id => ['position' => 1, 'points' => 1],
        ]);
        $this->actingAs($secondStudent)
            ->post(route('attempts.start', $secondStudentHistory))
            ->assertRedirect();

        $this->actingAs($firstStudent)
            ->post(route('attempts.start', $personalAssessment))
            ->assertRedirect();
        $this->actingAs($secondStudent)
            ->post(route('attempts.start', $personalAssessment))
            ->assertRedirect();

        $firstQuestionIds = Attempt::query()
            ->where('assessment_id', $personalAssessment->id)
            ->where('user_id', $firstStudent->id)
            ->firstOrFail()
            ->questions()
            ->pluck('questions.id')
            ->all();
        $secondQuestionIds = Attempt::query()
            ->where('assessment_id', $personalAssessment->id)
            ->where('user_id', $secondStudent->id)
            ->firstOrFail()
            ->questions()
            ->pluck('questions.id')
            ->all();

        $this->assertSame([$neverShownQuestion->id], $firstQuestionIds);
        $this->assertNotContains($neverShownQuestion->id, $secondQuestionIds);
        $this->assertContains($secondQuestionIds[0], [$informationQuestion->id, $inferenceQuestion->id]);
        $this->assertNotSame($firstQuestionIds, $secondQuestionIds);
    }

    public function test_teacher_can_create_assessment_from_exact_blueprint_composition(): void
    {
        [, , $informationQuestion, $inferenceQuestion, $inferencePractice, $teacher] = $this->scenario();

        $this->actingAs($teacher)
            ->post(route('assessments.store'), [
                'title' => 'Blueprint Literasi',
                'description' => 'Komposisi kompetensi terstruktur.',
                'grade_level' => 6,
                'duration_minutes' => 45,
                'assessment_type' => 'regular',
                'selection_mode' => 'blueprint',
                'question_count' => 3,
                'blueprint_rows' => [
                    [
                        'competency_id' => $informationQuestion->competency_id,
                        'type' => 'single_choice',
                        'difficulty' => 1,
                        'count' => 1,
                    ],
                    [
                        'competency_id' => $inferenceQuestion->competency_id,
                        'type' => 'single_choice',
                        'difficulty' => 1,
                        'count' => 2,
                    ],
                ],
                'shuffle_questions' => true,
                'shuffle_options' => true,
                'show_navigation' => true,
                'require_all_answers' => false,
            ])
            ->assertRedirect(route('assessments.index'));

        $assessment = Assessment::query()->where('title', 'Blueprint Literasi')->firstOrFail();
        $this->assertSame('blueprint', $assessment->settings['selection_mode']);
        $this->assertSame(3, $assessment->settings['question_count']);
        $this->assertCount(2, $assessment->settings['blueprint_rows']);
        $this->assertEqualsCanonicalizing(
            [$informationQuestion->id, $inferenceQuestion->id, $inferencePractice->id],
            $assessment->questions->pluck('id')->all(),
        );
    }

    public function test_teacher_can_create_assessment_with_question_count_per_competency(): void
    {
        [, , $informationQuestion, $inferenceQuestion, $inferencePractice, $teacher] = $this->scenario();

        $this->actingAs($teacher)
            ->post(route('assessments.store'), [
                'title' => 'Komposisi Kompetensi Literasi',
                'description' => 'Kuota sederhana per kompetensi.',
                'grade_level' => 6,
                'duration_minutes' => 45,
                'assessment_type' => 'regular',
                'selection_mode' => 'competency',
                'question_count' => 3,
                'competency_rows' => [
                    [
                        'competency_id' => $informationQuestion->competency_id,
                        'count' => 1,
                    ],
                    [
                        'competency_id' => $inferenceQuestion->competency_id,
                        'count' => 2,
                    ],
                ],
                'shuffle_questions' => true,
                'shuffle_options' => true,
                'show_navigation' => true,
                'require_all_answers' => false,
            ])
            ->assertRedirect(route('assessments.index'));

        $assessment = Assessment::query()->where('title', 'Komposisi Kompetensi Literasi')->firstOrFail();
        $this->assertSame('competency', $assessment->settings['selection_mode']);
        $this->assertCount(2, $assessment->settings['competency_rows']);
        $this->assertEqualsCanonicalizing(
            [$informationQuestion->id, $inferenceQuestion->id, $inferencePractice->id],
            $assessment->questions->pluck('id')->all(),
        );
    }

    public function test_manual_assessment_requires_the_selected_question_count_to_match(): void
    {
        [, , $informationQuestion, , , $teacher] = $this->scenario();

        $this->actingAs($teacher)
            ->post(route('assessments.store'), [
                'title' => 'Paket manual',
                'grade_level' => 6,
                'duration_minutes' => 30,
                'assessment_type' => 'regular',
                'selection_mode' => 'manual',
                'question_count' => 2,
                'question_ids' => [$informationQuestion->id],
                'shuffle_questions' => false,
                'shuffle_options' => false,
                'show_navigation' => true,
                'require_all_answers' => false,
            ])
            ->assertSessionHasErrors('question_ids');
    }

    public function test_required_answers_prevent_early_submission_but_not_timeout_submission(): void
    {
        config()->set('queue.default', 'sync');
        [$student, $assessment] = $this->scenario();
        $assessment->update(['settings' => ['require_all_answers' => true]]);
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::firstOrFail();

        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertSessionHasErrors('attempt');
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);

        $attempt->update(['started_at' => now()->subMinutes(31)]);
        $this->actingAs($student)
            ->post(route('attempts.submit', $attempt->public_id))
            ->assertRedirect(route('attempts.result', $attempt->public_id));
        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
    }

    public function test_teacher_can_edit_an_assessment_before_any_attempt_exists(): void
    {
        [$student, $assessment, $informationQuestion, , , $teacher] = $this->scenario();

        $this->actingAs($teacher)
            ->get(route('assessments.edit', $assessment))
            ->assertOk();

        $this->actingAs($teacher)
            ->put(route('assessments.update', $assessment), [
                'title' => 'Diagnostik Literasi Diperbarui',
                'description' => 'Petunjuk baru.',
                'grade_level' => 6,
                'duration_minutes' => 75,
                'assessment_type' => 'regular',
                'selection_mode' => 'manual',
                'question_count' => 1,
                'question_ids' => [$informationQuestion->id],
                'starts_at' => null,
                'ends_at' => null,
                'shuffle_questions' => true,
                'shuffle_options' => false,
                'show_navigation' => true,
                'require_all_answers' => false,
            ])
            ->assertRedirect(route('assessments.index'));

        $assessment->refresh();
        $this->assertSame('Diagnostik Literasi Diperbarui', $assessment->title);
        $this->assertSame(75, $assessment->duration_minutes);
        $this->assertSame(AssessmentStatus::Draft, $assessment->status);
        $this->assertSame('Try Out Reguler', $assessment->settings['type_label']);
        $this->assertCount(1, $assessment->questions);
        $this->assertSame('Paket try out sedang diperbarui', $student->notifications()->firstOrFail()->data['title']);
    }

    public function test_teacher_can_edit_assessment_even_after_student_starts_it(): void
    {
        [$student, $assessment, , , , $teacher] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));

        $this->actingAs($teacher)
            ->get(route('assessments.edit', $assessment))
            ->assertOk();
    }

    public function test_teacher_can_preview_student_assessment_view_without_creating_attempt(): void
    {
        [$student, $assessment, , , , $teacher] = $this->scenario();

        $this->assertDatabaseCount('attempts', 0);

        $this->actingAs($teacher)
            ->get(route('assessments.preview', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Show')
                ->where('preview', true)
                ->where('attempt.public_id', fn (string $id): bool => str_starts_with($id, "assessment-preview:{$teacher->id}:"))
                ->where('attempt.assessment.title', $assessment->title)
                ->where('attempt.remaining_seconds', 1800)
                ->has('attempt.questions', 2)
                ->where('attempt.questions.0.response', null));

        $this->assertDatabaseCount('attempts', 0);
        $this->actingAs($student)
            ->get(route('assessments.preview', $assessment))
            ->assertForbidden();
    }

    public function test_staff_can_try_a_draft_package_without_publishing_it_for_students(): void
    {
        [$student, $assessment, , , , $teacher] = $this->scenario();
        $assessment->update(['status' => AssessmentStatus::Draft]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        foreach ([$teacher, $admin] as $staff) {
            $this->actingAs($staff)->get(route('assessments.preview', $assessment))
                ->assertInertia(fn (Assert $page) => $page->component('Attempts/Show')
                    ->where('preview', true)->has('previewSubmitUrl')->has('previewSaveUrl')->has('attempt.questions', 2));
        }
        $this->assertSame(AssessmentStatus::Draft, $assessment->fresh()->status);
        $this->assertDatabaseCount('attempts', 0);
        $this->actingAs($student)->get(route('assessments.preview', $assessment))->assertForbidden();
        $this->post(route('attempts.start', $assessment))->assertNotFound();
    }

    public function test_staff_can_return_published_package_to_draft_and_republish_without_changing_questions(): void
    {
        [, $assessment, , , , $teacher] = $this->scenario();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        foreach ([$teacher, $admin] as $staff) {
            $this->actingAs($staff)->post(route('assessments.publish', $assessment))->assertRedirect();
            $this->get(route('assessments.edit', $assessment))->assertInertia(fn (Assert $page) => $page->where('assessment.status', 'published'));
            $snapshots = DB::table('assessment_question')->where('assessment_id', $assessment->id)->pluck('snapshot', 'question_id')->all();
            $this->from(route('assessments.index'))->post(route('assessments.unpublish', $assessment))
                ->assertRedirect(route('assessments.index'))->assertSessionHasNoErrors();
            $this->assertSame(AssessmentStatus::Draft, $assessment->fresh()->status);
            $this->assertSame($snapshots, DB::table('assessment_question')->where('assessment_id', $assessment->id)->pluck('snapshot', 'question_id')->all());
            $this->assertSame(2, $assessment->questions()->where('status', QuestionStatus::Published)->count());
            $this->post(route('assessments.unpublish', $assessment))->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'assessment.unpublished')->count());
        $this->post(route('assessments.publish', $assessment))->assertRedirect();
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
    }

    public function test_student_and_operator_cannot_unpublish_packages(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->post(route('assessments.unpublish', $assessment))->assertRedirect(route('login'));
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $student->school_id]);
        foreach ([$student, $operator] as $user) {
            $this->actingAs($user)->post(route('assessments.unpublish', $assessment))->assertForbidden();
        }
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
    }

    public static function previewQuestionTypes(): array
    {
        return array_map(fn (string $type): array => [$type], ['single_choice', 'multiple_choice', 'short_answer', 'matching', 'category_matrix']);
    }

    #[DataProvider('previewQuestionTypes')]
    public function test_staff_can_complete_trial_and_view_weighted_results_and_explanations_without_student_records(string $type): void
    {
        [, $assessment, $question, $second, , $teacher] = $this->scenario();
        $question->update(['type' => $type, 'explanation' => 'Pembahasan TOA', 'metadata' => [
            'accepted_answers' => ['Jawaban tepat'],
            'matching_pairs' => [['left_id' => 'l1', 'left' => 'Kiri', 'right_id' => 'r1', 'right' => 'Kanan']],
            'matrix_columns' => [['id' => 'true', 'label' => 'Benar']],
            'matrix_rows' => [['id' => 'row1', 'statement' => 'Pernyataan', 'correct_column_id' => 'true']],
        ]]);
        if ($type === 'multiple_choice') {
            $question->options()->create(['label' => 'C', 'content' => 'Jawaban benar kedua', 'is_correct' => true, 'position' => 3]);
        }
        $assessment->questions()->updateExistingPivot($question->id, ['points' => 3]);
        $assessment->questions()->updateExistingPivot($second->id, ['points' => 2]);
        $correctResponse = match ($type) {
            'short_answer' => ['text' => '  JAWABAN tepat  '],
            'matching' => ['matches' => ['l1' => 'r1']],
            'category_matrix' => ['matrix_answers' => ['row1' => 'true']],
            default => ['option_ids' => $question->options()->where('is_correct', true)->pluck('id')->all()],
        };
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        foreach ([$teacher, $admin] as $staff) {
            $start = $this->actingAs($staff)->get(route('assessments.preview', $assessment))->assertOk();
            $submitUrl = $start->viewData('page')['props']['previewSubmitUrl'];
            $saveUrl = $start->viewData('page')['props']['previewSaveUrl'];
            $publicId = $start->viewData('page')['props']['attempt']['public_id'];
            $this->putJson($saveUrl, ['answers' => [[
                'question_id' => $question->id, 'response' => $correctResponse, 'expected_version' => 0,
            ]]])->assertOk()->assertJsonPath("versions.{$question->id}", 1);
            $this->travel(5)->seconds();
            $restoredResponse = $type === 'short_answer' ? ['text' => trim($correctResponse['text'])] : $correctResponse;
            $this->get(route('assessments.preview', $assessment))->assertInertia(fn (Assert $page) => $page
                ->where('previewSaveUrl', $saveUrl)->where('previewSubmitUrl', $submitUrl)
                ->where('attempt.public_id', $publicId)->where('attempt.remaining_seconds', 1795)
                ->where('attempt.questions.0.response', $restoredResponse)
                ->where("attempt.answer_versions.{$question->id}", 1));
            $this->post($submitUrl, ['answers' => [['question_id' => $question->id, 'response' => $correctResponse]]])
                ->assertRedirect();
            $token = array_key_last(session('assessment_previews'));
            $resultUrl = route('assessments.preview.result', [$assessment, $token]);
            $this->get($resultUrl)->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Result')->where('preview', true)
                ->where('attempt.score', 3)->where('attempt.max_score', 5)
                ->where('questionReviews.0.is_correct', true)->where('questionReviews.1.is_correct', false)
                ->where('questionReviews.0.explanation', 'Pembahasan TOA')
                ->where('attempt.competency_results.0.percentage', 100)
                ->where('attempt.competency_results.1.percentage', 0));
            // Retrying submission cannot replace the completed result.
            $this->post($submitUrl, ['answers' => []])->assertRedirect($resultUrl);
            $this->get($resultUrl)->assertInertia(fn (Assert $page) => $page->where('attempt.score', 3));
        }
        foreach (['attempts', 'attempt_answers', 'competency_results', 'recommendations'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_trial_uses_original_snapshot_and_rejects_other_users_and_invalid_answers(): void
    {
        [$student, $assessment, $question, , , $teacher] = $this->scenario();
        $correct = $question->options()->where('is_correct', true)->firstOrFail();
        $question->update(['explanation' => 'Pembahasan saat mulai']);
        $start = $this->actingAs($teacher)->get(route('assessments.preview', $assessment));
        $submitUrl = $start->viewData('page')['props']['previewSubmitUrl'];
        $token = array_key_last(session('assessment_previews'));
        $resultUrl = route('assessments.preview.result', [$assessment, $token]);
        $this->get($resultUrl)->assertNotFound();
        $this->post($submitUrl, ['answers' => [['question_id' => 999999, 'response' => []]]])->assertUnprocessable();
        $this->post($submitUrl, ['answers' => [['question_id' => $question->id, 'response' => ['text' => []]]]])
            ->assertSessionHasErrors('answers.0.response.text');
        $this->actingAs($student)->post($submitUrl, ['answers' => []])->assertForbidden();
        $this->get($resultUrl)->assertForbidden();
        $otherTeacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($otherTeacher)->post($submitUrl, ['answers' => []])->assertNotFound();
        $this->get($resultUrl)->assertNotFound();
        $question->update(['explanation' => 'Pembahasan diubah']);
        $correct->update(['is_correct' => false]);
        $this->actingAs($teacher)->post($submitUrl, ['answers' => [['question_id' => $question->id, 'response' => ['option_ids' => [$correct->id]]]]])
            ->assertRedirect($resultUrl);
        $this->get($resultUrl)->assertInertia(fn (Assert $page) => $page
            ->where('attempt.score', 1)->where('questionReviews.0.explanation', 'Pembahasan saat mulai'));
        $this->get(route('assessments.preview', $assessment));
        $newToken = array_key_last(session('assessment_previews'));
        $this->assertNotSame($token, $newToken);
        $this->get(route('assessments.preview.result', [$assessment, $newToken]))->assertNotFound();
        $this->travel(2)->days();
        $this->get($resultUrl)->assertNotFound();
    }

    public function test_trial_autosave_retries_are_idempotent_conflicts_preserve_answers_and_restart_is_explicit(): void
    {
        [$student, $assessment, $question, , , $teacher] = $this->scenario();
        $start = $this->actingAs($teacher)->get(route('assessments.preview', $assessment));
        $saveUrl = $start->viewData('page')['props']['previewSaveUrl'];
        $submitUrl = $start->viewData('page')['props']['previewSubmitUrl'];
        $answer = ['question_id' => $question->id, 'response' => ['option_ids' => [$question->options()->first()->id]], 'expected_version' => 0];
        $this->putJson($saveUrl, ['answers' => [$answer]])->assertOk()->assertJsonPath("versions.{$question->id}", 1);
        $this->putJson($saveUrl, ['answers' => [$answer]])->assertOk()->assertJsonPath("versions.{$question->id}", 1);
        $this->putJson($saveUrl, ['answers' => [[...$answer, 'response' => []]]])->assertConflict()->assertJsonPath('code', 'conflict');
        $this->putJson($saveUrl, ['answers' => [[...$answer, 'question_id' => 999999]]])->assertNotFound();
        $this->actingAs($student)->putJson($saveUrl, ['answers' => [$answer]])->assertForbidden();
        $otherTeacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($otherTeacher)->putJson($saveUrl, ['answers' => [$answer]])->assertNotFound();
        $question->update(['prompt' => 'Soal diubah setelah percobaan dimulai']);
        $this->travel(30)->minutes();
        $this->actingAs($teacher)->get(route('assessments.preview', $assessment))->assertInertia(fn (Assert $page) => $page
            ->where('previewSaveUrl', $saveUrl)->where('attempt.remaining_seconds', 0)
            ->where('attempt.questions.0.prompt', 'Pilih jawaban yang tepat.')
            ->where('attempt.questions.0.response', $answer['response']));
        $this->post($submitUrl, ['answers' => [['question_id' => $question->id, 'response' => $answer['response']]]])->assertRedirect();
        $this->putJson($saveUrl, ['answers' => [$answer]])->assertConflict()->assertJsonPath('code', 'closed');
        $restart = $this->get(route('assessments.preview', ['assessment' => $assessment, 'restart' => 1]))->assertOk();
        $this->assertNotSame($saveUrl, $restart->viewData('page')['props']['previewSaveUrl']);
        $restart->assertInertia(fn (Assert $page) => $page
            ->where('attempt.remaining_seconds', 1800)->where('attempt.questions.0.response', null)
            ->where('attempt.questions.0.prompt', 'Soal diubah setelah percobaan dimulai'));
        $this->assertDatabaseCount('attempts', 0);
    }

    #[DataProvider('previewQuestionTypes')]
    public function test_question_and_bundle_previews_use_the_same_payload_and_page_as_students(string $type): void
    {
        [$student, $assessment, $question, , , $teacher] = $this->scenario();
        $subject = Subject::create(['school_id' => $teacher->school_id, 'code' => 'BIND', 'name' => 'Bahasa Indonesia']);
        $question->competency()->update(['subject_id' => $subject->id]);
        $question->options()->createMany([
            ['label' => 'C', 'content' => 'Opsi ketiga', 'is_correct' => $type === 'multiple_choice', 'position' => 3],
            ['label' => 'D', 'content' => 'Opsi keempat', 'is_correct' => false, 'position' => 4],
        ]);
        $question->update(['type' => $type, 'stimulus' => 'Bacaan yang sama untuk siswa dan guru.', 'metadata' => [
            'stimulus_text_style' => ['font_size' => 18],
            'illustration' => ['disk' => 'public', 'path' => 'toa-preview.png', 'display_width' => 410, 'document_x' => 22, 'document_y' => 35],
            'secondary_illustration' => ['disk' => 'public', 'path' => 'toa-preview-secondary.png', 'display_width' => 210],
            'additional_illustrations' => [['disk' => 'public', 'path' => 'toa-preview-extra.png', 'display_width' => 180]],
            'option_illustrations' => [['disk' => 'public', 'path' => 'toa-preview-option.png', 'alt' => 'Gambar pilihan']],
            'matching_pairs' => [['left_id' => 'l1', 'left' => 'Pernyataan', 'right_id' => 'r1', 'right' => 'Pasangan']],
            'matching_distractors' => [['id' => 'r2', 'content' => 'Pengecoh']],
            'matrix_columns' => [['id' => 'true', 'label' => 'Benar'], ['id' => 'false', 'label' => 'Salah']],
            'matrix_rows' => [
                ['id' => 'row1', 'statement' => 'Pernyataan matriks', 'correct_column_id' => 'true', 'illustration' => ['disk' => 'public', 'path' => 'toa-preview-row.png']],
                ['id' => 'row2', 'statement' => 'Pernyataan kedua', 'correct_column_id' => 'false'],
                ['id' => 'row3', 'statement' => 'Pernyataan ketiga', 'correct_column_id' => 'true'],
            ],
            'accepted_answers' => ['Kunci rahasia'],
        ]]);
        $assessment->questions()->sync([$question->id => ['position' => 1, 'points' => 1]]);
        $assessment->update(['settings' => ['shuffle_questions' => false, 'shuffle_options' => false, 'show_navigation' => true]]);
        $generation = AiGeneration::create([
            'requested_by' => $teacher->id, 'school_id' => $teacher->school_id,
            'type' => AiGenerationType::StoryQuestions, 'status' => AiGenerationStatus::Completed,
            'provider' => 'manual', 'model' => 'manual', 'input_hash' => hash('sha256', 'toa-shared-preview'),
            'request_payload' => ['format' => 'story', 'submission_mode' => 'review'],
            'result_payload' => ['title' => 'Bundel TOA', 'question_ids' => [$question->id]],
        ]);
        $question->update(['story_generation_id' => $generation->id]);
        $previewResponse = $this->actingAs($teacher)->get(route('questions.show', ['question' => $question, 'student_preview' => 1]));
        $previewResponse->assertInertia(fn (Assert $page) => $page->component('Attempts/Show')->where('preview', true)->has('attempt.questions', 1));
        $expected = json_decode(json_encode($previewResponse->viewData('page')['props']['attempt']['questions'][0]), true);
        if ($type === 'category_matrix') {
            $this->assertSame(['1', '2', '3'], array_column($expected['matrix']['rows'], 'label'));
            $this->assertSame(['Benar', 'Salah'], array_column($expected['matrix']['columns'], 'label'));
        }

        if ($type === 'multiple_choice' || $type === 'single_choice') {
            $this->assertSame(
                $type === 'multiple_choice' ? ['1', '2', '3', '4'] : ['A', 'B', 'C', 'D'],
                array_column($expected['options'], 'label'),
            );
            $this->assertSame($type === 'multiple_choice', $expected['numbered_options']);
        }

        foreach (['full', '1'] as $previewMode) {
            $this->get(route('story-questions.show', ['generation' => $generation, 'preview' => $previewMode]))
                ->assertInertia(fn (Assert $page) => $page->component('Attempts/Show')->where('preview', true)
                    ->where('attempt.questions.0', function ($row) use ($expected): bool {
                        $this->assertSame($expected, $row->toArray());

                        return true;
                    }));
        }
        $this->get(route('story-questions.show', $generation))->assertInertia(fn (Assert $page) => $page
            ->where('studentPreviewAttempt.questions.0', function ($row) use ($expected): bool {
                $this->assertSame($expected, $row->toArray());

                return true;
            }));
        $encoded = json_encode($expected);
        $this->assertStringNotContainsString('is_correct', $encoded);
        $this->assertStringNotContainsString('correct_column_id', $encoded);
        $this->assertStringNotContainsString('Kunci rahasia', $encoded);
        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseCount('attempt_answers', 0);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Show')->where('attempt.questions.0', function ($row) use ($expected): bool {
                $this->assertSame($expected, $row->toArray());

                return true;
            }));
    }

    public function test_stimulus_font_normalization_preserves_answers_and_snapshots_and_is_idempotent(): void
    {
        [$student, $assessment, $question, $otherQuestion, , $teacher] = $this->scenario();
        $rich = '<!--toa-rich--><p style="font-family: Georgia, serif; font-size: 18px; text-align: justify"><strong>Bacaan Ω</strong></p>';
        $question->update(['stimulus' => $rich, 'metadata' => [
            'stimulus_text_style' => ['font_family' => 'serif', 'font_size' => 'lg', 'text_align' => 'justify'],
            'illustration' => ['disk' => 'public', 'path' => 'toa-font.png', 'document_x' => 14],
        ]]);
        $generation = AiGeneration::create([
            'requested_by' => $teacher->id, 'school_id' => $teacher->school_id, 'type' => AiGenerationType::StoryQuestions, 'status' => AiGenerationStatus::Completed,
            'provider' => 'manual', 'model' => 'manual', 'input_hash' => hash('sha256', 'toa-font-test'),
            'request_payload' => ['stimulus_text_style' => ['font_family' => 'serif'], 'draft_form' => ['stimulus_font_family' => 'mono', 'stimulus' => $rich]],
            'result_payload' => ['story' => $rich, 'question_ids' => [$question->id]],
        ]);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        DB::table('assessment_question')->where('question_id', $otherQuestion->id)->update(['snapshot' => 'null']);
        DB::table('attempt_question')->where('question_id', $otherQuestion->id)->update(['snapshot' => '[]']);
        $answer = $attempt->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => [$question->options->first()->id]], 'is_correct' => true, 'points_awarded' => 1]);
        $answerBefore = $answer->fresh()->getRawOriginal();
        $questionBefore = $question->getRawOriginal();
        $optionsBefore = $question->options->toArray();
        $snapshotBefore = json_decode(DB::table('attempt_question')->where('question_id', $question->id)->value('snapshot'), true);
        $this->artisan('questions:normalize-stimulus-fonts')->assertSuccessful();
        $this->assertSame($rich, $question->fresh()->stimulus);
        $this->assertSame('serif', data_get($question->fresh()->metadata, 'stimulus_text_style.font_family'));
        $this->artisan('questions:normalize-stimulus-fonts', ['--apply' => true])->assertSuccessful();
        $normalizer = app(StimulusFontNormalizer::class);
        $this->assertSame($normalizer->richText($rich), $question->fresh()->stimulus);
        $this->assertSame('sans', data_get($question->fresh()->metadata, 'stimulus_text_style.font_family'));
        $this->assertSame('lg', data_get($question->fresh()->metadata, 'stimulus_text_style.font_size'));
        $this->assertSame($questionBefore['updated_at'], $question->fresh()->getRawOriginal('updated_at'));
        $this->assertSame($optionsBefore, $question->fresh()->options->toArray());
        $this->assertSame($answerBefore, $answer->fresh()->getRawOriginal());
        foreach (['assessment_question', 'attempt_question'] as $table) {
            $snapshot = json_decode(DB::table($table)->where('question_id', $question->id)->value('snapshot'), true);
            $this->assertSame($normalizer->snapshot($snapshotBefore), $snapshot);
        }
        $this->assertSame('sans', data_get($generation->fresh()->request_payload, 'draft_form.stimulus_font_family'));
        $this->assertSame($normalizer->richText($rich), data_get($generation->fresh()->result_payload, 'story'));
        $this->artisan('questions:normalize-stimulus-fonts')->expectsOutputToContain('"questions":0,"ai_generations":0,"assessment_question":0,"attempt_question":0')->assertSuccessful();
        $this->assertSame('null', DB::table('assessment_question')->where('question_id', $otherQuestion->id)->value('snapshot'));
        $this->assertSame('[]', DB::table('attempt_question')->where('question_id', $otherQuestion->id)->value('snapshot'));
        $after = $question->fresh()->getRawOriginal();
        $this->artisan('questions:normalize-stimulus-fonts', ['--apply' => true])->assertSuccessful();
        $this->assertSame($after, $question->fresh()->getRawOriginal());
    }

    public function test_peak_sessions_keep_autosave_submission_and_scoring_while_only_ai_summary_waits(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 08:00:00', 'Asia/Jakarta'));
        Queue::fake([GenerateAttemptSummary::class]);
        [$student, $assessment, $question] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertSessionHasNoErrors();
        $attempt = Attempt::sole();
        $this->putJson(route('attempts.answers.batch', $attempt->public_id), ['answers' => [[
            'question_id' => $question->id, 'expected_version' => 0,
            'response' => ['option_ids' => [$question->options()->where('is_correct', true)->firstOrFail()->id]],
        ]]])->assertOk()->assertJsonPath('versions.'.$question->id, 1);
        $this->post(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 1]])
            ->assertSessionHasNoErrors()->assertRedirect(route('attempts.result', $attempt->public_id));
        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
        $this->assertGreaterThan(0, (float) $attempt->fresh()->score);
        Queue::assertPushed(GenerateAttemptSummary::class, fn ($job) => $job->attemptId === $attempt->id
            && $job->delay->greaterThan('2026-12-07 12:30:00+07:00'));
        $this->assertSame(0, AiGeneration::where('type', AiGenerationType::AttemptSummary)->count());
        $this->get(route('attempts.result.details', $attempt->public_id))->assertOk();
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah Uji', 'npsn' => '10000001']);
        $teacher = User::create([
            'school_id' => $school->id,
            'name' => 'Guru',
            'email' => 'guru-attempt@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
        ]);
        $student = User::create([
            'school_id' => $school->id,
            'name' => 'Murid',
            'email' => 'murid-attempt@example.com',
            'password' => 'password',
            'role' => UserRole::Student,
            'grade_level' => 6,
            'email_verified_at' => now(),
        ]);
        $information = Competency::create([
            'school_id' => $school->id,
            'code' => 'LIT6-INFO',
            'domain' => 'Literasi',
            'name' => 'Menemukan informasi',
            'grade_level' => 6,
        ]);
        $inference = Competency::create([
            'school_id' => $school->id,
            'code' => 'LIT6-INFER',
            'domain' => 'Literasi',
            'name' => 'Membuat inferensi',
            'grade_level' => 6,
        ]);

        $informationQuestion = $this->question($teacher, $information, 'Soal informasi');
        $inferenceQuestion = $this->question($teacher, $inference, 'Soal inferensi');
        $inferencePractice = $this->question($teacher, $inference, 'Latihan inferensi');
        $assessment = Assessment::create([
            'school_id' => $school->id,
            'created_by' => $teacher->id,
            'title' => 'Try Out Uji',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $assessment->questions()->attach([
            $informationQuestion->id => ['position' => 1, 'points' => 1],
            $inferenceQuestion->id => ['position' => 2, 'points' => 1],
        ]);

        return [$student, $assessment, $informationQuestion, $inferenceQuestion, $inferencePractice, $teacher];
    }

    private function question(User $teacher, Competency $competency, string $title): Question
    {
        $question = Question::create([
            'school_id' => $teacher->school_id,
            'author_id' => $teacher->id,
            'competency_id' => $competency->id,
            'type' => 'single_choice',
            'status' => QuestionStatus::Published,
            'title' => $title,
            'prompt' => 'Pilih jawaban yang tepat.',
            'difficulty' => 1,
            'grade_level' => 6,
        ]);
        $question->options()->createMany([
            ['label' => 'A', 'content' => 'Jawaban benar', 'is_correct' => true, 'position' => 1],
            ['label' => 'B', 'content' => 'Jawaban salah', 'is_correct' => false, 'position' => 2],
        ]);

        return $question;
    }
}
