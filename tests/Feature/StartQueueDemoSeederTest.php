<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\User;
use App\Services\AssessmentStartQueue;
use App\Services\ExamPacketService;
use Database\Seeders\StartQueueDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StartQueueDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_prepares_a_fresh_packet_then_waits_five_minutes_from_pressing_start(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(StartQueueDemoSeeder::class);
        $firstPacket = app(ExamPacketService::class)->packet(Assessment::sole());
        $this->seed(StartQueueDemoSeeder::class);
        $this->assertNotSame($firstPacket['descriptor']['hash'], app(ExamPacketService::class)->packet(Assessment::sole())['descriptor']['hash']);
        $this->assertSame(1202, User::count());
        $this->assertSame(1, Assessment::count());
        $this->assertSame(1, AssessmentSchedule::count());
        $schedule = AssessmentSchedule::sole();
        $student = User::where('student_identifier', '9911001201')->sole();
        $this->assertTrue($schedule->usesStartQueue());
        $this->assertNull(app(AssessmentStartQueue::class)->readyAt($schedule, $student->id));
        $this->actingAs($student)->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.queued_until', null)
                ->where('assessment.queued_at', null)
                ->has('packet.hash'));
        // Time spent preparing must not consume any of the five-minute queue.
        $this->travel(3)->minutes();
        $this->post(route('attempts.start', $schedule->assessment_id))
            ->assertRedirect(route('attempts.prepare', $schedule->assessment_id));
        $readyAt = app(AssessmentStartQueue::class)->readyAt($schedule, $student->id);
        $this->assertSame(300, (int) now()->diffInSeconds($readyAt));
        $joinedAt = app(AssessmentStartQueue::class)->joinedAt($schedule, $student->id);
        $this->assertTrue($joinedAt->equalTo(now()));
        $this->actingAs($student)->post(route('attempts.start', $schedule->assessment_id))
            ->assertRedirect(route('attempts.prepare', $schedule->assessment_id));
        $this->assertSame(0, Attempt::count());
        $this->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.queued_until', $readyAt->toISOString())
                ->where('assessment.queued_at', $joinedAt->toISOString()));

        $this->travelTo($joinedAt->addMinutes(2));
        $this->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.queued_at', $joinedAt->toISOString())
                ->where('assessment.queued_until', $readyAt->toISOString()));
        $this->travelTo($joinedAt->addMinutes(3));
        $this->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.queued_at', $joinedAt->toISOString())
                ->where('assessment.queued_until', $readyAt->toISOString()));
        $this->assertSame(0, Attempt::count());
        $this->travelTo($readyAt);
        $this->post(route('attempts.start', $schedule->assessment_id))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, Attempt::count());
        $this->assertTrue(Attempt::sole()->started_at->equalTo($readyAt));

        $oldAttempt = Attempt::sole();
        $oldSnapshot = $oldAttempt->questions->first()->pivot->snapshot;
        $this->seed(StartQueueDemoSeeder::class);
        $this->assertSame(0, Attempt::count());
        $this->assertSame(1, Attempt::withoutGlobalScope('current')->count());
        $this->assertNotNull($oldAttempt->fresh()->archived_at);
        $this->assertSame($oldSnapshot, $oldAttempt->fresh()->questions->first()->pivot->snapshot);
        $this->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('assessment.queued_until', null));
    }

    public function test_legacy_demo_ticket_keeps_its_progress_after_refresh(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(StartQueueDemoSeeder::class);
        $schedule = AssessmentSchedule::sole();
        $assessment = $schedule->assessment;
        $settings = $assessment->settings;
        unset($settings['local_demo_revision']);
        $assessment->update(['settings' => $settings]);
        $student = User::where('student_identifier', '9911001201')->sole();
        $readyAt = now()->addMinutes(10);
        Cache::put("assessment-start:ticket:{$schedule->id}:{$student->id}", $readyAt->timestamp, 3600);
        $joinedAt = now()->toISOString();
        foreach ([5, 6] as $minutes) {
            $this->travelTo($readyAt->copy()->subMinutes(10 - $minutes));
            $this->actingAs($student)->get(route('attempts.prepare', $schedule->assessment_id))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('assessment.queued_at', $joinedAt)
                    ->where('assessment.queued_until', $readyAt->toISOString()));
        }
    }

    public function test_demo_calendar_exception_is_never_applied_in_production(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(StartQueueDemoSeeder::class);
        $this->app->instance('env', 'production');
        $this->assertFalse(AssessmentSchedule::sole()->isSessionAvailable());
        $this->expectException(\RuntimeException::class);
        (new StartQueueDemoSeeder)->run();
    }
}
