<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminDraftQuestionPackageTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah Paket TOA', 'npsn' => '10999222']);
        $otherSchool = School::create(['name' => 'Sekolah Guru TOA', 'npsn' => '10999333']);
        $admin = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin]);
        $teacher = User::factory()->create(['school_id' => $otherSchool->id, 'role' => UserRole::Teacher]);
        $viewer = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher]);
        $subject = Subject::create(['school_id' => $otherSchool->id, 'code' => 'MATH', 'name' => 'Matematika']);
        $competency = Competency::create(['school_id' => $otherSchool->id, 'subject_id' => $subject->id, 'code' => 'PAKET6', 'domain' => 'Numerasi', 'name' => 'Kompetensi Paket', 'grade_level' => 6]);
        $questions = collect(['draft', 'review', 'published', 'archived'])->map(fn ($status) => Question::create(['author_id' => $teacher->id, 'competency_id' => $competency->id, 'type' => 'single_choice', 'status' => $status, 'title' => 'Soal '.$status, 'prompt' => 'Pilih jawaban '.$status, 'difficulty' => 1, 'grade_level' => 6]));
        $assessment = Assessment::create(['created_by' => $admin->id, 'subject_id' => $subject->id, 'title' => 'Paket Penyusunan TOA', 'grade_level' => 6, 'duration_minutes' => 30, 'status' => AssessmentStatus::Draft]);

        return [$admin, $teacher, $viewer, $assessment, $questions];
    }

    public function test_cleanup_detaches_only_unsnapshotted_drafts_from_unused_draft_packages(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        foreach ($questions->take(3) as $i => $question) {
            $assessment->questions()->attach($question->id, ['position' => $i + 1, 'points' => 1]);
        }
        $protected = [];
        foreach (['snapshot', 'published', 'attempt'] as $reason) {
            $package = $assessment->replicate();
            $package->title = 'Paket dilindungi '.$reason;
            if ($reason === 'published') {
                $package->status = AssessmentStatus::Published;
            }
            $package->save();
            $package->questions()->attach($questions[0]->id, [
                'position' => 1, 'points' => 1, 'snapshot' => $reason === 'snapshot' ? json_encode(['prompt' => 'Snapshot lama']) : null,
            ]);
            if ($reason === 'attempt') {
                Attempt::create([
                    'assessment_id' => $package->id, 'user_id' => $admin->id,
                    'public_id' => (string) Str::uuid(), 'status' => 'submitted',
                    'started_at' => now()->subHour(), 'submitted_at' => now(),
                ]);
            }
            $protected[] = $package;
        }
        $this->artisan('assessments:detach-drafts')->assertSuccessful();
        $this->assertSame(3, $assessment->questions()->count());
        $this->artisan('assessments:detach-drafts --apply')->assertSuccessful();
        $this->assertSame($questions->slice(1, 2)->pluck('id')->values()->all(), $assessment->fresh()->questions->pluck('id')->all());
        $this->assertModelExists($questions[0]);
        foreach ($protected as $package) {
            $this->assertSame(1, $package->questions()->count());
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment.draft_questions_detached', 'auditable_id' => $assessment->id]);
        $this->artisan('assessments:detach-drafts --apply')->assertSuccessful();
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_package_configuration_saves_period_and_allowed_booking_dates(): void
    {
        [$admin, , , , $questions] = $this->scenario();
        $payload = [
            'title' => 'Paket Dengan Periode', 'grade_level' => 6, 'duration_minutes' => 30,
            'assessment_type' => 'together', 'selection_mode' => 'manual', 'question_count' => 1,
            'question_ids' => [$questions[2]->id], 'starts_at' => '2026-08-11T06:30', 'ends_at' => '2026-08-13T16:30',
            'allowed_schedule_dates' => ['2026-08-11', '2026-08-13'],
            'shuffle_questions' => false, 'shuffle_options' => false, 'show_navigation' => true, 'require_all_answers' => false,
        ];
        $this->actingAs($admin)->post(route('assessments.store'), $payload)->assertSessionHasNoErrors();
        $assessment = Assessment::where('title', $payload['title'])->sole();
        $this->assertSame($payload['allowed_schedule_dates'], $assessment->settings['allowed_schedule_dates']);
        $this->get(route('assessments.edit', $assessment))->assertInertia(fn (Assert $page) => $page
            ->where('assessment.allowed_schedule_dates', $payload['allowed_schedule_dates'])
            ->where('assessment.starts_at', '2026-08-11'));
        $this->post(route('assessments.store'), [...$payload, 'allowed_schedule_dates' => ['2026-08-14']])
            ->assertSessionHasErrors('allowed_schedule_dates.0');
        $this->post(route('assessments.store'), [...$payload, 'allowed_schedule_dates' => ['2026-08-11', '2026-08-11']])
            ->assertSessionHasErrors('allowed_schedule_dates.0');
        $this->assertDatabaseCount('assessments', 2);
    }

    public function test_date_only_period_includes_the_end_date_and_requires_two_distinct_dates(): void
    {
        [$admin, , , , $questions] = $this->scenario();
        $payload = [
            'title' => 'Paket Satu Hari', 'grade_level' => 6, 'duration_minutes' => 30,
            'assessment_type' => 'together', 'selection_mode' => 'manual', 'question_count' => 1,
            'question_ids' => [$questions[2]->id], 'starts_at' => '2026-08-11', 'ends_at' => '2026-08-13',
            'allowed_schedule_dates' => ['2026-08-11'],
            'shuffle_questions' => false, 'shuffle_options' => false, 'show_navigation' => true, 'require_all_answers' => false,
        ];
        $this->actingAs($admin)->post(route('assessments.store'), $payload)->assertSessionHasNoErrors();
        $assessment = Assessment::where('title', $payload['title'])->sole();
        $this->assertSame('2026-08-11 00:00:00', $assessment->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-13 23:59:59', $assessment->ends_at->format('Y-m-d H:i:s'));
        $this->get(route('assessments.edit', $assessment))->assertInertia(fn (Assert $page) => $page
            ->where('assessment.starts_at', '2026-08-11')->where('assessment.ends_at', '2026-08-13'));
        $this->post(route('assessments.store'), [...$payload, 'ends_at' => '2026-08-10'])->assertSessionHasErrors('ends_at');
        $this->post(route('assessments.store'), [...$payload, 'starts_at' => '2026-02-30'])->assertSessionHasErrors('starts_at');
        foreach (['2026-08-11', null] as $endDate) {
            $title = 'Paket Tanpa Batas '.($endDate ?? 'kosong');
            $this->post(route('assessments.store'), [...$payload, 'title' => $title, 'ends_at' => $endDate, 'allowed_schedule_dates' => []])->assertSessionHasNoErrors();
            $unrestricted = Assessment::where('title', $title)->sole();
            $this->assertNull($unrestricted->starts_at);
            $this->assertNull($unrestricted->ends_at);
        }
        $this->assertDatabaseCount('assessments', 4);
    }

    public function test_admin_can_view_teacher_private_drafts_across_schools(): void
    {
        [$admin, , $viewer, , $questions] = $this->scenario();
        $draft = $questions[0];
        $this->actingAs($admin)->get(route('questions.index', ['status' => 'draft']))->assertInertia(fn (Assert $page) => $page->where('questions.data.0.id', $draft->id));
        $this->get(route('questions.show', $draft))->assertInertia(fn (Assert $page) => $page->where('question.id', $draft->id)->where('canAddToPackage', false));
        $this->actingAs($viewer)->get(route('questions.show', $draft))->assertNotFound();
        $this->get(route('questions.index', ['status' => 'draft']))->assertInertia(fn (Assert $page) => $page->has('questions.data', 0));
    }

    public function test_admin_bank_excludes_drafts_and_teacher_bank_only_contains_published_questions(): void
    {
        [$admin, , $viewer, $assessment] = $this->scenario();
        $this->actingAs($admin)->get(route('assessments.show', $assessment))->assertInertia(fn (Assert $page) => $page->where('availableBankQuestions', fn ($rows) => collect($rows)->pluck('status')->sort()->values()->all() === ['published', 'review']));
        $this->actingAs($viewer)->get(route('assessments.show', $assessment))->assertInertia(fn (Assert $page) => $page->has('availableBankQuestions', 1)->where('availableBankQuestions.0.status', 'published'));
    }

    public function test_admin_cannot_attach_drafts_but_can_attach_review_and_published_questions(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        $this->actingAs($admin)->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[0]->id])->assertStatus(422);
        $this->assertCount(0, $assessment->fresh()->questions);
        foreach ($questions->slice(1, 2) as $question) {
            $this->post(route('assessments.questions.attach', $assessment), ['question_id' => $question->id])->assertRedirect();
        }
        $this->assertSame($questions->slice(1, 2)->pluck('id')->values()->all(), $assessment->fresh()->questions->pluck('id')->all());
    }

    public function test_teacher_cannot_attach_or_swap_in_another_teachers_draft(): void
    {
        [, , $viewer, $assessment, $questions] = $this->scenario();
        $assessment->questions()->attach($questions[2]->id, ['position' => 1, 'points' => 1]);
        $this->actingAs($viewer)->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[0]->id])->assertStatus(422);
        $this->post(route('assessments.questions.swap', $assessment), ['old_question_id' => $questions[2]->id, 'new_question_id' => $questions[0]->id])->assertStatus(422);
        $this->assertSame([$questions[2]->id], $assessment->fresh()->questions->pluck('id')->all());
    }

    public function test_admin_cannot_attach_any_members_of_a_bundle_containing_a_draft(): void
    {
        [$admin, $teacher, , $assessment, $questions] = $this->scenario();
        $generation = AiGeneration::create(['school_id' => $teacher->school_id, 'requested_by' => $teacher->id, 'type' => 'story_questions', 'status' => 'completed', 'provider' => 'manual', 'model' => 'manual', 'input_hash' => hash('sha256', 'draft-package'), 'request_payload' => ['format' => 'story', 'submission_mode' => 'draft'], 'result_payload' => ['question_ids' => $questions->take(3)->pluck('id')->all()]]);
        foreach ($questions->take(3) as $question) {
            $question->update(['story_generation_id' => $generation->id]);
        }
        $this->actingAs($admin)->get(route('story-questions.show', $generation))->assertInertia(fn (Assert $page) => $page->where('canAddToPackage', false));
        $this->post(route('assessments.questions.attach', $assessment), ['story_generation_id' => $generation->id])->assertStatus(422);
        $this->assertCount(0, $assessment->fresh()->questions);
    }

    public function test_admin_cannot_attach_archived_wrong_grade_or_replaced_questions(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        $this->actingAs($admin)->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[3]->id])->assertStatus(422);
        $questions[0]->update(['grade_level' => 9]);
        $this->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[0]->id])->assertStatus(422);
        $questions[0]->update(['grade_level' => 6, 'superseded_by_id' => $questions[1]->id]);
        $this->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[0]->id])->assertStatus(422);
    }

    public function test_admin_cannot_swap_a_published_question_for_a_draft(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        $assessment->update(['status' => AssessmentStatus::Published]);
        $assessment->questions()->attach($questions[2]->id, ['position' => 1, 'points' => 1]);
        $this->actingAs($admin)->post(route('assessments.questions.swap', $assessment), ['old_question_id' => $questions[2]->id, 'new_question_id' => $questions[0]->id])->assertStatus(422);
        $this->assertSame([$questions[2]->id], $assessment->fresh()->questions->pluck('id')->all());
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
    }

    public function test_manual_package_creation_rejects_draft_selection_for_admin_and_teacher(): void
    {
        [$admin, , $viewer, , $questions] = $this->scenario();
        $payload = ['title' => 'Paket Pilihan Draft', 'grade_level' => 6, 'duration_minutes' => 30, 'assessment_type' => 'regular', 'selection_mode' => 'manual', 'question_count' => 1, 'question_ids' => [$questions[0]->id], 'shuffle_questions' => false, 'shuffle_options' => false, 'show_navigation' => true, 'require_all_answers' => false];
        $this->actingAs($admin)->get(route('assessments.create'))->assertInertia(fn (Assert $page) => $page->where('questions', fn ($rows) => ! collect($rows)->contains('id', $questions[0]->id)));
        $this->post(route('assessments.store'), $payload)->assertSessionHasErrors('question_ids');
        $this->assertDatabaseMissing('assessments', ['title' => 'Paket Pilihan Draft']);
        $this->actingAs($viewer)->post(route('assessments.store'), [...$payload, 'title' => 'Paket Guru Ditolak'])->assertSessionHasErrors('question_ids');
        $this->assertDatabaseMissing('assessments', ['title' => 'Paket Guru Ditolak']);
    }

    public function test_adding_draft_to_published_package_is_rejected_without_changing_package_status(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        $assessment->update(['status' => AssessmentStatus::Published]);
        $this->actingAs($admin)->post(route('assessments.questions.attach', $assessment), ['question_id' => $questions[0]->id])->assertStatus(422);
        $this->assertCount(0, $assessment->fresh()->questions);
        $this->assertSame(AssessmentStatus::Published, $assessment->fresh()->status);
        $this->assertSame('draft', $questions[0]->fresh()->status->value);
    }

    public function test_private_draft_is_hidden_from_other_teachers_in_package_routes(): void
    {
        [$admin, , $viewer, $assessment, $questions] = $this->scenario();
        $assessment->questions()->attach($questions[0]->id, ['position' => 1, 'points' => 1]);
        $this->actingAs($viewer)->get(route('questions.show', $questions[0]))->assertNotFound();
        $this->get(route('assessments.show', $assessment))->assertNotFound();
        $this->get(route('assessments.preview', $assessment))->assertNotFound();
        $this->get(route('assessments.edit', $assessment))->assertNotFound();
        $this->actingAs($admin)->get(route('assessments.show', $assessment))->assertOk();
    }

    public function test_full_editor_updates_draft_in_unpublished_unused_package(): void
    {
        [, $teacher, , $assessment, $questions] = $this->scenario();
        $draft = $questions[0];
        $assessment->questions()->attach($draft->id, ['position' => 1, 'points' => 1]);
        $this->actingAs($teacher)->put(route('questions.update', $draft), ['subject_id' => $assessment->subject_id, 'competency_id' => $draft->competency_id, 'type' => 'single_choice', 'title' => 'Perbaikan draft', 'prompt' => 'Pertanyaan setelah diedit', 'difficulty' => 1, 'grade_level' => 6, 'options' => [['content' => 'A', 'is_correct' => true], ['content' => 'B', 'is_correct' => false]]])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('questions', ['revision_of_id' => $draft->id]);
        $this->assertSame($draft->id, $assessment->fresh()->questions->first()->id);
        $this->assertSame('Pertanyaan setelah diedit', $assessment->fresh()->questions->first()->prompt);
    }

    public function test_swap_to_already_attached_question_is_rejected_without_removing_original(): void
    {
        [$admin, , , $assessment, $questions] = $this->scenario();
        $second = $questions[2]->replicate();
        $second->prompt = 'Soal terbit kedua';
        $second->save();
        $assessment->questions()->attach($questions[2]->id, ['position' => 1, 'points' => 1]);
        $assessment->questions()->attach($second->id, ['position' => 2, 'points' => 1]);
        $this->actingAs($admin)->post(route('assessments.questions.swap', $assessment), ['old_question_id' => $questions[2]->id, 'new_question_id' => $second->id])->assertStatus(422);
        $this->assertSame([$questions[2]->id, $second->id], $assessment->fresh()->questions->pluck('id')->all());
    }
}
