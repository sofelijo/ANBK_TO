<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\ApplicationSetting;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\AuditLog;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use App\Services\AssessmentScheduleCapacityService;
use App\Services\AssessmentSpecialDayService;
use App\Services\AssessmentStartQueue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssessmentScheduleWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_special_day_overrides_overlapping_package_dates_for_admin_and_operator_bookings(): void
    {
        [$operator, $math] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00'));
        $math->update(['title' => 'MTK A', 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-15']);
        $indonesian = $math->replicate();
        $indonesian->title = 'Indonesia A';
        $indonesian->save();
        $admin = User::findOrFail($math->created_by);
        $days = [['date' => '2026-12-07', 'assessment_ids' => [$math->id]]];
        $this->actingAs($admin)->patch(route('schedules.special-days.update'), ['special_days' => $days])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($days, app(AssessmentSpecialDayService::class)->days());
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment_special_days.updated']);
        foreach ([$admin, $operator] as $user) {
            $this->actingAs($user)->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
                ->where('specialDays', $days));
            $this->post(route('schedules.store'), [
                'assessment_id' => $indonesian->id, 'school_npsn' => '22222222',
                'scheduled_date' => '2026-12-07', 'session_number' => 1, 'student_count' => 1,
            ])->assertSessionHasErrors('scheduled_date');
        }
        $this->assertDatabaseCount('assessment_schedules', 0);
        $booking = ['school_npsn' => '22222222', 'session_number' => 1, 'student_count' => 1];
        $this->actingAs($operator)->post(route('schedules.store'), $booking + [
            'assessment_id' => $math->id, 'scheduled_date' => '2026-12-07',
        ])->assertSessionHasNoErrors();
        $this->post(route('schedules.store'), $booking + [
            'assessment_id' => $indonesian->id, 'scheduled_date' => '2026-12-08',
        ])->assertSessionHasNoErrors();
        // Being selected for a special day does not extend the package period.
        $math->update(['ends_at' => '2026-12-06']);
        $this->post(route('schedules.store'), array_merge($booking, [
            'assessment_id' => $math->id, 'scheduled_date' => '2026-12-07', 'session_number' => 2,
        ]))->assertSessionHasErrors('scheduled_date');
        $this->assertDatabaseCount('assessment_schedules', 2);
    }

    public function test_special_days_support_multiple_packages_and_removal(): void
    {
        [$operator, $assessment] = $this->scenario();
        $other = $assessment->replicate();
        $other->save();
        $admin = User::findOrFail($assessment->created_by);
        $days = [['date' => '2026-12-07', 'assessment_ids' => [$assessment->id, $other->id]],
            ['date' => '2026-12-08', 'assessment_ids' => [$other->id]]];
        $this->actingAs($admin)->patch(route('schedules.special-days.update'), ['special_days' => $days])
            ->assertSessionHasNoErrors();
        $service = app(AssessmentSpecialDayService::class);
        $this->assertNull($service->unavailableReason('2026-12-07', $assessment->id));
        $this->assertNull($service->unavailableReason('2026-12-07', $other->id));
        $this->assertNotNull($service->unavailableReason('2026-12-08', $assessment->id));
        $this->actingAs($operator)->patch(route('schedules.special-days.update'), ['special_days' => []])->assertForbidden();
        $this->assertSame($days, $service->days());
        $this->actingAs($admin)->patch(route('schedules.special-days.update'), ['special_days' => []])
            ->assertSessionHasNoErrors();
        $this->assertSame([], $service->days());
        $this->assertNull($service->unavailableReason('2026-12-08', $assessment->id));
    }

    public function test_special_days_reject_invalid_dates_and_packages_without_changing_settings(): void
    {
        [, $assessment] = $this->scenario();
        $this->actingAs(User::findOrFail($assessment->created_by));
        $day = ['date' => '2026-12-07', 'assessment_ids' => [$assessment->id]];
        $individual = $assessment->replicate();
        $individual->settings = ['type' => 'individual'];
        $individual->save();
        foreach ([
            [[array_merge($day, ['date' => '2026-02-30'])], 'special_days.0.date'],
            [[$day, $day], 'special_days.0.date'],
            [[array_merge($day, ['assessment_ids' => []])], 'special_days.0.assessment_ids'],
            [[array_merge($day, ['assessment_ids' => [999999]])], 'special_days.0.assessment_ids.0'],
            [[array_merge($day, ['assessment_ids' => [$individual->id]])], 'special_days.0.assessment_ids.0'],
        ] as [$days, $error]) {
            $this->patch(route('schedules.special-days.update'), ['special_days' => $days])->assertSessionHasErrors($error);
            $this->assertSame([], app(AssessmentSpecialDayService::class)->days());
        }
    }

    public function test_special_days_reject_conflicting_bookings_and_preserve_them(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 10:00'));
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 20);
        $other = $assessment->replicate();
        $other->save();
        $this->actingAs(User::findOrFail($assessment->created_by))
            ->patch(route('schedules.special-days.update'), ['special_days' => [
                ['date' => $schedule->scheduled_date->format('Y-m-d'), 'assessment_ids' => [$other->id]],
            ]])->assertSessionHasErrors('special_days');
        $this->assertSame([], app(AssessmentSpecialDayService::class)->days());
        $this->assertSame(20, $schedule->fresh()->student_count);
        $this->assertDatabaseCount('assessment_schedules', 1);
    }

    public function test_admin_can_remove_part_of_a_school_booking_then_remove_all_remaining_quota(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 10:00'));
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 16);
        $other = $this->capacityBooking($assessment, $operator, '33333333', 10);
        $this->actingAs(User::findOrFail($assessment->created_by))
            ->delete(route('schedules.destroy', $schedule), ['student_count' => 6])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(10, $schedule->fresh()->student_count);
        $this->assertSame(10, $other->fresh()->student_count);
        $this->assertDatabaseHas('audit_logs', ['action' => 'assessment_schedule.quota_removed', 'auditable_id' => $schedule->id]);
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('sessionUsage.2026-08-11.1', 20)
            ->where('schedules.0.session_student_count', 20));
        $this->delete(route('schedules.destroy', $schedule), ['student_count' => 10])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($schedule);
        $this->assertModelExists($other);
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('sessionUsage.2026-08-11.1', 10));
    }

    public function test_quota_removal_validates_amount_and_is_restricted_to_admin(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 10:00'));
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 16);
        $this->actingAs($operator)->delete(route('schedules.destroy', $schedule), ['student_count' => 6])->assertForbidden();
        $this->actingAs(User::findOrFail($assessment->created_by));
        foreach ([0, -1, 17, 1.5, 'abc', null] as $count) {
            $this->delete(route('schedules.destroy', $schedule), ['student_count' => $count])->assertSessionHasErrors('student_count');
            $this->assertSame(16, $schedule->fresh()->student_count);
        }
        // The operator's existing full cancellation flow still works.
        $this->actingAs($operator)->delete(route('schedules.destroy', $schedule))->assertSessionHasNoErrors();
        $this->assertModelMissing($schedule);
    }

    public function test_partial_removal_protects_started_participants_and_full_cancellation_keeps_attempts(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:30'));
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 16);
        $secondStudent = User::query()->where('school_id', $student->school_id)
            ->where('role', UserRole::Student)->where('id', '!=', $student->id)->firstOrFail();
        foreach ([$student, $secondStudent] as $participant) {
            $this->actingAs($participant)->post(route('attempts.start', $assessment))->assertSessionHasNoErrors();
        }
        $this->assertSame(2, $schedule->attempts()->count());
        $this->actingAs(User::findOrFail($assessment->created_by))
            ->delete(route('schedules.destroy', $schedule), ['student_count' => 15])->assertSessionHasErrors('student_count');
        $this->assertSame(16, $schedule->fresh()->student_count);
        $this->delete(route('schedules.destroy', $schedule), ['student_count' => 14])->assertSessionHasNoErrors();
        $this->assertSame(2, $schedule->fresh()->student_count);
        $this->delete(route('schedules.destroy', $schedule), ['student_count' => 2])->assertSessionHasNoErrors();
        $this->assertModelMissing($schedule);
        $this->assertDatabaseCount('attempts', 2);
        $this->assertSame(2, Attempt::query()->whereNull('assessment_schedule_id')->count());
    }

    public static function scheduledStartTimes(): array
    {
        return [
            ['06:30:00', 5400],
            ['07:00:00', 5400],
            ['07:15:00', 4500],
            ['07:30:00', 3600],
            ['08:00:00', 1800],
            ['08:30:00', null],
        ];
    }

    #[DataProvider('scheduledStartTimes')]
    public function test_scheduled_attempt_uses_the_shorter_of_package_duration_and_remaining_session(string $time, ?int $expectedSeconds): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $assessment->update(['duration_minutes' => 90]);
        $this->travelTo(CarbonImmutable::parse("2026-08-11 {$time}"));
        $this->capacityBooking($assessment, $operator, '22222222', 20, ['ends_at' => '2026-08-11 08:30']);
        $this->actingAs($student);
        if ($expectedSeconds === null) {
            $this->post(route('attempts.start', $assessment))->assertForbidden();
            $this->assertDatabaseCount('attempts', 0);

            return;
        }

        $this->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.start_deadline', CarbonImmutable::parse('2026-08-11 08:30')->toISOString())
                ->where('assessment.session_limited', true));
        $this->post(route('attempts.start', $assessment))->assertRedirect();
        $this->get(route('attempts.show', Attempt::sole()->public_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('attempt.remaining_seconds', $expectedSeconds));
    }

    public function test_late_student_waits_for_next_valid_booking_of_the_same_school_and_package(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 08:00:01'));
        $this->capacityBooking($assessment, $operator, '22222222', 20, ['ends_at' => '2026-08-11 08:30']);
        $next = $this->capacityBooking($assessment, $operator, '22222222', 20, [
            'session_number' => 2, 'starts_at' => '2026-08-11 09:00', 'ends_at' => '2026-08-11 11:00',
        ]);
        // Earlier bookings at other schools and for other packages are irrelevant.
        $this->capacityBooking($assessment, $operator, '33333333', 1, [
            'session_number' => 2, 'starts_at' => '2026-08-11 08:40', 'ends_at' => '2026-08-11 10:40',
        ]);
        $other = $assessment->replicate();
        $other->save();
        $this->capacityBooking($other, $operator, '22222222', 1, [
            'session_number' => 2, 'starts_at' => '2026-08-11 08:35', 'ends_at' => '2026-08-11 10:35',
        ]);
        $this->actingAs($student)->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.start_window.can_start', false)
                ->where('assessment.start_window.minimum_minutes', 30)
                ->where('assessment.start_window.next_schedule.id', $next->id)
                ->where('packet', null));
        $this->get(route('assessments.index'))->assertInertia(fn (Assert $page) => $page
            ->where('assessments', fn ($rows) => collect($rows)->firstWhere('id', $assessment->id)['start_window']['next_schedule']['id'] === $next->id));
        $this->post(route('attempts.start', $assessment))->assertRedirect(route('attempts.prepare', $assessment));
        $this->assertDatabaseCount('attempts', 0);
        $this->travelTo(CarbonImmutable::parse('2026-08-11 09:00'));
        $this->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('assessment.start_window.can_start', true));
        $this->post(route('attempts.start', $assessment))->assertRedirect();
        $this->assertSame($next->id, Attempt::sole()->assessment_schedule_id);
    }

    public function test_late_session_without_next_booking_has_no_countdown_and_existing_attempt_can_continue(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:00'));
        $this->capacityBooking($assessment, $operator, '22222222', 20, ['ends_at' => '2026-08-11 08:30']);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $lateStudent = $this->user($student->school, 'Peserta Terlambat', 'late@toa.local', UserRole::Student);
        $this->travelTo(CarbonImmutable::parse('2026-08-11 08:15'));
        $this->actingAs($lateStudent)->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.start_window.can_start', false)
                ->where('assessment.start_window.next_schedule', null));
        $this->post(route('attempts.start', $assessment))->assertRedirect(route('attempts.prepare', $assessment));
        $this->actingAs($student)->get(route('attempts.prepare', $assessment))->assertRedirect(route('attempts.show', $attempt->public_id));
        $this->get(route('attempts.show', $attempt->public_id))->assertOk();
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_large_session_queues_starts_without_starting_the_exam_clock(): void
    {
        [$operator, $assessment, $student, $otherSchoolStudent] = $this->scenario();
        $assessment->update(['duration_minutes' => 90]);
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:30'));
        $window = ['ends_at' => '2026-08-11 08:30'];
        $this->capacityBooking($assessment, $operator, $student->school->npsn, 600, $window);
        $this->capacityBooking($assessment, $operator, $otherSchoolStudent->school->npsn, 600, $window);
        $queued = $this->user($student->school, 'Peserta Antrean', 'antrean@toa.local', UserRole::Student);

        $third = $this->user($student->school, 'Peserta Ketiga', 'ketiga@toa.local', UserRole::Student);
        $fourth = $this->user($student->school, 'Peserta Keempat', 'keempat@toa.local', UserRole::Student);
        foreach ([$student, $otherSchoolStudent, $third, $fourth] as $first) {
            $this->actingAs($first)->post(route('attempts.start', $assessment))->assertRedirect();
        }
        $this->actingAs($queued)->post(route('attempts.start', $assessment))
            ->assertRedirect(route('attempts.prepare', $assessment));
        $this->assertDatabaseCount('attempts', 4);

        $readyAt = CarbonImmutable::parse('2026-08-11 06:30:01');
        $this->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('assessment.queued_until', $readyAt->toISOString()));
        $this->post(route('attempts.start', $assessment))->assertRedirect(route('attempts.prepare', $assessment));
        $this->assertDatabaseCount('attempts', 4);

        $this->travelTo($readyAt);
        $this->post(route('attempts.start', $assessment))->assertSessionHasNoErrors()->assertRedirect();
        $attempt = Attempt::where('user_id', $queued->id)->sole();
        $this->assertSame($readyAt->toIso8601String(), $attempt->started_at->toIso8601String());
        $this->assertSame(5400, (int) $attempt->started_at->diffInSeconds($attempt->expiresAt()));
    }

    public function test_faster_queue_preserves_tickets_and_reservations_from_the_old_rate(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:30'));
        $schedule = $this->capacityBooking($assessment, $operator, $student->school->npsn, 1200);
        $slot = 'assessment-start:2026-08-11:'.$schedule->session_number;
        Cache::put($slot.':next', now()->addMinute()->timestamp * 2, 3600);
        $queue = app(AssessmentStartQueue::class);
        $readyAt = $queue->join($schedule, $student->id);
        $this->assertSame(60, (int) now()->diffInSeconds($readyAt));
        $this->travel(10)->seconds();
        $this->assertTrue($queue->join($schedule, $student->id)->equalTo($readyAt));
        $this->assertSame($readyAt->timestamp * 4 + 1, Cache::get($slot.':next:240'));
    }

    public function test_preparation_does_not_start_attempt_or_expose_questions_and_explains_start_deadline(): void
    {
        [$operator, $assessment, $student, $otherStudent] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:03'));
        AssessmentSchedule::create([
            'assessment_id' => $assessment->id,
            'school_npsn' => $operator->school->npsn,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 20,
            'starts_at' => '2026-08-11 06:30',
            'ends_at' => '2026-08-11 09:00',
            'created_by' => $operator->id,
        ]);
        $assessment->update(['duration_minutes' => 90]);

        $this->actingAs($student)->get(route('attempts.prepare', $assessment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Prepare')
                ->where('assessment.id', $assessment->id)
                ->where('assessment.duration_minutes', 90)
                ->where('assessment.question_count', 1)
                ->where('assessment.start_deadline', CarbonImmutable::parse('2026-08-11 09:00')->toISOString())
                ->missing('questions'));
        $this->assertDatabaseCount('attempts', 0);
        $this->actingAs($otherStudent)->get(route('attempts.prepare', $assessment))->assertForbidden();
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $this->assertSame(5400, (int) now()->diffInSeconds($attempt->expiresAt()));
        $this->get(route('attempts.prepare', $assessment))->assertRedirect(route('attempts.show', $attempt->public_id));
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_student_assessment_list_prioritizes_current_then_upcoming_sessions_over_expired_sessions(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:00'));
        $schedules = [];
        foreach ([
            ['2026-08-10', 4, '14:00', '16:30'],
            ['2026-08-11', 2, '09:00', '11:30'],
            ['2026-08-11', 1, '06:30', '09:00'],
        ] as [$date, $session, $start, $end]) {
            $schedules[] = AssessmentSchedule::create([
                'assessment_id' => $assessment->id,
                'school_npsn' => $operator->school->npsn,
                'scheduled_date' => $date,
                'session_number' => $session,
                'student_count' => 20,
                'starts_at' => "$date $start",
                'ends_at' => "$date $end",
                'created_by' => $operator->id,
            ]);
        }

        $this->actingAs($student)->get(route('assessments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessments.0.schedules.0.id', $schedules[2]->id)
                ->where('assessments.0.schedules.1.id', $schedules[1]->id)
                ->where('assessments.0.schedules.2.id', $schedules[0]->id));

        $this->travelTo(CarbonImmutable::parse('2026-08-11 09:00'));
        $this->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessments.0.schedules.0.id', $schedules[1]->id));

        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:00'));
        $this->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessments.0.schedules.0.id', $schedules[2]->id));
    }

    public static function bookingTimes(): array
    {
        return [
            ['13:59:59', true], ['14:00:00', true], ['15:15:00', true],
            ['16:29:59', true], ['16:30:00', false], ['17:00:00', false],
        ];
    }

    #[DataProvider('bookingTimes')]
    public function test_session_can_be_booked_until_its_end_time(string $time, bool $allowed): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse("2026-08-11 {$time}"));
        $response = $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11',
            'session_number' => 4, 'student_count' => 20,
        ]);
        if ($allowed) {
            $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseCount('assessment_schedules', 1);
            $this->assertSame('16:30', AssessmentSchedule::sole()->ends_at->format('H:i'));
        } else {
            $response->assertSessionHasErrors(['session_number' => 'Sesi yang dipilih sudah berakhir.']);
            $this->assertDatabaseCount('assessment_schedules', 0);
        }
    }

    public function test_booking_an_ongoing_session_gives_students_only_the_remaining_time(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 15:15'));
        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11',
            'session_number' => 4, 'student_count' => 20,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $this->assertSame('2026-08-11 16:30', $attempt->expiresAt()->format('Y-m-d H:i'));
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('attempt.remaining_seconds', 4500));
    }

    public function test_operator_can_book_different_assessments_in_the_same_session_but_not_duplicate_a_booking(): void
    {
        [$manager, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($manager)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'school_npsn' => '99999999',
            'scheduled_date' => '2026-08-11',
            'session_number' => 4,
            'student_count' => 20,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $schedule = AssessmentSchedule::firstOrFail();
        $this->assertSame('22222222', $schedule->school_npsn);
        $this->assertSame('2026-08-11 14:00', $schedule->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-08-11 16:30', $schedule->ends_at->format('Y-m-d H:i'));

        $otherAssessment = $assessment->replicate();
        $otherAssessment->title = 'Paket Kedua';
        $otherAssessment->save();

        $this->actingAs($manager)->post(route('schedules.store'), [
            'assessment_id' => $otherAssessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 4,
            'student_count' => 20,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('assessment_schedules', 2);
        $this->actingAs($manager)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('scheduleSummaries', 2)
                ->where('sessionUsage.2026-08-11.4', 40)
                ->where('schedules.0.session_student_count', 40)
                ->where('schedules.1.session_student_count', 40));

        foreach ([$assessment, $otherAssessment] as $bookedAssessment) {
            $this->actingAs($manager)->post(route('schedules.store'), [
                'assessment_id' => $bookedAssessment->id,
                'scheduled_date' => '2026-08-11',
                'session_number' => 4,
                'student_count' => 20,
            ])->assertSessionHasErrors('session_number');
        }
        $this->assertDatabaseCount('assessment_schedules', 2);

        $this->actingAs($manager)->post(route('schedules.store'), [
            'assessment_id' => $otherAssessment->id,
            'scheduled_date' => '2026-08-15',
            'session_number' => 2,
            'student_count' => 20,
        ])->assertSessionHasErrors('scheduled_date');
    }

    public function test_different_assessments_booked_by_the_same_school_share_session_capacity(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        ApplicationSetting::query()->updateOrCreate(
            ['key' => AssessmentScheduleCapacityService::SETTINGS_KEY],
            ['value' => '40'],
        );
        $booking = ['scheduled_date' => '2026-08-11', 'session_number' => 2, 'student_count' => 20];
        $this->actingAs($operator)->post(route('schedules.store'), $booking + [
            'assessment_id' => $assessment->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $otherAssessment = $assessment->replicate();
        $otherAssessment->title = 'Paket B. Indonesia A';
        $otherAssessment->save();
        $this->post(route('schedules.store'), array_merge($booking, [
            'assessment_id' => $otherAssessment->id, 'student_count' => 21,
        ]))->assertSessionHasErrors('student_count');
        $this->assertDatabaseCount('assessment_schedules', 1);
        $this->post(route('schedules.store'), $booking + [
            'assessment_id' => $otherAssessment->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('assessment_schedules', 2);
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('sessionUsage.2026-08-11.2', 40)
            ->where('schedules.0.session_student_remaining', 0)
            ->where('schedules.1.session_student_remaining', 0));
    }

    public function test_admin_without_a_school_can_manage_schedules_for_any_npsn(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Global',
            'email' => 'admin-global-schedule@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($admin)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'school_npsn' => '87654321',
            'scheduled_date' => '2026-08-12',
            'session_number' => 2,
            'student_count' => 25,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $schedule = AssessmentSchedule::firstOrFail();
        $this->assertSame('87654321', $schedule->school_npsn);

        $this->actingAs($admin)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canChooseNpsn', true)
                ->where('schoolNpsn', '')
                ->has('schedules', 1)
                ->where('schedules.0.scheduled_date', '2026-08-12')
                ->where('schedules.0.school_npsn', '87654321'));

        $this->actingAs($operator)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canChooseNpsn', false)
                ->where('schoolNpsn', '22222222')
                ->has('schedules', 0));

        $this->actingAs($operator)->delete(route('schedules.destroy', $schedule))->assertNotFound();
        $this->actingAs($admin)->delete(route('schedules.destroy', $schedule))->assertRedirect();
        $this->assertDatabaseCount('assessment_schedules', 0);
    }

    public function test_admin_must_enter_an_eight_digit_npsn(): void
    {
        [, $assessment] = $this->scenario();
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Global',
            'email' => 'admin-global-validation@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($admin)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'school_npsn' => '123',
            'scheduled_date' => '2026-08-12',
            'session_number' => 2,
            'student_count' => 25,
        ])->assertSessionHasErrors('school_npsn');

        $this->assertDatabaseCount('assessment_schedules', 0);
    }

    public function test_operator_sets_reserved_students_and_session_capacity_sums_the_reservations(): void
    {
        [$operator, $assessment, , $otherStudent] = $this->scenario();
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Kapasitas',
            'email' => 'admin-capacity@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
        $otherOperator = $this->user($otherStudent->school, 'Operator Lain', 'other-operator@example.com', UserRole::Operator);
        $thirdSchool = School::create(['name' => 'Sekolah Ketiga', 'npsn' => '44444444']);
        $thirdOperator = $this->user($thirdSchool, 'Operator Ketiga', 'third-operator@example.com', UserRole::Operator);
        $this->user($thirdSchool, 'Siswa Ketiga', 'third-student@example.com', UserRole::Student);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 5,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('application_settings', [
            'key' => AssessmentScheduleCapacityService::SETTINGS_KEY,
            'value' => '5',
        ]);

        foreach ([[$operator, 3], [$otherOperator, 2]] as [$bookingOperator, $studentCount]) {
            $this->actingAs($bookingOperator)->post(route('schedules.store'), [
                'assessment_id' => $assessment->id,
                'scheduled_date' => '2026-08-11',
                'session_number' => 1,
                'student_count' => $studentCount,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->actingAs($thirdOperator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 1,
        ])->assertSessionHasErrors('student_count');

        $this->assertDatabaseCount('assessment_schedules', 2);
        $this->actingAs($admin)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacity.studentsPerSession', 5)
                ->has('schedules', 2)
                ->where('schedules.0.student_count', 3)
                ->where('schedules.0.session_student_count', 5)
                ->where('schedules.0.session_student_remaining', 0)
                ->where('schedules.1.student_count', 2)
                ->where('schedules.1.session_student_count', 5));
    }

    public function test_capacity_reduction_cancels_latest_booking_then_partially_reduces_previous_booking(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $first = $this->capacityBooking($assessment, $operator, '22222222', 300);
        $second = $this->capacityBooking($assessment, $operator, '33333333', 300);
        $last = $this->capacityBooking($assessment, $operator, '44444444', 200);

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 500,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(300, $first->fresh()->student_count);
        $this->assertSame(200, $second->fresh()->student_count);
        $this->assertModelMissing($last);
        $this->assertSame(500, (new AssessmentScheduleCapacityService)->capacity());
        $audit = AuditLog::where('action', 'assessment_schedule_capacity.updated')->sole();
        $this->assertSame([$last->id, $second->id], array_column($audit->metadata['adjusted_schedules'], 'schedule_id'));

        $this->actingAs($admin)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'school_npsn' => '55555555',
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 1,
        ])->assertSessionHasErrors('student_count');
    }

    public function test_capacity_reduction_uses_registration_time_before_id(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $latest = $this->capacityBooking($assessment, $operator, '22222222', 4);
        $older = $this->capacityBooking($assessment, $operator, '33333333', 4, [
            'created_at' => now()->subHour(),
        ]);

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 5,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $latest->fresh()->student_count);
        $this->assertSame(4, $older->fresh()->student_count);
    }

    public function test_capacity_reduction_applies_per_date_and_session_across_assessments_and_preserves_history(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $otherAssessment = $assessment->replicate();
        $otherAssessment->save();
        $first = $this->capacityBooking($assessment, $operator, '22222222', 4);
        $latest = $this->capacityBooking($otherAssessment, $operator, '33333333', 4);
        $secondSession = $this->capacityBooking($assessment, $operator, '22222222', 7, [
            'session_number' => 2, 'starts_at' => '2026-08-11 09:00', 'ends_at' => '2026-08-11 11:30',
        ]);
        $otherDate = $this->capacityBooking($assessment, $operator, '22222222', 7, [
            'scheduled_date' => '2026-08-12', 'starts_at' => '2026-08-12 06:30', 'ends_at' => '2026-08-12 09:00',
        ]);
        $past = $this->capacityBooking($assessment, $operator, '22222222', 20, [
            'scheduled_date' => '2026-08-07', 'starts_at' => '2026-08-07 06:30', 'ends_at' => '2026-08-07 09:00',
        ]);
        $belowLimit = $this->capacityBooking($assessment, $operator, '33333333', 2, [
            'scheduled_date' => '2026-08-12', 'session_number' => 2,
            'starts_at' => '2026-08-12 09:00', 'ends_at' => '2026-08-12 11:30',
        ]);

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 5,
        ])->assertSessionHasNoErrors();

        foreach ([[$first, 4], [$latest, 1], [$secondSession, 5], [$otherDate, 5], [$past, 20], [$belowLimit, 2]] as [$schedule, $count]) {
            $this->assertSame($count, $schedule->fresh()->student_count);
        }
    }

    public function test_capacity_reduction_preserves_started_attempts_and_removes_only_unoccupied_quota(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:45'));
        $first = $this->capacityBooking($assessment, $operator, '33333333', 3);
        $latest = $this->capacityBooking($assessment, $operator, '22222222', 3);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $latest->fresh()->student_count);
        $this->assertSame(1, $first->fresh()->student_count);
        $this->assertSame($latest->id, $attempt->fresh()->assessment_schedule_id);
        $this->assertSame('in_progress', $attempt->fresh()->status->value);
        $this->assertSame(1, $attempt->questions()->count());
    }

    public function test_capacity_below_started_participants_rolls_back_all_booking_changes(): void
    {
        [$operator, $assessment, $student, $otherStudent] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:45'));
        $first = $this->capacityBooking($assessment, $operator, '22222222', 3);
        $second = $this->capacityBooking($assessment, $operator, '33333333', 3);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $this->actingAs($otherStudent)->post(route('attempts.start', $assessment))->assertRedirect();
        // This newer group is adjusted first, then rolled back when the active session cannot fit.
        $future = $this->capacityBooking($assessment, $operator, '22222222', 5, [
            'scheduled_date' => '2026-08-12', 'starts_at' => '2026-08-12 06:30', 'ends_at' => '2026-08-12 09:00',
            'created_at' => now()->addSecond(),
        ]);

        $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 1,
        ])->assertSessionHasErrors('student_capacity');

        $this->assertSame(3, $first->fresh()->student_count);
        $this->assertSame(3, $second->fresh()->student_count);
        $this->assertSame(5, $future->fresh()->student_count);
        $this->assertSame(1000, (new AssessmentScheduleCapacityService)->capacity());
        $this->assertDatabaseCount('attempts', 2);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'assessment_schedule_capacity.updated']);
    }

    public function test_increasing_or_keeping_capacity_does_not_change_bookings(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        ApplicationSetting::create(['key' => AssessmentScheduleCapacityService::SETTINGS_KEY, 'value' => '5']);
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 4);

        foreach ([5, 10] as $capacity) {
            $this->actingAs($admin)->patch(route('schedules.capacity.update'), [
                'student_capacity' => $capacity,
            ])->assertSessionHasNoErrors();
            $this->assertSame(4, $schedule->fresh()->student_count);
        }
    }

    public function test_package_period_and_allowed_dates_control_school_bookings(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $assessment->update([
            'starts_at' => '2026-08-11 09:00', 'ends_at' => '2026-08-11 11:30',
            'settings' => [...$assessment->settings, 'allowed_schedule_dates' => ['2026-08-11']],
        ]);
        $payload = ['assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11', 'student_count' => 20];
        foreach ([1, 3] as $session) {
            $this->actingAs($operator)->post(route('schedules.store'), [...$payload, 'session_number' => $session])
                ->assertSessionHasErrors('scheduled_date');
        }
        $this->post(route('schedules.store'), [...$payload, 'session_number' => 2])->assertSessionHasNoErrors();
        $assessment->update(['ends_at' => '2026-08-13 16:30']);
        $this->post(route('schedules.store'), [...$payload, 'scheduled_date' => '2026-08-12', 'session_number' => 2])
            ->assertSessionHasErrors('scheduled_date');
        $this->assertDatabaseCount('assessment_schedules', 1);
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('schedules.duration.update'), ['session_duration_minutes' => 120])
            ->assertSessionHasErrors('session_count');
        $this->assertSame('09:00', AssessmentSchedule::sole()->starts_at->format('H:i'));
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.allowed_schedule_dates', ['2026-08-11'])
            ->where('assessments.0.starts_at', $assessment->starts_at->toISOString()));
    }

    public function test_existing_booking_cannot_start_on_a_date_disallowed_by_the_package(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:45'));
        $this->capacityBooking($assessment, $operator, '22222222', 20);
        $assessment->update(['settings' => [...$assessment->settings, 'allowed_schedule_dates' => ['2026-08-12']]]);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertForbidden();
        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_session_deadline_caps_running_attempt_and_rejects_answer_writes(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:45'));
        $this->capacityBooking($assessment, $operator, '22222222', 20, ['ends_at' => '2026-08-11 08:00']);
        $assessment->update(['starts_at' => '2026-08-11 06:30', 'ends_at' => '2026-08-11 09:00']);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $this->assertSame('2026-08-11 06:45', $attempt->started_at->format('Y-m-d H:i'));
        $this->assertSame('2026-08-11 08:00', $attempt->expiresAt()->format('Y-m-d H:i'));
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('attempt.remaining_seconds', 4500));
        $this->post(route('attempts.start', $assessment))->assertRedirect();
        $this->assertDatabaseCount('attempts', 1);

        $newStudent = $this->user($student->school, 'Peserta Berikutnya', 'berikutnya@toa.local', UserRole::Student);
        $this->travelTo(CarbonImmutable::parse('2026-08-11 08:00'));
        $this->actingAs($newStudent)->post(route('attempts.start', $assessment))->assertForbidden();
        $this->assertDatabaseCount('attempts', 1);
        $assessment->update(['ends_at' => '2026-08-11 07:00']);
        $this->assertSame('2026-08-11 08:00', $attempt->fresh()->expiresAt()->format('Y-m-d H:i'));
        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:45'));
        $this->assertFalse($attempt->fresh()->isExpired());
        $question = $attempt->questions()->firstOrFail();
        $this->actingAs($student)->putJson(route('attempts.answers.update', [$attempt->public_id, $question]), ['option_id' => $question->options()->firstOrFail()->id])
            ->assertOk();
        $this->get(route('attempts.show', $attempt->public_id))->assertInertia(fn (Assert $page) => $page
            ->where('attempt.remaining_seconds', 900));
        $this->artisan('attempts:submit-expired')->assertSuccessful();
        $this->assertSame('in_progress', $attempt->fresh()->status->value);

        $this->travelTo(CarbonImmutable::parse('2026-08-11 08:00'));
        $this->assertTrue($attempt->fresh()->isExpired());
        $this->putJson(route('attempts.answers.update', [$attempt->public_id, $question]), ['option_id' => $question->options()->firstOrFail()->id])
            ->assertStatus(409);
        $this->artisan('attempts:submit-expired')->assertSuccessful();
        $this->assertNotSame('in_progress', $attempt->fresh()->status->value);
    }

    public function test_unpublishing_preserves_school_booking_and_running_attempt_but_prevents_new_starts(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:45'));
        $schedule = $this->capacityBooking($assessment, $operator, '22222222', 20);
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $attempt = Attempt::sole();
        $admin = User::findOrFail($assessment->created_by);
        $this->actingAs($admin)->post(route('assessments.unpublish', $assessment))->assertRedirect();
        $this->assertSame(AssessmentStatus::Draft, $assessment->fresh()->status);
        $this->assertDatabaseHas('assessment_schedules', ['id' => $schedule->id, 'student_count' => 20]);
        $this->actingAs($student)->get(route('attempts.show', $attempt->public_id))->assertOk();
        $question = $attempt->questions()->firstOrFail();
        $this->putJson(route('attempts.answers.batch', $attempt->public_id), ['answers' => [[
            'question_id' => $question->id, 'expected_version' => 0,
            'response' => ['option_ids' => [$question->options()->where('is_correct', true)->firstOrFail()->id]],
        ]]])->assertOk();
        $newStudent = $this->user($student->school, 'Siswa Baru', 'baru-unpublish@example.com', UserRole::Student);
        $this->actingAs($newStudent)->post(route('attempts.start', $assessment))->assertNotFound();
        $this->assertDatabaseCount('attempts', 1);
        $this->assertDatabaseCount('attempt_answers', 1);
    }

    public function test_staff_can_try_a_published_package_using_the_student_page_without_a_school_session_or_attempt(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $admin = User::where('email', 'owner@example.com')->firstOrFail();
        $teacher = $this->user($operator->school, 'Guru Coba', 'guru-coba@example.com', UserRole::Teacher);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $assessment->update(['starts_at' => '2026-08-11 06:30', 'ends_at' => '2026-08-13 16:30']);
        foreach ([$admin, $teacher] as $staff) {
            $this->actingAs($staff)->get(route('assessments.preview', $assessment))->assertInertia(fn (Assert $page) => $page
                ->component('Attempts/Show')->where('preview', true)->where('timedPreview', true)
                ->where('attempt.remaining_seconds', $assessment->duration_minutes * 60)->has('attempt.questions', 1));
        }
        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseCount('attempt_answers', 0);
        $this->assertDatabaseCount('assessment_schedules', 0);
        $this->actingAs($student)->get(route('assessments.preview', $assessment))->assertForbidden();
    }

    private function capacityBooking(Assessment $assessment, User $creator, string $npsn, int $count, array $attributes = []): AssessmentSchedule
    {
        $schedule = new AssessmentSchedule;
        $schedule->forceFill(array_merge([
            'assessment_id' => $assessment->id,
            'school_npsn' => $npsn,
            'student_count' => $count,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'starts_at' => '2026-08-11 06:30',
            'ends_at' => '2026-08-11 09:00',
            'created_by' => $creator->id,
        ], $attributes))->save();

        return $schedule;
    }

    public function test_operator_cannot_change_student_capacity(): void
    {
        [$operator] = $this->scenario();

        $this->actingAs($operator)->patch(route('schedules.capacity.update'), [
            'student_capacity' => 10,
        ])->assertForbidden();
        $this->actingAs($operator)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120,
        ])->assertForbidden();
        $this->actingAs($operator)->patch(route('schedules.thresholds.update'), [
            'green_threshold' => 60,
            'yellow_threshold' => 85,
        ])->assertForbidden();

        $this->assertDatabaseMissing('application_settings', [
            'key' => AssessmentScheduleCapacityService::SETTINGS_KEY,
        ]);
    }

    public function test_admin_can_configure_schedule_availability_color_thresholds(): void
    {
        [, $assessment] = $this->scenario();
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Warna Jadwal',
            'email' => 'admin-schedule-colors@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)->patch(route('schedules.thresholds.update'), [
            'green_threshold' => 65,
            'yellow_threshold' => 88,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('application_settings', [
            'key' => AssessmentScheduleCapacityService::GREEN_THRESHOLD_SETTINGS_KEY,
            'value' => '65',
        ]);
        $this->assertDatabaseHas('application_settings', [
            'key' => AssessmentScheduleCapacityService::YELLOW_THRESHOLD_SETTINGS_KEY,
            'value' => '88',
        ]);

        $this->actingAs($admin)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacity.greenThreshold', 65)
                ->where('capacity.yellowThreshold', 88));

        $this->actingAs($admin)->patch(route('schedules.thresholds.update'), [
            'green_threshold' => 90,
            'yellow_threshold' => 80,
        ])->assertSessionHasErrors('yellow_threshold');
    }

    public function test_admin_can_change_session_duration_and_future_schedules_are_recalculated(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        $admin = User::create([
            'school_id' => null,
            'name' => 'Admin Durasi',
            'email' => 'admin-duration@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 4,
            'student_count' => 20,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('application_settings', [
            'key' => AssessmentScheduleCapacityService::DURATION_SETTINGS_KEY,
            'value' => '120',
        ]);
        $schedule = AssessmentSchedule::firstOrFail();
        $this->assertSame('2026-08-11 12:30', $schedule->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-08-11 14:30', $schedule->ends_at->format('Y-m-d H:i'));
        $this->assertTrue($student->notifications()->get()->contains(
            fn ($notification): bool => $notification->data['title'] === 'Jadwal try out berubah',
        ));

        $this->actingAs($admin)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacity.sessionDurationMinutes', 120)
                ->has('slots', 5)
                ->where('slots.0.label', '06:30–08:30')
                ->where('slots.3.label', '12:30–14:30')
                ->where('slots.4.label', '14:30–16:30'));
    }

    public function test_operator_can_take_multiple_sessions_for_one_assessment_and_see_a_summary(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        foreach ([1, 2] as $sessionNumber) {
            $this->actingAs($operator)->post(route('schedules.store'), [
                'assessment_id' => $assessment->id,
                'scheduled_date' => '2026-08-11',
                'session_number' => $sessionNumber,
                'student_count' => 20,
            ])->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertDatabaseCount('assessment_schedules', 2);
        $this->actingAs($operator)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('scheduleSummaries', 1)
                ->where('scheduleSummaries.0.assessment_id', $assessment->id)
                ->where('scheduleSummaries.0.school_npsn', '22222222')
                ->where('scheduleSummaries.0.session_count', 2)
                ->where('scheduleSummaries.0.student_count', 40)
                ->where('sessionUsage.2026-08-11.1', 20)
                ->where('sessionUsage.2026-08-11.2', 20)
                ->where('defaultStudentCount', 20));
    }

    public function test_students_can_see_together_try_out_but_only_scheduled_school_can_start(): void
    {
        [$manager, $assessment, $student, $otherStudent] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($manager)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 1,
        ]);

        $this->actingAs($student)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->has('assessments.0.schedules', 1)
                ->where('assessments.0.average_difficulty', 1)
                ->where('assessments.0.settings.type', Assessment::TYPE_TOGETHER));

        $this->actingAs($otherStudent)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->has('assessments.0.schedules', 0));

        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:00'));
        $this->actingAs($student)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessments.0.schedules.0.school_npsn', '22222222'));
        $this->actingAs($otherStudent)
            ->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('assessments', 1)
                ->has('assessments.0.schedules', 0));

        $this->actingAs($student)
            ->post(route('attempts.start', $assessment))
            ->assertRedirect();

        $this->assertSame(
            '2026-08-11 07:00',
            Attempt::query()->where('user_id', $student->id)->firstOrFail()->started_at->format('Y-m-d H:i'),
        );

        $this->actingAs($otherStudent)
            ->post(route('attempts.start', $assessment))
            ->assertForbidden();
    }

    public function test_school_session_quota_is_enforced_and_operator_can_see_participants(): void
    {
        [$operator, $assessment, $firstStudent] = $this->scenario();
        $firstStudent->update(['student_identifier' => 'SESSION-001']);
        $secondStudent = $this->user($operator->school, 'Siswa Kedua', 'second-session@example.com', UserRole::Student);
        $secondStudent->update(['student_identifier' => 'SESSION-002']);
        $thirdStudent = $this->user($operator->school, 'Siswa Ketiga', 'third-session@example.com', UserRole::Student);
        $thirdStudent->update(['student_identifier' => 'SESSION-003']);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 2,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $schedule = AssessmentSchedule::firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 07:00'));

        foreach ([$firstStudent, $secondStudent] as $student) {
            $this->actingAs($student)
                ->post(route('attempts.start', $assessment))
                ->assertRedirect();
        }

        $this->actingAs($firstStudent)
            ->post(route('attempts.start', $assessment))
            ->assertRedirect();
        $this->actingAs($thirdStudent)
            ->from(route('assessments.index'))
            ->post(route('attempts.start', $assessment))
            ->assertRedirect(route('assessments.index'))
            ->assertSessionHasErrors('quota');

        $this->assertSame(2, Attempt::query()->where('assessment_schedule_id', $schedule->id)->count());
        $this->assertDatabaseMissing('attempts', ['user_id' => $thirdStudent->id]);

        $this->actingAs($operator)->get(route('schedules.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('schedules.0.participants', 2)
                ->where('schedules.0.participants.0.name', 'Siswa Target')
                ->where('schedules.0.participants.0.student_identifier', 'SESSION-001')
                ->where('schedules.0.participants.1.name', 'Siswa Kedua')
                ->where('schedules.0.participants.1.student_identifier', 'SESSION-002'));
    }

    public function test_regular_try_out_can_start_without_booking_at_any_hour(): void
    {
        [, $assessment, $student, $otherStudent] = $this->scenario();
        $assessment->update(['settings' => [
            'type' => Assessment::TYPE_REGULAR,
            'type_label' => 'Try Out Reguler',
        ]]);

        $this->travelTo(CarbonImmutable::parse('2026-08-10 07:00'));
        $this->actingAs($student)->post(route('attempts.start', $assessment))->assertRedirect();
        $this->actingAs($otherStudent)->post(route('attempts.start', $assessment))->assertRedirect();
    }

    public function test_together_try_out_requires_an_active_schedule_at_any_hour(): void
    {
        [, $assessment, $student] = $this->scenario();

        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:30'));
        $this->actingAs($student)
            ->post(route('attempts.start', $assessment))
            ->assertForbidden();
    }

    public function test_regular_try_out_cannot_take_an_npsn_schedule(): void
    {
        [$manager, $assessment] = $this->scenario();
        $assessment->update(['settings' => [
            'type' => Assessment::TYPE_REGULAR,
            'type_label' => 'Try Out Reguler',
        ]]);
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));

        $this->actingAs($manager)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 1,
        ])->assertSessionHasErrors('assessment_id');

        $this->assertDatabaseCount('assessment_schedules', 0);
    }

    public function test_teacher_cannot_manage_school_schedule(): void
    {
        [$operator, $assessment] = $this->scenario();
        $teacher = $this->user($operator->school, 'Guru Peserta', 'teacher-schedule@example.com', UserRole::Teacher);

        $this->actingAs($teacher)->get(route('schedules.index'))->assertForbidden();
        $this->actingAs($teacher)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 1,
            'student_count' => 1,
        ])->assertForbidden();
    }

    public function test_upcoming_schedule_reminder_is_sent_only_once(): void
    {
        [$operator, $assessment, $student, $otherStudent] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 07:00'));
        AssessmentSchedule::create([
            'assessment_id' => $assessment->id,
            'school_npsn' => $operator->school->npsn,
            'scheduled_date' => '2026-08-10',
            'session_number' => 1,
            'student_count' => 20,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(3),
            'created_by' => $operator->id,
        ]);

        $this->artisan('schedules:send-reminders')->assertSuccessful();
        $this->artisan('schedules:send-reminders')->assertSuccessful();

        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame('Try out segera dimulai', $student->notifications()->firstOrFail()->data['title']);
        $this->assertSame(0, $otherStudent->notifications()->count());
    }

    public function test_session_count_and_break_after_third_session_recalculate_future_bookings(): void
    {
        [$operator, $assessment] = $this->scenario();
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id,
            'scheduled_date' => '2026-08-11',
            'session_number' => 4,
            'student_count' => 20,
        ])->assertSessionHasNoErrors();
        $schedule = AssessmentSchedule::sole();
        $past = $schedule->replicate();
        $past->scheduled_date = '2026-08-07';
        $past->starts_at = '2026-08-07 14:00:00';
        $past->ends_at = '2026-08-07 16:30:00';
        $past->save();

        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120,
            'session_count' => 4,
            'break_minutes' => 30,
            'break_after_session' => 3,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('2026-08-11 13:00', $schedule->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2026-08-11 15:00', $schedule->fresh()->ends_at->format('Y-m-d H:i'));
        $this->assertSame(20, $schedule->fresh()->student_count);
        $this->assertSame('2026-08-07 14:00', $past->fresh()->starts_at->format('Y-m-d H:i'));
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->has('slots', 4)
            ->where('slots.2.label', '10:30–12:30')
            ->where('slots.3.label', '13:00–15:00')
            ->where('capacity.sessionCount', 4)
            ->where('capacity.breakMinutes', 30)
            ->where('capacity.breakAfterSession', 3)
            ->where('capacity.daily', 4000));

        $this->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120,
            'session_count' => 4,
            'break_minutes' => 0,
            'break_after_session' => 3,
        ])->assertSessionHasNoErrors();
        $this->assertSame('12:30', $schedule->fresh()->starts_at->format('H:i'));
    }

    public function test_session_configuration_rejects_overflow_and_break_after_last_session(): void
    {
        $this->scenario();
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 150, 'session_count' => 4,
            'break_minutes' => 30, 'break_after_session' => 3,
        ])->assertSessionHasErrors('session_count');
        $this->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120, 'session_count' => 4,
            'break_minutes' => 30, 'break_after_session' => 4,
        ])->assertSessionHasErrors('break_after_session');
        foreach ([
            AssessmentScheduleCapacityService::DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::SESSION_COUNT_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_AFTER_SETTINGS_KEY,
        ] as $key) {
            $this->assertDatabaseMissing('application_settings', ['key' => $key]);
        }
    }

    public function test_session_count_cannot_remove_a_booked_future_session(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11',
            'session_number' => 4, 'student_count' => 20,
        ])->assertSessionHasNoErrors();
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120, 'session_count' => 3,
            'break_minutes' => 30, 'break_after_session' => 2,
        ])->assertSessionHasErrors('session_count');
        $this->assertSame('14:00', AssessmentSchedule::sole()->starts_at->format('H:i'));
        foreach ([
            AssessmentScheduleCapacityService::DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::SESSION_COUNT_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_AFTER_SETTINGS_KEY,
        ] as $key) {
            $this->assertDatabaseMissing('application_settings', ['key' => $key]);
        }
    }

    public function test_session_configuration_cannot_move_a_future_booking_into_the_past(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $this->actingAs($operator)->post(route('schedules.store'), [
            'assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11',
            'session_number' => 4, 'student_count' => 20,
        ])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 13:00'));
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120, 'session_count' => 4,
            'break_minutes' => 0, 'break_after_session' => 3,
        ])->assertSessionHasErrors('session_count');
        $this->assertSame('14:00', AssessmentSchedule::sole()->starts_at->format('H:i'));
        foreach ([
            AssessmentScheduleCapacityService::DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::SESSION_COUNT_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_DURATION_SETTINGS_KEY,
            AssessmentScheduleCapacityService::BREAK_AFTER_SETTINGS_KEY,
        ] as $key) {
            $this->assertDatabaseMissing('application_settings', ['key' => $key]);
        }
    }

    public function test_friday_session_three_is_unavailable_and_later_session_keeps_its_time(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->actingAs($admin)->patch(route('schedules.duration.update'), [
            'session_duration_minutes' => 120, 'session_count' => 4,
            'break_minutes' => 30, 'break_after_session' => 3,
        ])->assertSessionHasNoErrors();
        $booking = ['assessment_id' => $assessment->id, 'student_count' => 20];
        $this->actingAs($operator)->post(route('schedules.store'), $booking + [
            'scheduled_date' => '2026-08-14', 'session_number' => 3,
        ])->assertSessionHasErrors('session_number');
        $this->assertDatabaseCount('assessment_schedules', 0);
        $this->post(route('schedules.store'), $booking + [
            'scheduled_date' => '2026-08-14', 'session_number' => 4,
        ])->assertSessionHasNoErrors();
        $this->assertSame('13:00', AssessmentSchedule::sole()->starts_at->format('H:i'));
        $this->post(route('schedules.store'), $booking + [
            'scheduled_date' => '2026-08-13', 'session_number' => 3,
        ])->assertSessionHasNoErrors();
        $slots = app(AssessmentScheduleCapacityService::class)->slotsForDate('2026-08-14');
        $this->assertSame([1, 2, 4], array_keys($slots));
        $this->assertSame('13:00', $slots[4]['start']);
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('fridayExcludedSessions', [3])
            ->where('capacity.weekly', 19000));
    }

    public function test_weekends_national_holidays_and_collective_leave_cannot_be_booked(): void
    {
        [$operator, $assessment] = $this->scenario();
        $this->travelTo(CarbonImmutable::parse('2026-01-01 05:00'));
        foreach (['2026-08-15', '2026-08-16', '2026-08-17', '2026-12-24', '2027-01-01', '2027-03-12', '2028-01-03'] as $date) {
            $this->actingAs($operator)->post(route('schedules.store'), [
                'assessment_id' => $assessment->id, 'scheduled_date' => $date,
                'session_number' => 1, 'student_count' => 20,
            ])->assertSessionHasErrors('scheduled_date');
            $this->assertSame([], app(AssessmentScheduleCapacityService::class)->slotsForDate($date));
        }
        $this->assertDatabaseCount('assessment_schedules', 0);
        $this->get(route('schedules.index'))->assertInertia(fn (Assert $page) => $page
            ->where('holidays.2026-12-24', 'Cuti bersama: Natal')
            ->where('calendarYears', [2026, 2027]));
    }

    public function test_old_bookings_on_closed_dates_or_friday_session_three_cannot_start_or_send_reminders(): void
    {
        [$operator, $assessment, $student] = $this->scenario();
        foreach ([['2026-08-14', 3, '10:30', '12:30'], ['2026-08-17', 1, '06:30', '08:30'], ['2026-08-15', 1, '06:30', '08:30']] as [$date, $session, $start, $end]) {
            $schedule = AssessmentSchedule::create([
                'assessment_id' => $assessment->id, 'school_npsn' => $operator->school->npsn,
                'scheduled_date' => $date, 'session_number' => $session,
                'student_count' => 20, 'starts_at' => "$date $start", 'ends_at' => "$date $end",
                'created_by' => $operator->id,
            ]);
            $this->travelTo(CarbonImmutable::parse($schedule->starts_at)->subHour());
            $this->artisan('schedules:send-reminders')->assertSuccessful();
            $this->assertSame(0, $student->notifications()->count());
            $this->travelTo(CarbonImmutable::parse($schedule->starts_at)->addMinute());
            $this->actingAs($student)->post(route('attempts.start', $assessment))->assertForbidden();
        }
        $this->assertDatabaseCount('attempts', 0);
        $this->assertDatabaseCount('assessment_schedules', 3);
    }

    private function scenario(): array
    {
        $ownerSchool = School::create(['name' => 'Sekolah Pengelola', 'npsn' => '11111111']);
        $targetSchool = School::create(['name' => 'Sekolah Peserta', 'npsn' => '22222222']);
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '33333333']);
        $owner = $this->user($ownerSchool, 'Pemilik Paket', 'owner@example.com', UserRole::Admin);
        $manager = $this->user($targetSchool, 'Operator Peserta', 'manager@example.com', UserRole::Operator);
        $student = $this->user($targetSchool, 'Siswa Target', 'target@example.com', UserRole::Student);
        $otherStudent = $this->user($otherSchool, 'Siswa Lain', 'other@example.com', UserRole::Student);
        // Session workflow fixtures have enough registered pupils for their reservations.
        User::factory()->count(39)->create([
            'school_id' => $targetSchool->id, 'role' => UserRole::Student,
            'grade_level' => 6, 'is_active' => true,
        ]);
        User::factory()->create([
            'school_id' => $otherSchool->id, 'role' => UserRole::Student,
            'grade_level' => 6, 'is_active' => true,
        ]);
        $competency = Competency::create([
            'school_id' => $ownerSchool->id,
            'code' => 'LIT6-JADWAL',
            'domain' => 'Literasi',
            'name' => 'Memahami jadwal',
            'grade_level' => 6,
        ]);
        $question = Question::create([
            'school_id' => $ownerSchool->id,
            'author_id' => $owner->id,
            'competency_id' => $competency->id,
            'type' => 'single_choice',
            'status' => QuestionStatus::Published,
            'prompt' => 'Pilih jawaban benar.',
            'difficulty' => 1,
            'grade_level' => 6,
        ]);
        $question->options()->createMany([
            ['label' => 'A', 'content' => 'Benar', 'is_correct' => true, 'position' => 1],
            ['label' => 'B', 'content' => 'Salah', 'is_correct' => false, 'position' => 2],
        ]);
        $assessment = Assessment::create([
            'school_id' => $ownerSchool->id,
            'created_by' => $owner->id,
            'title' => 'Try Out Terjadwal',
            'grade_level' => 6,
            'duration_minutes' => 150,
            'status' => AssessmentStatus::Published,
            'settings' => [
                'type' => Assessment::TYPE_TOGETHER,
                'type_label' => 'Try Out Bersama',
            ],
        ]);
        $assessment->questions()->attach($question->id, ['position' => 1, 'points' => 1]);

        return [$manager, $assessment, $student, $otherStudent];
    }

    private function user(School $school, string $name, string $email, UserRole $role): User
    {
        return User::create([
            'school_id' => $school->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'grade_level' => $role === UserRole::Student ? 6 : null,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
    }
}
