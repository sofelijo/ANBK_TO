<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PrepareLiveTrafficDemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixture_has_ten_questions_and_separate_manual_account_without_changing_existing_users(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $original = $admin->fresh()->getAttributes();
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->artisan('toa:prepare-live-traffic')->assertExitCode(0);
        $this->assertSame($original, $admin->fresh()->getAttributes());
        $this->assertSame(1202, User::count());
        $assessment = Assessment::sole();
        $this->assertCount(10, $assessment->questions);
        $this->assertFalse($assessment->requiresSchoolSchedule());
        foreach ($assessment->questions as $question) {
            $this->assertCount(4, $question->options);
            $this->assertNotNull($question->pivot->snapshot);
        }
        $path = Storage::disk('local')->files('load-tests')[0];
        $fixture = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(1200, $fixture['students']);
        $this->assertNotContains($fixture['manual_student']['nisn'], array_column($fixture['students'], 'nisn'));
        $this->artisan('toa:prepare-live-traffic', ['--sessions-for' => Storage::disk('local')->path($path)])->assertExitCode(0);
        $withSessions = json_decode(Storage::disk('local')->get($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(config('session.cookie'), $withSessions['cookie_name']);
        $this->assertCount(1200, array_filter(array_column($withSessions['students'], 'cookie')));
        $this->assertArrayNotHasKey('cookie', $withSessions['manual_student']);
        $this->assertSame(1202, User::count());
        $this->post(route('student-login'), ['nisn' => $fixture['manual_student']['nisn'], 'password' => $fixture['password']])->assertSessionHasNoErrors();
        $this->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('packet.hash')->where('assessment.question_count', 10));
        $this->assertSame(0, Attempt::count());
    }

    public function test_production_requires_explicit_flag(): void
    {
        $this->app->instance('env', 'production');
        $this->artisan('toa:prepare-live-traffic')->assertExitCode(1);
        $this->assertSame(0, User::count());
    }
}
