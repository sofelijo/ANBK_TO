<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\AttemptQuestionSelector;
use App\Services\BundleQuestionSelector;
use App\Services\QuestionOrderService;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BundleQuestionOrderTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah Urutan TOA', 'npsn' => '10999444']);
        $teacher = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher]);
        $student = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 6]);
        $subject = Subject::create(['school_id' => $school->id, 'code' => 'MATH', 'name' => 'Matematika']);
        $competency = Competency::create(['school_id' => $school->id, 'subject_id' => $subject->id, 'code' => 'ORDER6', 'domain' => 'Numerasi', 'name' => 'Urutan bundle', 'grade_level' => 6]);
        $generations = collect(['story', 'story', 'direct'])->map(fn ($format, $i) => AiGeneration::create(['school_id' => $school->id, 'requested_by' => $teacher->id, 'type' => 'story_questions', 'status' => 'completed', 'provider' => 'manual', 'model' => 'manual', 'input_hash' => hash('sha256', 'order-'.$i), 'request_payload' => ['format' => $format]]));
        $questions = collect(['A1', 'B1', 'D1', 'A2', 'S1', 'B2', 'A3', 'D2'])->mapWithKeys(function ($label) use ($teacher, $competency, $generations) {
            $generation = match ($label[0]) {
                'A' => $generations[0], 'B' => $generations[1], 'D' => $generations[2], default => null
            };
            $question = Question::create(['author_id' => $teacher->id, 'competency_id' => $competency->id, 'story_generation_id' => $generation?->id, 'type' => 'single_choice', 'status' => 'published', 'prompt' => $label, 'difficulty' => 1, 'grade_level' => 6]);
            $question->options()->createMany([['label' => 'A', 'content' => 'Benar', 'is_correct' => true, 'position' => 1], ['label' => 'B', 'content' => 'Salah', 'is_correct' => false, 'position' => 2]]);

            return [$label => $question];
        });
        $assessment = Assessment::create(['created_by' => $teacher->id, 'subject_id' => $subject->id, 'title' => 'Paket Bundle TOA', 'grade_level' => 6, 'duration_minutes' => 30, 'status' => 'published', 'settings' => ['selection_mode' => 'manual', 'shuffle_questions' => true, 'shuffle_options' => true]]);
        foreach ($questions->values() as $position => $question) {
            $assessment->questions()->attach($question->id, ['position' => $position + 1, 'points' => 1]);
        }
        $groups = [[$questions['A1']->id, $questions['A2']->id, $questions['A3']->id], [$questions['B1']->id, $questions['B2']->id]];

        return [$teacher, $student, $assessment, $questions, $groups];
    }

    private function assertGroups(array $ids, array $groups): void
    {
        foreach ($groups as $group) {
            $start = array_search($group[0], $ids, true);
            $this->assertNotFalse($start);
            $this->assertSame($group, array_slice($ids, $start, count($group)));
        }
    }

    public function test_shuffle_keeps_bundles_contiguous_and_ordered_and_direct_questions_independent(): void
    {
        [, , $assessment, $questions, $groups] = $this->scenario();
        $order = app(QuestionOrderService::class);
        $original = $assessment->questions;
        $permutations = [];
        $separatedDirect = false;
        for ($i = 0; $i < 20; $i++) {
            $ids = $order->shuffle($original, 'student-'.$i)->pluck('id')->all();
            $this->assertGroups($ids, $groups);
            $this->assertEqualsCanonicalizing($original->pluck('id')->all(), $ids);
            $this->assertSame($ids, $order->shuffle($original, 'student-'.$i)->pluck('id')->all());
            $permutations[] = implode(',', $ids);
            $separatedDirect = $separatedDirect || abs(array_search($questions['D1']->id, $ids) - array_search($questions['D2']->id, $ids)) > 1;
        }
        $this->assertGreaterThan(1, count(array_unique($permutations)));
        $this->assertTrue($separatedDirect);
        $this->assertSame($questions->pluck('id')->values()->all(), $assessment->fresh()->questions->pluck('id')->all());
    }

    public function test_student_attempt_and_refresh_preserve_bundle_order(): void
    {
        [, $student, $assessment, , $groups] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::firstOrFail();
        $firstOrder = app(QuestionOrderService::class)->shuffle($attempt->questions, $attempt->public_id)->pluck('id')->all();
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page->where('attempt.questions', function ($rows) use ($groups, $firstOrder) {
            $ids = collect($rows)->pluck('id')->all();
            $this->assertGroups($ids, $groups);

            return $ids === $firstOrder;
        }));
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page->where('attempt.questions', fn ($rows) => collect($rows)->pluck('id')->all() === $firstOrder));
    }

    public function test_preview_uses_the_same_grouping_and_disabled_shuffle_preserves_package_order(): void
    {
        [$teacher, , $assessment, $questions, $groups] = $this->scenario();
        $start = $this->actingAs($teacher)->get(route('assessments.preview', $assessment))->assertInertia(fn (Assert $page) => $page->where('attempt.questions', function ($rows) use ($groups) {
            $this->assertGroups(collect($rows)->pluck('id')->all(), $groups);

            return true;
        }));
        $originalOrder = collect($start->viewData('page')['props']['attempt']['questions'])->pluck('id')->all();
        $assessment->update(['settings' => ['shuffle_questions' => false]]);
        $this->get(route('assessments.preview', $assessment))->assertInertia(fn (Assert $page) => $page->where('attempt.questions', fn ($rows) => collect($rows)->pluck('id')->all() === $originalOrder));
        $this->get(route('assessments.preview', ['assessment' => $assessment, 'restart' => 1]))->assertInertia(fn (Assert $page) => $page->where('attempt.questions', fn ($rows) => collect($rows)->pluck('id')->all() === $questions->pluck('id')->values()->all()));
    }

    public function test_legacy_snapshots_without_bundle_fields_still_keep_bundles_together(): void
    {
        [, , $assessment, , $groups] = $this->scenario();
        $snapshots = app(QuestionSnapshotService::class);
        foreach ($assessment->questions as $question) {
            $snapshot = $snapshots->build($question);
            unset($snapshot['story_generation_id'], $snapshot['generation_format']);
            $assessment->questions()->updateExistingPivot($question->id, ['snapshot' => $snapshot]);
        }
        $ids = app(QuestionOrderService::class)->shuffle($assessment->fresh()->questions, 'legacy')->pluck('id')->all();
        $this->assertGroups($ids, $groups);
    }

    public function test_automatic_attempts_select_complete_bundles_and_keep_their_authored_order(): void
    {
        [, $student, $assessment, $questions, $groups] = $this->scenario();
        $assessment->update(['settings' => ['selection_mode' => 'automatic', 'question_count' => 6,
            'candidate_question_ids' => $questions->pluck('id')->values()->all()]]);
        for ($i = 0; $i < 12; $i++) {
            $selected = app(AttemptQuestionSelector::class)->select($assessment, $student);
            $this->assertCount(6, $selected);
            foreach ($groups as $group) {
                $ids = $selected->pluck('id')->all();
                $members = array_intersect($group, $ids);
                $this->assertTrue(count($members) === 0 || count($members) === count($group));
                if ($members !== []) {
                    $this->assertGroups($ids, [$group]);
                }
            }
        }
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertSessionHasNoErrors();
        $this->assertSame(6, Attempt::sole()->questions()->count());
    }

    public function test_partial_legacy_bundles_in_candidate_pool_are_not_selected(): void
    {
        [, $student, $assessment, $questions] = $this->scenario();
        $ids = $questions->except('A3')->pluck('id')->values()->all();
        $assessment->update(['settings' => ['selection_mode' => 'automatic', 'question_count' => 5, 'candidate_question_ids' => $ids]]);
        $selected = app(AttemptQuestionSelector::class)->select($assessment, $student);
        $this->assertCount(5, $selected);
        $this->assertEmpty($selected->pluck('id')->intersect([$questions['A1']->id, $questions['A2']->id]));
    }

    public function test_blueprint_quotas_are_met_across_a_whole_bundle_and_impossible_totals_are_rejected(): void
    {
        [, , , $questions, $groups] = $this->scenario();
        $questions['A2']->update(['difficulty' => 2]);
        $candidates = new Collection([$questions['A3'], $questions['A2'], $questions['A1']]);
        $rows = [
            ['competency_id' => $questions['A1']->competency_id, 'type' => 'single_choice', 'difficulty' => 1, 'count' => 2],
            ['competency_id' => $questions['A1']->competency_id, 'type' => 'single_choice', 'difficulty' => 2, 'count' => 1],
        ];
        $selected = app(BundleQuestionSelector::class)->select($candidates, 3, $rows, 'blueprint');
        $this->assertSame($groups[0], $selected->pluck('id')->all());
        $this->expectException(ValidationException::class);
        app(BundleQuestionSelector::class)->select($candidates, 2);
    }

    public function test_automatic_package_creation_does_not_cut_a_bundle_to_reach_the_target(): void
    {
        [$teacher, , , , $groups] = $this->scenario();
        $this->actingAs($teacher)->post(route('assessments.store'), [
            'title' => 'Paket Bundel Utuh', 'grade_level' => 6, 'duration_minutes' => 30,
            'assessment_type' => 'regular', 'selection_mode' => 'automatic', 'question_count' => 6,
            'shuffle_questions' => true, 'shuffle_options' => false, 'show_navigation' => true, 'require_all_answers' => false,
        ])->assertSessionHasNoErrors();
        $ids = Assessment::where('title', 'Paket Bundel Utuh')->sole()->questions->pluck('id')->all();
        $this->assertCount(6, $ids);
        foreach ($groups as $group) {
            $count = count(array_intersect($group, $ids));
            $this->assertTrue($count === 0 || $count === count($group));
            if ($count > 0) {
                $this->assertGroups($ids, [$group]);
            }
        }
    }
}
