<?php

namespace Tests\Feature;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminStimulusEditingTest extends TestCase
{
    use RefreshDatabase;

    public static function editableStatuses(): array
    {
        return [['draft'], ['review']];
    }

    #[DataProvider('editableStatuses')]
    public function test_admin_can_edit_another_teachers_bundle_stimulus(string $status): void
    {
        [$admin, $teacher, $generation, $question] = $this->bundle($status);
        $this->actingAs($admin)->get(route('story-questions.show', $generation))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canEditStimulus', true)->where('isAuthor', false));
        $this->put(route('story-questions.update-stimulus', $generation), [
            'title' => 'Stimulus diperbaiki admin',
            'story' => "Paragraf pertama diperbaiki.\n\nParagraf kedua diperbaiki.",
        ])->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Stimulus diperbaiki admin', $generation->fresh()->result_payload['title']);
        $this->assertSame("Paragraf pertama diperbaiki.\n\nParagraf kedua diperbaiki.", $question->fresh()->stimulus);
        $this->assertSame($teacher->id, $generation->fresh()->requested_by);
        $this->assertSame($teacher->id, $question->fresh()->author_id);
        $this->assertSame(QuestionStatus::from($status), $question->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'story_generation.stimulus_updated']);
    }

    public function test_other_teacher_cannot_edit_private_draft_stimulus(): void
    {
        [, , $generation, $question] = $this->bundle('draft');
        $other = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($other)->put(route('story-questions.update-stimulus', $generation), [
            'title' => 'Tidak diizinkan', 'story' => 'Tidak diizinkan',
        ])->assertNotFound();
        $this->assertSame('Stimulus asli.', $question->fresh()->stimulus);
    }

    public function test_admin_stimulus_revision_stays_published_and_preserves_verifications(): void
    {
        [$admin, $teacher, $generation, $question] = $this->bundle('published');
        $question->update(['approved_by' => $teacher->id, 'approved_at' => now()]);
        $question->verifications()->create(['verifier_id' => $teacher->id, 'verified_at' => now()]);
        $this->actingAs($admin)->put(route('story-questions.update-stimulus', $generation), [
            'title' => 'Judul diperbaiki', 'story' => 'Stimulus diperbaiki admin.',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $revision = Question::where('revision_of_id', $question->id)->sole();
        $this->assertSame(QuestionStatus::Published, $revision->status);
        $this->assertSame($teacher->id, $revision->approved_by);
        $this->assertTrue($revision->approved_at->equalTo($question->approved_at));
        $this->assertSame(1, $revision->verifications()->count());
        $this->assertSame($teacher->id, $revision->verifications()->sole()->verifier_id);
        $this->assertSame('Stimulus asli.', $question->fresh()->stimulus);
        $this->assertSame(QuestionStatus::Archived, $question->fresh()->status);
        $this->assertSame($revision->id, $question->fresh()->superseded_by_id);
        $this->assertSame([$question->id], $generation->fresh()->result_payload['question_ids']);
        $this->assertSame([$revision->id], $revision->storyGeneration->result_payload['question_ids']);
    }

    public function test_admin_keeps_partial_verifications_when_editing_review_stimulus(): void
    {
        [$admin, $teacher, $generation, $question] = $this->bundle('review');
        $question->verifications()->create(['verifier_id' => $teacher->id, 'verified_at' => now()]);
        $this->actingAs($admin)->put(route('story-questions.update-stimulus', $generation), [
            'title' => 'Judul diperbaiki', 'story' => 'Stimulus diperbaiki admin.',
        ])->assertSessionHasNoErrors();
        $this->assertSame(QuestionStatus::Review, $question->fresh()->status);
        $this->assertSame(1, $question->verifications()->count());
    }

    private function bundle(string $status): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10000980']);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $teacher = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher]);
        $subject = Subject::create(['code' => 'BIND', 'name' => 'Bahasa Indonesia', 'ai_question_format' => 'story']);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'TOA-STIMULUS', 'name' => 'Memahami bacaan', 'domain' => 'Literasi', 'grade_level' => 6]);
        $generation = AiGeneration::create([
            'school_id' => $school->id, 'requested_by' => $teacher->id,
            'type' => AiGenerationType::StoryQuestions, 'status' => AiGenerationStatus::Completed,
            'provider' => 'manual', 'model' => 'manual', 'input_hash' => hash('sha256', 'toa-admin-stimulus'),
            'request_payload' => ['format' => 'story', 'submission_mode' => $status, 'subject_id' => $subject->id],
        ]);
        $question = Question::create([
            'author_id' => $teacher->id, 'competency_id' => $competency->id, 'story_generation_id' => $generation->id,
            'type' => 'single_choice', 'status' => QuestionStatus::from($status), 'title' => 'Soal TOA',
            'stimulus' => 'Stimulus asli.', 'prompt' => 'Apa isi bacaan?', 'grade_level' => 6, 'difficulty' => 1,
        ]);
        $generation->update(['result_payload' => ['title' => 'Judul asli', 'story' => 'Stimulus asli.', 'question_ids' => [$question->id]]]);

        return [$admin, $teacher, $generation, $question];
    }
}
