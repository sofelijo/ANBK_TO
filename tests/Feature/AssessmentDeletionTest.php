<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssessmentDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_delete_a_published_package_without_deleting_its_questions_or_bundle(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Admin);
        $question = Question::firstOrFail();
        $generation = AiGeneration::create([
            'school_id' => $manager->school_id,
            'requested_by' => $manager->id,
            'assessment_id' => $assessment->id,
            'type' => 'story_questions',
            'status' => 'completed',
            'provider' => 'manual',
            'model' => 'manual',
            'input_hash' => hash('sha256', 'toa-delete-package'),
            'request_payload' => [],
        ]);
        $question->update(['story_generation_id' => $generation->id]);
        $assessment->questions()->attach($question, ['position' => 1, 'points' => 1]);

        $this->actingAs($manager)->get(route('assessments.edit', $assessment))
            ->assertInertia(fn (Assert $page) => $page->where('assessment.deletion_blocked_reason', null));
        $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))
            ->assertRedirect(route('assessments.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('assessments', ['id' => $assessment->id]);
        $this->assertDatabaseMissing('assessment_question', ['assessment_id' => $assessment->id]);
        $this->assertDatabaseHas('questions', ['id' => $question->id, 'story_generation_id' => $generation->id]);
        $this->assertDatabaseHas('ai_generations', ['id' => $generation->id, 'assessment_id' => null]);
    }

    public function test_teacher_can_delete_an_empty_draft(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Teacher);
        $assessment->update(['status' => AssessmentStatus::Draft]);

        $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))
            ->assertRedirect(route('assessments.index'));
        $this->assertDatabaseMissing('assessments', ['id' => $assessment->id]);
    }

    public function test_a_package_with_student_attempts_cannot_be_deleted(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Admin);
        $attempt = Attempt::create([
            'assessment_id' => $assessment->id,
            'user_id' => $manager->id,
            'public_id' => (string) Str::uuid(),
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $this->actingAs($manager)->get(route('assessments.edit', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.deletion_blocked_reason', 'Paket tidak dapat dihapus karena sudah memiliki riwayat pengerjaan siswa.'));
        $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))
            ->assertSessionHasErrors('deletion');
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id]);
    }

    public function test_a_scheduled_package_cannot_be_deleted(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Admin);
        $schedule = $assessment->schedules()->create([
            'school_npsn' => School::firstOrFail()->npsn,
            'scheduled_date' => now()->toDateString(),
            'session_number' => 1,
            'student_count' => 1,
            'starts_at' => now(),
            'ends_at' => now()->addHour(),
            'created_by' => $manager->id,
        ]);

        $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))
            ->assertSessionHasErrors('deletion');
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
        $this->assertDatabaseHas('assessment_schedules', ['id' => $schedule->id]);
    }

    public function test_students_and_operators_cannot_delete_packages(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Admin);
        foreach ([UserRole::Student, UserRole::Operator] as $role) {
            $manager->update(['role' => $role]);
            $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))->assertForbidden();
        }
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
    }

    public function test_teacher_cannot_delete_a_package_containing_another_teachers_private_draft(): void
    {
        [$manager, $assessment] = $this->scenario(UserRole::Teacher);
        $question = Question::firstOrFail();
        $question->update(['status' => 'draft']);
        $assessment->questions()->attach($question, ['position' => 1, 'points' => 1]);

        $this->actingAs($manager)->delete(route('assessments.destroy', $assessment))->assertNotFound();
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id]);
    }

    private function scenario(UserRole $role): array
    {
        $this->seed();
        $manager = User::factory()->create([
            'role' => $role,
            'school_id' => School::firstOrFail()->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);
        $assessment = Assessment::create([
            'created_by' => $manager->id,
            'title' => 'Paket TOA untuk penghapusan',
            'grade_level' => 6,
            'duration_minutes' => 60,
            'status' => AssessmentStatus::Published,
        ]);

        return [$manager, $assessment];
    }
}
