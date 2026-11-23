<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\ApplicationSetting;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminQuestionVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_verify_a_question_once_and_still_needs_other_verifiers_to_publish(): void
    {
        [$admin, $author, $question] = $this->context();
        ApplicationSetting::updateOrCreate(['key' => QuestionVerificationService::SETTINGS_KEY], ['value' => '2']);

        $this->actingAs($admin)->get(route('questions.show', $question))
            ->assertInertia(fn (Assert $page) => $page->where('verification.canVerify', true));

        foreach (range(1, 2) as $attempt) {
            $this->actingAs($admin)->post(route('questions.approve', $question))
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame(1, $question->verifications()->count());
        $this->assertSame(QuestionStatus::Review, $question->fresh()->status);
        $this->assertDatabaseHas('question_verifications', ['question_id' => $question->id, 'verifier_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'question.verified']);

        $this->actingAs($author)->post(route('questions.approve', $question))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(QuestionStatus::Published, $question->fresh()->status);
        $this->assertSame(2, $question->verifications()->count());
    }

    public function test_admin_can_see_and_verify_a_story_bundle_and_add_verification_after_publication(): void
    {
        [$admin, , $question, $generation] = $this->context();
        ApplicationSetting::updateOrCreate(['key' => QuestionVerificationService::SETTINGS_KEY], ['value' => '1']);

        foreach (['story-questions.show', 'ai-questions.show'] as $route) {
            $this->actingAs($admin)->get(route($route, $generation))
                ->assertInertia(fn (Assert $page) => $page->where('canVerify', true));
        }
        $this->actingAs($admin)->post(route('story-questions.publish', $generation))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(QuestionStatus::Published, $question->fresh()->status);
        $this->assertSame($admin->id, $question->fresh()->approved_by);

        $otherAdmin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($otherAdmin)->post(route('ai-questions.publish', $generation))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $question->verifications()->count());
        $this->assertSame($admin->id, $question->fresh()->approved_by);
    }

    public function test_admin_cannot_verify_private_drafts(): void
    {
        [$admin, , $question, $generation] = $this->context();
        $question->update(['status' => QuestionStatus::Draft, 'metadata' => ['verification_locked' => true]]);
        $generation->update(['request_payload' => [...$generation->request_payload, 'submission_mode' => 'draft']]);

        $this->actingAs($admin)->get(route('questions.show', $question))
            ->assertInertia(fn (Assert $page) => $page->where('verification.canVerify', false));
        $this->actingAs($admin)->get(route('story-questions.show', $generation))
            ->assertInertia(fn (Assert $page) => $page->where('canVerify', false));
        $this->actingAs($admin)->post(route('questions.approve', $question))->assertSessionHasErrors('verification');
        $this->actingAs($admin)->post(route('story-questions.publish', $generation))->assertSessionHasErrors('generation');
        $this->assertSame(0, $question->verifications()->count());
    }

    public function test_admin_cannot_skip_unresolved_review_comments(): void
    {
        [$admin, $author, $question] = $this->context();
        $question->reviewComments()->create(['reviewer_id' => $author->id, 'comment' => 'Perbaiki kunci jawaban.']);

        $this->actingAs($admin)->get(route('questions.show', $question))
            ->assertInertia(fn (Assert $page) => $page->where('verification.canVerify', false));
        $this->actingAs($admin)->post(route('questions.approve', $question))->assertSessionHasErrors('verification');
        $this->assertSame(0, $question->verifications()->count());
    }

    public function test_students_and_operators_cannot_verify_questions_or_bundles(): void
    {
        [, , $question, $generation] = $this->context();
        foreach ([UserRole::Student, UserRole::Operator] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->post(route('questions.approve', $question))->assertForbidden();
            $this->actingAs($user)->post(route('story-questions.publish', $generation))->assertForbidden();
            try {
                app(QuestionVerificationService::class)->verify($question, $user);
                $this->fail('The verification service must reject '.$role->value);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('verification', $exception->errors());
            }
        }
        $this->assertSame(0, $question->verifications()->count());
    }

    private function context(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '31999002']);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
        $author = User::factory()->create(['role' => UserRole::Teacher, 'school_id' => $school->id]);
        $subject = Subject::create(['code' => 'BIND', 'name' => 'Bahasa Indonesia', 'ai_question_format' => 'story']);
        $competency = Competency::create([
            'subject_id' => $subject->id, 'code' => 'TOA-INFO', 'name' => 'Memahami informasi',
            'domain' => 'Informasi', 'grade_level' => 6,
        ]);
        $generation = AiGeneration::create([
            'school_id' => $school->id, 'requested_by' => $author->id,
            'type' => 'story_questions', 'status' => 'completed', 'provider' => 'manual', 'model' => 'manual',
            'input_hash' => hash('sha256', 'toa-admin-question-verification'),
            'request_payload' => ['source' => 'manual', 'submission_mode' => 'review', 'subject_id' => $subject->id, 'competency_id' => $competency->id],
            'result_payload' => ['title' => 'Bacaan TOA', 'story' => 'Perpustakaan buka pada pagi hari.', 'question_ids' => []],
        ]);
        $question = Question::create([
            'author_id' => $author->id, 'competency_id' => $competency->id, 'story_generation_id' => $generation->id,
            'type' => 'single_choice', 'status' => QuestionStatus::Review,
            'prompt' => 'Kapan perpustakaan buka?', 'difficulty' => 1, 'grade_level' => 6,
        ]);
        $question->options()->createMany([
            ['label' => 'A', 'content' => 'Pagi hari', 'is_correct' => true, 'position' => 1],
            ['label' => 'B', 'content' => 'Malam hari', 'is_correct' => false, 'position' => 2],
        ]);
        $generation->update(['result_payload' => [...$generation->result_payload, 'question_ids' => [$question->id]]]);

        return [$admin, $author, $question, $generation];
    }
}
