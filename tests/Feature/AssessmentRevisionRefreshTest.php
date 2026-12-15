<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Carbon\CarbonImmutable;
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
        $attempts = collect(['in_progress', 'submitted'])->map(function ($status) use ($assessment, $original, $snapshot) {
            $student = User::factory()->create(['role' => UserRole::Student]);
            $attempt = Attempt::create([
                'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
                'user_id' => $student->id, 'status' => $status, 'started_at' => now(),
                'score' => $status === 'submitted' ? 5 : 0,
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

    public function test_try_package_restarts_an_old_preview_after_republishing_with_a_revision(): void
    {
        [$admin, $assessment, $original] = $this->scenario();
        $snapshot = app(QuestionSnapshotService::class)->build($original);
        $assessment->questions()->attach($original->id, ['position' => 1, 'points' => 1, 'snapshot' => json_encode($snapshot)]);
        $start = $this->actingAs($admin)->get(route('assessments.preview', $assessment))->assertOk();
        $oldSaveUrl = $start->viewData('page')['props']['previewSaveUrl'];
        $oldToken = array_key_last(session('assessment_previews'));
        // The same package continues the existing trial until its content changes.
        $same = $this->get(route('assessments.preview', $assessment))->assertOk();
        $this->assertSame($oldSaveUrl, $same->viewData('page')['props']['previewSaveUrl']);

        $revision = $this->revision($original);
        $revision->update(['stimulus' => '<!--toa-rich--><p>&nbsp;&nbsp;&nbsp;&nbsp;Stimulus terbaru.</p>']);
        $this->post(route('assessments.unpublish', $assessment))->assertSessionHasNoErrors();
        $this->post(route('assessments.publish', $assessment))->assertSessionHasNoErrors();
        $updated = $this->get(route('assessments.preview', $assessment))->assertOk();
        $props = $updated->viewData('page')['props'];
        $this->assertNotSame($oldSaveUrl, $props['previewSaveUrl']);
        $this->assertSame($revision->id, $props['attempt']['questions'][0]['id']);
        $this->assertSame($revision->stimulus, $props['attempt']['questions'][0]['stimulus']);
        $this->assertSame('Stimulus lama.', session("assessment_previews.{$oldToken}.questions.0.snapshot.stimulus"));
        $this->assertDatabaseCount('attempts', 0);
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

    public function test_editing_only_schedule_dates_keeps_published_questions_and_snapshots_unchanged(): void
    {
        foreach (['manual', 'automatic', 'competency', 'blueprint'] as $mode) {
            [$admin, $assessment, $question] = $this->scenario();
            $snapshot = app(QuestionSnapshotService::class)->build($question);
            $assessment->questions()->attach($question->id, [
                'position' => 3, 'points' => 5, 'snapshot' => json_encode($snapshot),
            ]);
            $assessment->update([
                'starts_at' => '2026-12-10 00:00:00', 'ends_at' => '2026-12-12 23:59:59',
                'settings' => [
                    'type' => Assessment::TYPE_TOGETHER, 'selection_mode' => $mode,
                    'competency_rows' => $mode === 'competency'
                        ? [['competency_id' => $question->competency_id, 'count' => 1]] : [],
                    'blueprint_rows' => $mode === 'blueprint'
                        ? [['competency_id' => $question->competency_id, 'type' => 'single_choice', 'difficulty' => 1, 'count' => 1]] : [],
                ],
            ]);
            $payload = $this->actingAs($admin)->get(route('assessments.edit', $assessment))
                ->assertOk()->viewData('page')['props']['assessment'];
            unset($payload['status']);
            $payload['starts_at'] = '2026-12-14';
            $payload['ends_at'] = '2026-12-16';
            $payload['allowed_schedule_dates'] = ['2026-12-15'];
            $payload['review_release_at'] = null;
            $this->put(route('assessments.update', $assessment), $payload)
                ->assertSessionHasNoErrors()->assertRedirect(route('assessments.index'))
                ->assertSessionHas('success', 'Jadwal paket diperbarui. Paket tetap terbit.');

            $assessment->refresh();
            $this->assertSame(AssessmentStatus::Published, $assessment->status);
            $this->assertSame('2026-12-14 00:00:00', $assessment->starts_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-16 23:59:59', $assessment->ends_at->format('Y-m-d H:i:s'));
            $this->assertSame(['2026-12-15'], $assessment->settings['allowed_schedule_dates']);
            $attached = $assessment->questions->sole();
            $this->assertSame($question->id, $attached->id);
            $this->assertSame(3, (int) $attached->pivot->position);
            $this->assertSame(5.0, (float) $attached->pivot->points);
            $this->assertSame($snapshot, app(QuestionSnapshotService::class)->forQuestion($attached));
            $this->assertDatabaseCount('notifications', 0);

            // Combining a date change with a content change still requires publication.
            $payload['title'] = 'Paket TOA diperbarui';
            $this->put(route('assessments.update', $assessment), $payload)->assertSessionHasNoErrors();
            $this->assertSame(AssessmentStatus::Draft, $assessment->fresh()->status);
        }
    }

    public function test_editing_only_review_release_date_keeps_package_published(): void
    {
        [$admin, $assessment, $question] = $this->scenario();
        $assessment->questions()->attach($question->id, ['position' => 1, 'points' => 1]);
        $assessment->update([
            'starts_at' => '2026-12-14 00:00:00', 'ends_at' => '2026-12-16 23:59:59',
            'settings' => ['type' => Assessment::TYPE_TOGETHER],
        ]);
        $payload = $this->actingAs($admin)->get(route('assessments.edit', $assessment))
            ->assertOk()->viewData('page')['props']['assessment'];
        unset($payload['status']);

        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10000001']);
        AssessmentSchedule::create([
            'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            'scheduled_date' => '2026-12-16', 'session_number' => 1, 'student_count' => 1,
            'starts_at' => '2026-12-16 08:00:00', 'ends_at' => '2026-12-16 09:00:00',
            'created_by' => $admin->id,
        ]);

        // Set, reschedule, and clear the release date without changing publication.
        foreach (['2026-12-15T09:00', '2026-12-17T09:00', '2026-12-18T10:00', null] as $release) {
            $payload['review_release_at'] = $release;
            $this->put(route('assessments.update', $assessment), $payload)
                ->assertSessionHasNoErrors()->assertSessionHas('success', 'Jadwal paket diperbarui. Paket tetap terbit.');
            $assessment->refresh();
            $this->assertSame(AssessmentStatus::Published, $assessment->status);
            $this->assertSame($release ? CarbonImmutable::parse($release)->toIso8601String() : null,
                $assessment->settings['review_release_at']);
            $this->assertSame('2026-12-14', $assessment->starts_at->format('Y-m-d'));
            $this->assertSame('2026-12-16', $assessment->ends_at->format('Y-m-d'));
            $this->assertSame($question->id, $assessment->questions->sole()->id);
        }

        $payload['review_release_at'] = 'invalid-date';
        $this->put(route('assessments.update', $assessment), $payload)
            ->assertSessionHasErrors('review_release_at');
        $this->assertNull($assessment->fresh()->settings['review_release_at']);
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
    }

    public function test_release_review_now_uses_server_time_and_preserves_package(): void
    {
        [$admin, $assessment, $question] = $this->scenario();
        $assessment->questions()->attach($question->id, ['position' => 1, 'points' => 1]);
        $assessment->update([
            'ends_at' => now()->addWeek(),
            'settings' => ['type' => Assessment::TYPE_TOGETHER, 'shuffle_questions' => true, 'review_release_at' => now()->addWeek()->toIso8601String()],
        ]);
        $this->freezeTime();
        $url = route('assessments.release-review-now', $assessment);
        $this->actingAs(User::factory()->create(['role' => UserRole::Student]))->post($url)->assertForbidden();
        $this->actingAs($admin)->from(route('assessments.edit', $assessment))->post($url)
            ->assertRedirect(route('assessments.edit', $assessment))->assertSessionHas('success', 'Pembahasan dirilis sekarang.');
        $assessment->refresh();
        $this->assertSame(now()->toIso8601String(), $assessment->settings['review_release_at']);
        $this->assertTrue($assessment->reviewIsReleased());
        $this->assertTrue($assessment->settings['shuffle_questions']);
        $this->assertSame(AssessmentStatus::Published, $assessment->status);
        $this->assertSame($question->id, $assessment->questions->sole()->id);
        $assessment->update(['settings' => ['type' => Assessment::TYPE_REGULAR]]);
        $this->post($url)->assertUnprocessable();
    }

    public function test_editing_schedule_dates_does_not_publish_a_draft_package(): void
    {
        [$admin, $assessment, $question] = $this->scenario();
        $assessment->questions()->attach($question->id, ['position' => 1, 'points' => 1]);
        $assessment->update(['status' => AssessmentStatus::Draft]);
        $payload = $this->actingAs($admin)->get(route('assessments.edit', $assessment))
            ->assertOk()->viewData('page')['props']['assessment'];
        unset($payload['status']);
        $payload['starts_at'] = '2026-12-14';
        $payload['ends_at'] = '2026-12-16';
        $this->put(route('assessments.update', $assessment), $payload)->assertSessionHasNoErrors();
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
