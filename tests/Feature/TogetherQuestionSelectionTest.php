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
use App\Models\User;
use App\Services\AttemptQuestionSelector;
use App\Services\QuestionSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TogetherQuestionSelectionTest extends TestCase
{
    use RefreshDatabase;

    public static function selectionModes(): array
    {
        return array_map(fn ($mode) => [$mode], ['manual', 'automatic', 'competency', 'blueprint']);
    }

    #[DataProvider('selectionModes')]
    public function test_together_selection_uses_only_package_questions_and_frozen_snapshots(string $mode): void
    {
        [$admin, $student, $assessment, $first, $second] = $this->scenario();
        $assessment->update(['settings' => [...$assessment->settings, 'selection_mode' => $mode]]);
        $snapshot = app(QuestionSnapshotService::class)->forQuestion($assessment->questions->last());
        $second->update(['prompt' => 'Isi bank telah berubah setelah paket diterbitkan.']);
        $selected = app(AttemptQuestionSelector::class)->select($assessment, $student);
        $this->assertSame([$first->id, $second->id], $selected->modelKeys());
        $this->assertSame($snapshot, app(QuestionSnapshotService::class)->forQuestion($selected->last()));
        $this->assertSame(3.0, (float) $selected->last()->pivot->points);
    }

    public function test_new_students_receive_the_same_package_and_legacy_attempts_keep_their_questions(): void
    {
        [$admin, $student, $assessment, $first, $second, $old, $outside, $school] = $this->scenario();
        $other = User::factory()->create(['school_id' => $school->id, 'grade_level' => 6, 'role' => UserRole::Student]);
        $legacyStudent = User::factory()->create(['school_id' => $school->id, 'grade_level' => 6, 'role' => UserRole::Student]);
        $schedule = AssessmentSchedule::create([
            'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            'scheduled_date' => now()->format('Y-m-d'), 'session_number' => 1, 'student_count' => 3,
            'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addMinutes(90), 'created_by' => $admin->id,
        ]);
        $legacy = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'user_id' => $legacyStudent->id,
            'assessment_schedule_id' => $schedule->id, 'status' => 'in_progress', 'started_at' => now(), 'deadline_at' => now()->addHour(),
        ]);
        $legacy->questions()->attach($old->id, ['position' => 1, 'points' => 7, 'snapshot' => json_encode(app(QuestionSnapshotService::class)->build($old))]);
        $legacyBefore = DB::table('attempt_question')->where('attempt_id', $legacy->id)->get()->toJson();
        foreach ([$student, $other] as $current) {
            $this->actingAs($current)->post(route('attempts.start', $assessment))->assertSessionHasNoErrors()->assertRedirect();
            $attempt = Attempt::where('user_id', $current->id)->sole();
            $this->assertSame([$first->id, $second->id], $attempt->questions->modelKeys());
            $this->assertSame(3.0, (float) $attempt->questions->last()->pivot->points);
            $this->assertSame(app(QuestionSnapshotService::class)->forQuestion($assessment->questions->last()), app(QuestionSnapshotService::class)->forQuestion($attempt->questions->last()));
        }
        $this->actingAs($legacyStudent)->post(route('attempts.start', $assessment))->assertRedirect(route('attempts.show', $legacy->public_id));
        $this->assertSame($legacyBefore, DB::table('attempt_question')->where('attempt_id', $legacy->id)->get()->toJson());
    }

    public function test_creating_and_editing_automatic_together_packages_stores_only_the_selected_candidates(): void
    {
        [$admin] = $this->scenario();
        $payload = [
            'title' => 'Paket TOA tetap', 'grade_level' => 6, 'duration_minutes' => 45,
            'assessment_type' => 'together', 'selection_mode' => 'automatic', 'question_count' => 2,
            'shuffle_questions' => true, 'shuffle_options' => true, 'show_navigation' => true, 'require_all_answers' => false,
        ];
        $this->actingAs($admin)->post(route('assessments.store'), $payload)->assertSessionHasNoErrors();
        $assessment = Assessment::where('title', $payload['title'])->sole();
        $this->assertSame($assessment->questions->modelKeys(), $assessment->settings['candidate_question_ids']);
        $this->put(route('assessments.update', $assessment), [...$payload, 'title' => 'Paket TOA tetap diperbarui'])->assertSessionHasNoErrors();
        $assessment->refresh();
        $this->assertSame($assessment->questions->modelKeys(), $assessment->settings['candidate_question_ids']);
    }

    public function test_publish_reconciles_revision_ids_and_drops_outside_candidates(): void
    {
        [$admin, , $assessment, $first, $second, $old, $outside] = $this->scenario();
        $assessment->questions()->detach($second->id);
        $assessment->questions()->attach($old->id, ['position' => 2, 'points' => 3]);
        $assessment->update(['status' => AssessmentStatus::Draft]);
        $this->actingAs($admin)->post(route('assessments.publish', $assessment))->assertSessionHasNoErrors();
        $assessment->refresh();
        $this->assertSame([$first->id, $second->id], $assessment->questions->modelKeys());
        $this->assertSame($assessment->questions->modelKeys(), $assessment->settings['candidate_question_ids']);
    }

    public function test_repair_is_idempotent_and_preserves_regular_packages_and_attempt_data(): void
    {
        [$admin, $student, $assessment, $first, $second, $old, $outside] = $this->scenario();
        $regular = $assessment->replicate();
        $regular->settings = [...$assessment->settings, 'type' => 'regular'];
        $regular->save();
        $regularBefore = $regular->fresh()->getRawOriginal();
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'user_id' => $student->id,
            'status' => 'submitted', 'started_at' => now()->subHour(), 'submitted_at' => now(), 'score' => 7,
        ]);
        $attempt->questions()->attach($old->id, ['position' => 1, 'points' => 7, 'snapshot' => json_encode(app(QuestionSnapshotService::class)->build($old))]);
        $attempt->answers()->create(['question_id' => $old->id, 'response' => ['option_ids' => []], 'is_correct' => false]);
        $before = [];
        foreach (['attempts', 'attempt_question', 'attempt_answers', 'assessment_question'] as $table) {
            $before[$table] = DB::table($table)->get()->toJson();
        }
        $settingsBefore = $assessment->settings;
        $this->artisan('assessments:sync-together-question-pools')->assertSuccessful();
        $this->assertSame($settingsBefore, $assessment->fresh()->settings);
        $this->artisan('assessments:sync-together-question-pools --apply')->assertSuccessful();
        $assessment->refresh();
        $this->assertSame([$first->id, $second->id], $assessment->settings['candidate_question_ids']);
        $this->assertTrue($assessment->settings['shuffle_questions']);
        $this->assertSame($regularBefore, $regular->fresh()->getRawOriginal());
        foreach ($before as $table => $json) {
            $this->assertSame($json, DB::table($table)->get()->toJson());
        }
        $repaired = $assessment->getRawOriginal();
        $this->artisan('assessments:sync-together-question-pools --apply')->expectsOutputToContain('0 paket diselaraskan')->assertSuccessful();
        $this->assertSame($repaired, $assessment->fresh()->getRawOriginal());
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10000001']);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id, 'grade_level' => 6]);
        $competency = Competency::create(['code' => 'TOA-SET', 'name' => 'Bilangan', 'domain' => 'Numerasi', 'grade_level' => 6]);
        $questions = collect(['Soal pertama', 'Soal revisi terbaru', 'Soal versi lama', 'Soal di luar paket'])->map(function ($title) use ($admin, $competency) {
            $question = Question::create([
                'author_id' => $admin->id, 'competency_id' => $competency->id, 'title' => $title, 'prompt' => $title,
                'type' => 'single_choice', 'grade_level' => 6, 'difficulty' => 1, 'status' => QuestionStatus::Published,
            ]);
            $question->options()->createMany([
                ['label' => 'A', 'content' => 'Benar', 'is_correct' => true, 'position' => 1],
                ['label' => 'B', 'content' => 'Salah', 'is_correct' => false, 'position' => 2],
            ]);

            return $question;
        });
        [$first, $second, $old, $outside] = $questions->all();
        $old->update(['status' => QuestionStatus::Archived, 'superseded_by_id' => $second->id]);
        $second->update(['revision_of_id' => $old->id, 'version' => 2]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'title' => 'Paket TOA bersama', 'grade_level' => 6, 'duration_minutes' => 45,
            'status' => AssessmentStatus::Published, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
            'settings' => ['type' => 'together', 'selection_mode' => 'automatic', 'question_count' => 2,
                'candidate_question_ids' => [$first->id, $old->id, $outside->id], 'shuffle_questions' => true],
        ]);
        $assessment->questions()->attach([
            $first->id => ['position' => 1, 'points' => 1], $second->id => ['position' => 2, 'points' => 3],
        ]);
        app(QuestionSnapshotService::class)->snapshotAssessment($assessment);

        return [$admin, $student, $assessment, $first, $second, $old, $outside, $school];
    }
}
