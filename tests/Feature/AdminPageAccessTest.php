<?php

namespace Tests\Feature;

use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminPageAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_teacher_and_student_pages_without_student_write_permissions(): void
    {
        [$admin, , , $subject] = $this->context();
        $this->actingAs($admin)->get(route('questions.create'))->assertOk();
        $this->actingAs($admin)->get(route('manual-story-bundles.create', ['subject_id' => $subject->id]))->assertOk();
        $this->actingAs($admin)->get(route('student-chat.show'))->assertOk();
        $this->actingAs($admin)->post(route('student-chat.messages.store'), ['content' => 'Tidak dikirim'])->assertForbidden();
    }

    public function test_admin_can_read_private_teacher_drafts_but_does_not_become_the_author(): void
    {
        [$admin, $author, $question, $subject, $competency] = $this->context();
        $question->update(['status' => 'draft', 'metadata' => ['verification_locked' => true]]);
        $generation = AiGeneration::create([
            'school_id' => $author->school_id, 'requested_by' => $author->id,
            'type' => 'story_questions', 'status' => 'completed', 'provider' => 'manual', 'model' => 'manual',
            'input_hash' => hash('sha256', 'toa-admin-draft-preview'),
            'request_payload' => ['source' => 'manual', 'submission_mode' => 'draft', 'subject_id' => $subject->id, 'competency_id' => $competency->id],
            'result_payload' => ['title' => 'Draft guru', 'story' => 'Bacaan draft', 'question_ids' => [$question->id]],
        ]);
        $question->update(['story_generation_id' => $generation->id]);
        $this->actingAs($admin)->get(route('questions.edit', $question))->assertOk();
        $this->actingAs($admin)->get(route('manual-story-bundles.create', ['subject_id' => $subject->id, 'draft_id' => $generation->id]))->assertOk();
        $this->actingAs($admin)->delete(route('questions.destroy', $question))->assertForbidden();
        $this->actingAs($admin)->put(route('questions.update', $question), [])->assertSessionHasErrors('prompt');
        $this->assertSame($author->id, $question->fresh()->author_id);
        $this->assertSame($author->id, $generation->fresh()->requested_by);
    }

    public function test_admin_can_preview_another_students_expired_attempt_without_submitting_it(): void
    {
        [$admin, , $question] = $this->context();
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $admin->school_id, 'grade_level' => 6]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'title' => 'Paket pratinjau admin', 'grade_level' => 6,
            'duration_minutes' => 60, 'status' => 'published',
        ]);
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
            'user_id' => $student->id, 'status' => AttemptStatus::InProgress, 'started_at' => now()->subDay(),
        ]);
        $attempt->questions()->attach($question->id, [
            'position' => 1, 'points' => 1,
            'snapshot' => json_encode(app(QuestionSnapshotService::class)->forQuestion($question)),
        ]);
        $this->actingAs($admin)->get(route('attempts.show', $attempt->public_id))
            ->assertInertia(fn (Assert $page) => $page->component('Attempts/Show')->where('preview', true));
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->actingAs($admin)->post(route('attempts.submit', $attempt->public_id))->assertForbidden();
        $this->assertSame(0, $attempt->answers()->count());
    }

    private function context(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '31999001']);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
        $author = User::factory()->create(['role' => UserRole::Teacher, 'school_id' => $school->id]);
        $subject = Subject::create(['code' => 'BIND', 'name' => 'Bahasa Indonesia', 'ai_question_format' => 'story']);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'BIND-TOA', 'name' => 'Memahami bacaan', 'domain' => 'Informasi', 'grade_level' => 6]);
        $question = Question::create([
            'author_id' => $author->id, 'competency_id' => $competency->id, 'type' => 'single_choice',
            'status' => 'published', 'prompt' => 'Pilih informasi yang benar.', 'difficulty' => 1, 'grade_level' => 6,
        ]);
        $question->options()->createMany([
            ['label' => 'A', 'content' => 'Benar', 'is_correct' => true, 'position' => 1],
            ['label' => 'B', 'content' => 'Salah', 'is_correct' => false, 'position' => 2],
        ]);

        return [$admin, $author, $question, $subject, $competency];
    }
}
