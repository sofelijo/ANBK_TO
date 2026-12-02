<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssessmentRevisionRefreshTest extends TestCase
{
    use RefreshDatabase;

    public function test_republishing_uses_latest_revision_and_keeps_existing_attempts_unchanged(): void
    {
        [$admin, $assessment, $original] = $this->scenario();
        $snapshots = app(QuestionSnapshotService::class);
        $snapshot = $snapshots->build($original);
        $assessment->questions()->attach($original->id, ['position' => 3, 'points' => 5, 'snapshot' => json_encode($snapshot)]);
        $assessment->update(['settings' => ['candidate_question_ids' => [$original->id], 'selection_mode' => 'manual']]);
        $attempts = collect(['in_progress', 'submitted'])->map(function ($status) use ($assessment, $admin, $original, $snapshot) {
            $student = User::factory()->create(['role' => UserRole::Student]);
            $attempt = Attempt::create([
                'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
                'user_id' => $student->id, 'status' => $status, 'started_at' => now(),
                'score' => $status === 'submitted' ? 5 : null,
            ]);
            $attempt->questions()->attach($original->id, ['position' => 3, 'points' => 5, 'snapshot' => json_encode($snapshot)]);

            return $attempt;
        });
        $middle = $this->revision($original);
        $latest = $this->revision($middle);

        $this->actingAs($admin)->post(route('assessments.unpublish', $assessment))->assertSessionHasNoErrors();
        $this->assertSame($original->id, $assessment->fresh()->questions->sole()->id);
        $this->post(route('assessments.publish', $assessment))->assertSessionHasNoErrors()->assertRedirect();

        $attached = $assessment->fresh()->questions->sole();
        $this->assertSame($latest->id, $attached->id);
        $this->assertSame('Stimulus terbaru.', $snapshots->forQuestion($attached)['stimulus']);
        $this->assertSame(3, (int) $attached->pivot->position);
        $this->assertSame(5.0, (float) $attached->pivot->points);
        $this->assertSame([$latest->id], $assessment->fresh()->settings['candidate_question_ids']);
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
        foreach ($attempts as $attempt) {
            $oldQuestion = $attempt->fresh()->questions->sole();
            $this->assertSame($original->id, $oldQuestion->id);
            $this->assertSame($snapshot, $snapshots->forQuestion($oldQuestion));
            $this->assertSame($attempt->score, $attempt->fresh()->score);
        }
        // A second publish leaves the package and snapshots unchanged.
        $this->post(route('assessments.publish', $assessment))->assertSessionHasNoErrors();
        $this->assertSame($latest->id, $assessment->fresh()->questions->sole()->id);
    }

    public function test_unpublished_revision_does_not_replace_the_package_question(): void
    {
        [$admin, $assessment, $original] = $this->scenario();
        $assessment->questions()->attach($original->id, ['position' => 1, 'points' => 1]);
        $revision = $original->replicate();
        $revision->revision_of_id = $original->id;
        $revision->status = QuestionStatus::Review;
        $revision->save();
        $this->actingAs($admin)->post(route('assessments.unpublish', $assessment))->assertSessionHasNoErrors();
        $this->post(route('assessments.publish', $assessment))->assertSessionHasNoErrors();
        $this->assertSame($original->id, $assessment->fresh()->questions->sole()->id);
    }

    public function test_publish_failure_rolls_back_replacements(): void
    {
        [$admin, $assessment, $original] = $this->scenario();
        $assessment->questions()->attach($original->id, ['position' => 1, 'points' => 1]);
        $this->revision($original);
        $draft = $original->replicate();
        $draft->status = QuestionStatus::Draft;
        $draft->superseded_by_id = null;
        $draft->save();
        $assessment->questions()->attach($draft->id, ['position' => 2, 'points' => 1]);
        $assessment->update(['status' => AssessmentStatus::Draft]);
        $this->actingAs($admin)->post(route('assessments.publish', $assessment))->assertStatus(422);
        $this->assertTrue($assessment->questions()->where('questions.id', $original->id)->exists());
        $this->assertSame(AssessmentStatus::Draft, $assessment->fresh()->status);
    }

    private function revision(Question $source): Question
    {
        $revision = $source->replicate();
        $revision->fill(['revision_of_id' => $source->id, 'version' => $source->version + 1, 'stimulus' => 'Stimulus terbaru.']);
        $revision->save();
        $source->update(['status' => QuestionStatus::Archived, 'superseded_by_id' => $revision->id]);

        return $revision;
    }

    private function scenario(): array
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $subject = Subject::create(['code' => 'BIND', 'name' => 'Bahasa Indonesia']);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'TOA-REVISI', 'name' => 'Membaca', 'domain' => 'Literasi', 'grade_level' => 6]);
        $question = Question::create([
            'author_id' => $admin->id, 'competency_id' => $competency->id, 'type' => 'single_choice',
            'status' => QuestionStatus::Published, 'prompt' => 'Apa isi bacaan?', 'stimulus' => 'Stimulus lama.',
            'grade_level' => 6, 'difficulty' => 1,
        ]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'subject_id' => $subject->id, 'title' => 'Paket TOA',
            'grade_level' => 6, 'duration_minutes' => 30, 'status' => AssessmentStatus::Published,
        ]);

        return [$admin, $assessment, $question];
    }
}
