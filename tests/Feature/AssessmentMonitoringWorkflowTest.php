<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssessmentMonitoringWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_monitoring_achievement_uses_final_points_and_calculates_provisional_scores(): void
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
                ->where('monitor.rows.1.achievement_percentage', 0)
                ->where('monitor.rows.1.score', 0)->where('monitor.rows.1.max_score', 1)
                ->where('monitor.rows.1.achievement_is_final', false));
        $finished->update(['score' => 0, 'max_score' => 0]);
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
                ->where('monitor.rows.0.achievement_percentage', 100)
                ->where('monitor.rows.0.cells.0.status', 'correct')
                ->where('monitor.rows.1.student.name', 'Siswa Salah')
                ->where('monitor.rows.1.cells.0.status', 'incorrect'));
    }

    public function test_provisional_achievement_tracks_saved_answers_using_all_question_weights(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $attempt = $this->attempt($assessment, $student, $question);
        $extra = $question->replicate();
        $extra->title = 'Soal berbobot sembilan';
        $extra->save();
        $attempt->questions()->attach($extra->id, ['position' => 2, 'points' => 9]);
        $url = route('monitoring.index', ['assessment_id' => $assessment->id]);
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page->where('monitor.rows.0.achievement_percentage', 0));
        $correct = $question->options()->where('is_correct', true)->sole();
        $wrong = $question->options()->where('is_correct', false)->sole();
        $answerUrl = route('attempts.answers.update', [$attempt->public_id, $question]);
        $this->actingAs($student)->putJson($answerUrl, ['option_ids' => [$correct->id]])->assertOk();
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('monitor.rows.0.achievement_percentage', 10)->where('monitor.rows.0.score', 1)
            ->where('monitor.rows.0.max_score', 10)->where('monitor.rows.0.achievement_is_final', false));
        $this->actingAs($student)->putJson($answerUrl, ['option_ids' => [$wrong->id]])->assertOk();
        $this->actingAs($operator)->get($url)->assertInertia(fn (Assert $page) => $page->where('monitor.rows.0.achievement_percentage', 0));
    }

    public function test_difficult_question_preview_uses_the_exam_snapshot_without_answer_keys(): void
    {
        [$operator, $student, , , $assessment, $question] = $this->scenario();
        $question->update(['stimulus' => 'Stimulus saat ujian.', 'prompt' => 'Pertanyaan saat ujian.']);
        $snapshot = app(\App\Services\QuestionSnapshotService::class)->build($question);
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
