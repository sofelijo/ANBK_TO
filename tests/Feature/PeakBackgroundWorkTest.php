<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\GenerateAttemptSummary;
use App\Jobs\GenerateQuestionVariants;
use App\Jobs\GenerateSchoolAssessmentAnalysis;
use App\Jobs\GenerateStoryQuestions;
use App\Jobs\GenerateStudentChatReply;
use App\Jobs\GradeAttempt;
use App\Jobs\ValidateQuestionQuality;
use App\Models\School;
use App\Models\User;
use App\Services\AdminSchoolDirectoryService;
use App\Services\AskaSchoolDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PeakBackgroundWorkTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_jobs_are_delayed_and_the_default_worker_pauses_before_reserving_jobs(): void
    {
        $this->at('2026-12-07 08:30:00');
        config(['queue.default' => 'sync']);
        foreach ([new GenerateAttemptSummary(1), new GenerateStudentChatReply(1, 1), new GenerateQuestionVariants(1),
            new GenerateStoryQuestions(1), new GenerateSchoolAssessmentAnalysis(1), new ValidateQuestionQuality(1)] as $job) {
            $this->assertTrue($job->delay->greaterThan('2026-12-07 12:30:00+07:00'));
            $this->assertTrue($job->delay->lessThanOrEqualTo('2026-12-07 12:35:00+07:00'));
            $this->assertSame('redis', $job->connection);
            $this->assertSame(2, $job->tries);
        }
        $this->assertFalse(Event::until(new Looping('redis', 'default')));
        $this->assertNull(Event::until(new Looping('redis', 'grading')));
        $grading = new GradeAttempt(1);
        $this->assertSame('grading', $grading->queue);
        $this->assertNull($grading->delay);

        $this->at('2026-12-07 12:30:00');
        $this->assertNull(Event::until(new Looping('redis', 'default')));
        $this->assertNull((new GenerateAttemptSummary(1))->delay);
    }

    public function test_aska_is_paused_before_any_room_or_attempt_query_and_resumes_after_sessions(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $student = User::factory()->create(['role' => UserRole::Student, 'grade_level' => 6, 'school_id' => $school->id]);
        $this->actingAs($student);
        $this->at('2026-12-09 10:30:00');
        DB::enableQueryLog();
        foreach ([['GET', route('student-chat.show')], ['POST', route('student-chat.messages.store')],
            ['GET', route('chat.messages.index', 99999)], ['POST', route('attempts.practice-chat', 'missing-attempt')]] as [$method, $url]) {
            DB::flushQueryLog();
            $this->json($method, $url, ['content' => 'Latihan TOA'])->assertStatus(423)->assertJsonPath('code', 'aska_peak_paused');
            $this->assertSame([], DB::getQueryLog());
        }
        DB::disableQueryLog();
        $this->get(route('student-chat.show'), ['X-Inertia' => 'true'])->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('access.restricted', ['aska' => 1]));
        $this->get(route('access.restricted', ['aska' => 1]))->assertStatus(423)->assertSee('Kembali ke try out');
        $this->get(route('assessments.index'))->assertOk();
        // The normal exam authorization/binding still handles these endpoints.
        $this->putJson(route('attempts.answers.batch', 'missing-attempt'), ['answers' => []])->assertNotFound();
        $this->postJson(route('attempts.submit', 'missing-attempt'))->assertNotFound();
        $this->at('2026-12-09 12:30:00');
        $this->get(route('student-chat.show'))->assertOk();
    }

    public function test_sync_and_image_polling_skip_work_without_database_or_http_calls_during_peak(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $this->at('2026-12-08 07:00:00');
        Http::fake();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame('deferred', app(AdminSchoolDirectoryService::class)->sync($school));
        foreach (['schools:sync-admin-directory', 'schools:sync-aska-directory', 'ai:poll-image-batches'] as $command) {
            $this->artisan($command)->expectsOutput('Pekerjaan non-ujian dijeda sampai pukul 12.30 WIB.')->assertSuccessful();
        }
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Http::assertNothingSent();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dijeda sampai pukul 12.30 WIB');
        app(AskaSchoolDirectory::class)->sync();
    }

    public function test_essential_scheduled_tasks_keep_running_while_background_tasks_skip_peak(): void
    {
        $this->at('2026-12-10 08:00:00');
        // Load scheduled commands through the console kernel.
        $this->artisan('schedule:list')->assertSuccessful();
        $events = app(Schedule::class)->events();
        foreach ($events as $event) {
            if (str_contains($event->command ?? '', 'attempts:submit-expired') || str_contains($event->command ?? '', 'attempts:retry-grading')) {
                $this->assertTrue($event->filtersPass($this->app));
            }
            if (str_contains($event->command ?? '', 'ai:poll-image-batches') || (str_contains($event->command ?? '', 'schools:sync-admin-directory') && $event->expression === '0 * * * *')) {
                $this->assertFalse($event->filtersPass($this->app));
            }
        }
    }

    public function test_inline_ai_generation_for_admin_is_paused_before_route_binding(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->at('2026-12-10 09:00:00');
        $this->actingAs($admin)->postJson(route('ai-questions.questions.generate-ai', 99999))
            ->assertStatus(423)->assertJsonPath('code', 'ai_peak_paused');
        $this->get(route('dashboard'))->assertOk();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Jakarta'));
    }
}
