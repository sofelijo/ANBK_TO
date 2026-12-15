<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MonitoringPackageQuestionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_download_contains_all_30_package_snapshots_without_keys_or_outside_candidates(): void
    {
        [$operator, $assessment, $questions] = $this->scenario();
        $questions->first()->update(['prompt' => 'Teks bank terbaru berbeda dari snapshot.']);
        $response = $this->actingAs($operator)->getJson(route('monitoring.package-questions', $assessment))
            ->assertOk()->assertJsonCount(30, 'questions')->assertJsonPath('questions.0.prompt', 'Soal paket 1')
            ->assertJsonPath('questions.29.position', 30);
        $this->assertSame($questions->pluck('id')->all(), array_column($response->json('questions'), 'id'));
        foreach (['is_correct', 'correct_option_ids', 'accepted_answers', 'correct_column_id', 'explanation'] as $key) {
            $response->assertDontSee('"'.$key.'"', false);
        }
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_operator_cannot_download_before_review_release_or_when_package_is_unpublished(): void
    {
        [$operator, $assessment] = $this->scenario();
        $assessment->update(['settings' => [...$assessment->settings, 'review_release_at' => now()->addDay()->toIso8601String()]]);
        $this->actingAs($operator)->getJson(route('monitoring.package-questions', $assessment))->assertForbidden();
        $assessment->update(['settings' => [...$assessment->settings, 'review_release_at' => now()->subMinute()->toIso8601String()], 'status' => AssessmentStatus::Draft]);
        $this->getJson(route('monitoring.package-questions', $assessment))->assertForbidden();
    }

    public function test_operator_cannot_use_a_school_parameter_to_download_another_schools_package(): void
    {
        [, $assessment] = $this->scenario();
        $school = School::create(['name' => 'Sekolah lain', 'npsn' => '10000002']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $this->actingAs($operator)->getJson(route('monitoring.package-questions', ['assessment' => $assessment->id, 'school_id' => 1]))->assertNotFound();
    }

    public static function restrictedRoles(): array
    {
        return [[UserRole::SubAdmin], [UserRole::Student], [UserRole::Teacher]];
    }

    #[DataProvider('restrictedRoles')]
    public function test_question_download_remains_restricted_to_admin_and_operator(UserRole $role): void
    {
        [$operator, $assessment] = $this->scenario();
        $user = User::factory()->create(['role' => $role, 'school_id' => $operator->school_id]);
        $response = $this->actingAs($user)->getJson(route('monitoring.package-questions', $assessment));
        $role === UserRole::SubAdmin ? $response->assertNotFound() : $response->assertForbidden();
    }

    public function test_admin_can_download_package_questions_without_waiting_for_student_release(): void
    {
        [, $assessment] = $this->scenario();
        $assessment->update(['settings' => [...$assessment->settings, 'review_release_at' => now()->addDay()->toIso8601String()]]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->getJson(route('monitoring.package-questions', $assessment))->assertOk()->assertJsonCount(30, 'questions');
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10000001']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $competency = Competency::create(['code' => 'TOA-PDF', 'name' => 'Bilangan', 'domain' => 'Numerasi', 'grade_level' => 6]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'title' => 'Paket TOA 30 soal', 'grade_level' => 6, 'duration_minutes' => 90,
            'status' => AssessmentStatus::Published, 'settings' => ['type' => 'together', 'review_release_at' => now()->subMinute()->toIso8601String(), 'candidate_question_ids' => [999999]],
        ]);
        $questions = collect();
        foreach (range(1, 30) as $number) {
            $question = Question::create([
                'author_id' => $admin->id, 'competency_id' => $competency->id, 'type' => 'single_choice',
                'status' => QuestionStatus::Published, 'prompt' => 'Soal paket '.$number, 'grade_level' => 6, 'difficulty' => 1,
            ]);
            $question->options()->createMany([
                ['label' => 'A', 'content' => 'Pilihan A', 'is_correct' => true, 'position' => 1],
                ['label' => 'B', 'content' => 'Pilihan B', 'is_correct' => false, 'position' => 2],
            ]);
            $assessment->questions()->attach($question->id, ['position' => $number, 'points' => 1]);
            $questions->push($question);
        }
        app(QuestionSnapshotService::class)->snapshotAssessment($assessment);
        AssessmentSchedule::create([
            'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn, 'scheduled_date' => now()->format('Y-m-d'),
            'session_number' => 1, 'student_count' => 1, 'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour(), 'created_by' => $admin->id,
        ]);

        return [$operator, $assessment, $questions];
    }
}
