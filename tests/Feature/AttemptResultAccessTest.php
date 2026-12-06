<?php

namespace Tests\Feature;

use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\User;
use App\Services\AttemptResultAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttemptResultAccessTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(string $status = 'submitted'): array
    {
        $this->travelTo(now()->startOfSecond());
        config(['result_access.releases_per_second' => 4]);
        $student = User::factory()->create(['role' => UserRole::Student, 'is_active' => true]);
        $assessment = Assessment::create(['created_by' => $student->id, 'title' => 'Simulasi Adaptif TOA',
            'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'published']);
        $attempt = $this->attempt($student, $assessment, $status);

        return [$student, $assessment, $attempt];
    }

    private function attempt(User $student, Assessment $assessment, string $status = 'submitted'): Attempt
    {
        return Attempt::create(['public_id' => (string) Str::uuid(), 'user_id' => $student->id,
            'assessment_id' => $assessment->id, 'status' => $status, 'score' => 7, 'max_score' => 10,
            'started_at' => now()->subMinutes(30), 'submitted_at' => $status === 'in_progress' ? null : now(),
            'grading_queued_at' => $status === 'in_progress' ? null : now(), 'duration_seconds' => 1800]);
    }

    public function test_processing_status_does_not_reserve_a_result_slot_or_change_the_receipt(): void
    {
        [$student, , $attempt] = $this->scenario('processing');
        $this->actingAs($student)->getJson(route('attempts.grading-status', $attempt->public_id))->assertOk()
            ->assertJsonPath('status', 'processing')->assertJsonPath('result_ready', false)
            ->assertJsonPath('result_available_at', null);
        $this->get(route('attempts.result', $attempt->public_id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Processing')->where('attempt.received_at', $attempt->submitted_at->toIso8601String())
            ->where('attempt.phase', 'grading'));
        $this->assertNull($attempt->fresh()->result_available_at);
        $this->assertNull(DB::table('result_access_queues')->value('next_available_at'));
    }

    public function test_admissions_are_persisted_and_spread_across_students_without_changing_grades(): void
    {
        [$student, $assessment, $first] = $this->scenario();
        $access = app(AttemptResultAccess::class);
        $before = $first->updated_at->toIso8601String();
        $this->assertTrue($access->status($first)['result_ready']);
        $slots = [$first->fresh()->result_available_at];
        for ($i = 0; $i < 8; $i++) {
            $nextStudent = User::factory()->create(['role' => UserRole::Student]);
            $next = $this->attempt($nextStudent, $assessment);
            $state = $access->status($next);
            $this->assertFalse($state['result_ready']);
            $slots[] = $next->fresh()->result_available_at;
        }
        foreach ($slots as $i => $slot) {
            $this->assertSame($i * 250, (int) $slots[0]->diffInMilliseconds($slot));
        }
        $this->assertSame($before, $first->fresh()->updated_at->toIso8601String());
        $this->assertSame('7.00', $first->fresh()->score);
        $this->assertSame(AttemptStatus::Submitted, $first->fresh()->status);
    }

    public function test_refresh_cache_reset_and_duplicate_requests_keep_the_same_result_slot(): void
    {
        [$student, $assessment, $attempt] = $this->scenario();
        $access = app(AttemptResultAccess::class);
        $access->status($attempt);
        $second = $this->attempt(User::factory()->create(['role' => UserRole::Student]), $assessment);
        $access->status($second);
        $slot = $second->fresh()->result_available_at->format('Y-m-d H:i:s.u');
        $next = DB::table('result_access_queues')->value('next_available_at');
        Cache::flush();
        $access->status($second->fresh());
        $this->assertSame($slot, $second->fresh()->result_available_at->format('Y-m-d H:i:s.u'));
        $this->assertSame($next, DB::table('result_access_queues')->value('next_available_at'));
    }

    public function test_direct_summary_and_details_urls_cannot_bypass_the_wait(): void
    {
        [$student, , $attempt] = $this->scenario();
        DB::table('result_access_queues')->where('id', 1)->update(['next_available_at' => now()->addSeconds(12)]);
        $this->actingAs($student)->getJson(route('attempts.grading-status', $attempt->public_id))->assertOk()
            ->assertJsonPath('status', 'submitted')->assertJsonPath('result_ready', false)
            ->assertJsonPath('result_after_seconds', 12);
        foreach (['attempts.result', 'attempts.result.details'] as $route) {
            $this->get(route($route, ['attempt' => $attempt->public_id, 'ready' => 1]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('Attempts/Processing')
                    ->where('attempt.phase', 'result_wait')->where('attempt.result_after_seconds', 12));
        }
        $this->travel(12)->seconds();
        $this->getJson(route('attempts.grading-status', $attempt->public_id))->assertJsonPath('result_ready', true);
        $this->get(route('attempts.result', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Result')->where('summaryOnly', true)->where('attempt.status', 'submitted'));
    }

    public function test_summary_only_reads_score_and_status_even_when_review_is_released(): void
    {
        [$student, $assessment, $attempt] = $this->scenario();
        $competency = Competency::create(['code' => 'TOA-SCORE', 'domain' => 'Literasi', 'name' => 'Literasi', 'grade_level' => 6]);
        $question = Question::create(['author_id' => $student->id, 'competency_id' => $competency->id,
            'type' => 'single_choice', 'status' => 'published', 'prompt' => 'SOAL RINCIAN TOA', 'explanation' => 'PEMBAHASAN TOA', 'grade_level' => 6, 'difficulty' => 1]);
        $question->options()->create(['label' => 'A', 'content' => 'Jawaban A', 'is_correct' => true, 'position' => 1]);
        $attempt->questions()->attach($question->id, ['position' => 1, 'points' => 1]);
        DB::enableQueryLog();
        $this->actingAs($student)->get(route('attempts.result', $attempt->public_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attempts/Result')->where('summaryOnly', true)
                ->where('attempt.score', '7.00')->where('questionReviews', [])->where('attempt.competency_results', [])
                ->where('attempt.recommendations', [])->missing('attempt.questions')->missing('attempt.answers')->missing('attempt.settings'))
            ->assertDontSee('SOAL RINCIAN TOA')->assertDontSee('PEMBAHASAN TOA');
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertFalse($queries->contains(fn ($query) => preg_match('/from ["`]?(attempt_answers|questions|competency_results|recommendations|assessment_schedules)/', $query['query'])));
        $this->get(route('attempts.result.details', $attempt->public_id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summaryOnly', false)->has('questionReviews', 1)->where('questionReviews.0.prompt', 'SOAL RINCIAN TOA'));
    }

    public function test_unauthorized_viewers_cannot_reserve_slots_or_read_results(): void
    {
        [, , $attempt] = $this->scenario();
        $other = User::factory()->create(['role' => UserRole::Student]);
        $this->actingAs($other);
        foreach (['attempts.result', 'attempts.result.details', 'attempts.grading-status'] as $route) {
            $this->get(route($route, $attempt->public_id))->assertNotFound();
        }
        $this->assertNull($attempt->fresh()->result_available_at);
        $this->assertNull(DB::table('result_access_queues')->value('next_available_at'));
    }

    public function test_older_results_without_receipt_timestamps_keep_their_scores_and_can_wait(): void
    {
        [$student, , $attempt] = $this->scenario();
        $attempt->update(['submitted_at' => null, 'grading_queued_at' => null]);
        DB::table('result_access_queues')->where('id', 1)->update(['next_available_at' => now()->addSeconds(10)]);
        $this->actingAs($student)->get(route('attempts.result', $attempt->public_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Attempts/Processing')
                ->where('attempt.received_at', null)->where('attempt.result_after_seconds', 10));
        $this->travel(10)->seconds();
        $this->get(route('attempts.result', $attempt->public_id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summaryOnly', true)->where('attempt.score', '7.00'));
        $this->assertNull($attempt->fresh()->submitted_at);
    }

    public function test_unfinished_attempt_redirects_to_exam_without_allocating_a_slot(): void
    {
        [$student, , $attempt] = $this->scenario('in_progress');
        foreach (['attempts.result', 'attempts.result.details'] as $route) {
            $this->actingAs($student)->get(route($route, $attempt->public_id))->assertRedirect(route('attempts.show', $attempt->public_id));
        }
        $this->assertNull(DB::table('result_access_queues')->value('next_available_at'));
    }
}
