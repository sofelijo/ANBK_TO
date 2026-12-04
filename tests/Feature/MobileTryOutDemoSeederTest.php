<?php

namespace Tests\Feature;

use App\Enums\QuestionType;
use App\Jobs\GradeAttempt;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\User;
use App\Services\QuestionScorer;
use Database\Seeders\MobileTryOutDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MobileTryOutDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_mixed_demo_can_be_started_answered_and_submitted_by_a_student(): void
    {
        $this->seed(MobileTryOutDemoSeeder::class);
        $assessment = Assessment::firstOrFail();
        $student = User::where('student_identifier', '9900002001')->firstOrFail();
        $questions = $assessment->questions()->with('options', 'competency.subject')->get();

        $this->assertTrue(Hash::check('ToaMobile2026!', $student->password));
        $this->assertCount(12, $questions);
        $bundles = $questions->whereNotNull('story_generation_id')->groupBy('story_generation_id');
        $this->assertCount(2, $bundles);
        foreach ($bundles as $bundle) {
            $this->assertCount(3, $bundle);
            $this->assertCount(1, $bundle->pluck('stimulus')->unique());
            $this->assertSame('Bahasa Indonesia', $bundle->first()->competency->subject->name);
        }
        $this->assertCount(6, $questions->whereNull('story_generation_id'));
        $this->assertCount(5, $questions->pluck('type')->unique());

        $this->post(route('student-login'), ['nisn' => '9900002001', 'password' => 'ToaMobile2026!'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('attempts.prepare', $assessment))->assertOk();
        $this->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::where('user_id', $student->id)->firstOrFail();
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Show')->has('attempt.questions', 12));

        foreach ($questions as $question) {
            $response = match ($question->type) {
                QuestionType::ShortAnswer => ['text' => $question->metadata['accepted_answers'][0]],
                QuestionType::Matching => ['matches' => collect($question->metadata['matching_pairs'])->pluck('right_id', 'left_id')->all()],
                QuestionType::CategoryMatrix => ['matrix_answers' => collect($question->metadata['matrix_rows'])->pluck('correct_column_id', 'id')->all()],
                default => ['option_ids' => $question->options->where('is_correct', true)->pluck('id')->all()],
            };
            $this->assertTrue(app(QuestionScorer::class)->isCorrect($question, $response));
            $this->putJson(route('attempts.answers.update', [$attempt->public_id, $question]), $response)->assertOk();
        }
        $this->assertDatabaseCount('attempt_answers', 12);
        Queue::fake();
        $this->post(route('attempts.submit', $attempt->public_id))->assertRedirect();
        Queue::assertPushed(GradeAttempt::class);
        $this->assertNotNull($attempt->fresh()->submitted_at);

        // A second demo must leave the previous package and its answers intact.
        $this->seed(MobileTryOutDemoSeeder::class);
        $this->assertDatabaseCount('assessments', 2);
        $this->assertDatabaseCount('attempt_answers', 12);
        $this->assertSame(10, User::where('email', 'like', 'siswa.demo.mobile.%@toa.local')->count());
    }

    public function test_demo_refuses_to_run_in_production(): void
    {
        $this->app->instance('env', 'production');
        $this->expectException(\RuntimeException::class);
        (new MobileTryOutDemoSeeder)->run();
    }
}
