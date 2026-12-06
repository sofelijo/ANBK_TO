<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolStudentFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Cache::flush();
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '41000001']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $assessment = Assessment::create(['created_by' => $operator->id, 'title' => 'Simulasi Adaptif', 'grade_level' => 6,
            'duration_minutes' => 60, 'status' => 'published']);

        return [$school, $operator, $assessment];
    }

    private function student(School $school, array $attributes = []): User
    {
        return User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'grade_level' => 6, 'is_active' => true, ...$attributes]);
    }

    private function attempt(User $student, Assessment $assessment, string $status = 'in_progress'): Attempt
    {
        return Attempt::create(['public_id' => (string) Str::uuid(), 'user_id' => $student->id,
            'assessment_id' => $assessment->id, 'status' => $status, 'started_at' => now(), 'deadline_at' => now()->addHour()]);
    }

    private function assertStudents(User $operator, array $filters, array $ids): void
    {
        $this->actingAs($operator)->get(route('school.students.index', $filters))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('students.total', count($ids))
                ->where('students.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect($ids)->sort()->values()->all()));
    }

    public function test_activity_filters_match_online_working_and_offline_across_the_whole_school(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $offline = $this->student($school);
        $idle = $this->student($school);
        $working = $this->student($school);
        $inactive = $this->student($school, ['is_active' => false]);
        $attempt = $this->attempt($working, $assessment);
        foreach ([$idle, $working, $inactive] as $student) {
            Cache::put('student-presence:'.$student->id, ['seen_at' => now()->timestamp,
                'version' => (int) $student->student_session_version, 'attempt_id' => $student->id === $working->id ? $attempt->public_id : null], 300);
        }
        $this->assertStudents($operator, ['activity' => 'online'], [$idle->id, $working->id]);
        $this->assertStudents($operator, ['activity' => 'working'], [$working->id]);
        $this->assertStudents($operator, ['activity' => 'offline'], [$offline->id, $inactive->id]);
        $this->assertStudents($operator, ['activity' => 'online', 'search' => 'missing'], []);
    }

    public function test_working_filter_rejects_foreign_expired_and_archived_attempts_and_revoked_presence(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $student = $this->student($school);
        $other = $this->student($school);
        $attempt = $this->attempt($other, $assessment);
        $pulse = ['seen_at' => now()->timestamp, 'version' => (int) $student->student_session_version, 'attempt_id' => $attempt->public_id];
        Cache::put('student-presence:'.$student->id, $pulse, 300);
        $this->assertStudents($operator, ['activity' => 'working'], []);
        $attempt->update(['user_id' => $student->id, 'deadline_at' => now()->subSecond()]);
        $this->assertStudents($operator, ['activity' => 'working'], []);
        $attempt->update(['deadline_at' => now()->addHour(), 'archive_slot' => $attempt->id]);
        $this->assertStudents($operator, ['activity' => 'working'], []);
        $student->increment('student_session_version');
        $this->assertStudents($operator, ['activity' => 'online'], []);
    }

    public function test_activity_filter_respects_the_same_snapshot_window_as_the_displayed_status(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $student = $this->student($school);
        $attempt = $this->attempt($student, $assessment);
        Cache::put('student-presence:'.$student->id, ['seen_at' => now()->timestamp,
            'version' => (int) $student->student_session_version, 'attempt_id' => $attempt->public_id], 300);
        $this->assertStudents($operator, ['activity' => 'working'], [$student->id]);
        $attempt->update(['status' => 'submitted']);
        $this->assertStudents($operator, ['activity' => 'working'], [$student->id]);
        $this->travel(31)->seconds();
        $this->assertStudents($operator, ['activity' => 'working'], []);
        $this->assertStudents($operator, ['activity' => 'online'], [$student->id]);
        $this->travel(270)->seconds();
        $this->assertStudents($operator, ['activity' => 'online'], []);
    }

    public function test_login_access_date_session_and_history_filters_combine(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $schedule = AssessmentSchedule::create(['assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            'scheduled_date' => '2026-12-07', 'session_number' => 3, 'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2), 'student_count' => 30, 'created_by' => $operator->id]);
        $restricted = $this->student($school, ['student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id,
            'last_login_at' => now()]);
        $free = $this->student($school, ['student_login_restricted' => false, 'last_login_at' => null]);
        $missingSchedule = $this->student($school, ['student_login_restricted' => true, 'student_login_schedule_id' => null, 'last_login_at' => null]);
        $filters = ['login_access' => 'restricted', 'schedule_date' => '2026-12-07', 'session_number' => 3, 'login_history' => 'logged_in'];
        $this->assertStudents($operator, $filters, [$restricted->id]);
        $this->assertStudents($operator, ['login_access' => 'free'], [$free->id]);
        $this->assertStudents($operator, ['login_history' => 'never'], [$free->id, $missingSchedule->id]);
        $this->assertStudents($operator, ['login_access' => 'restricted'], [$restricted->id, $missingSchedule->id]);
        $this->assertStudents($operator, [...$filters, 'session_number' => 2], []);
        $this->assertStudents($operator, [...$filters, 'schedule_date' => '2026-12-08'], []);
    }

    public function test_progress_filters_use_current_attempts_and_can_overlap_across_packages(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $never = $this->student($school);
        $working = $this->student($school);
        $processing = $this->student($school);
        $finished = $this->student($school);
        $archived = $this->student($school);
        $this->attempt($working, $assessment);
        $this->attempt($processing, $assessment, 'processing');
        $this->attempt($finished, $assessment, 'submitted');
        $old = $this->attempt($archived, $assessment, 'submitted');
        $old->update(['archive_slot' => $old->id]);
        $second = $assessment->replicate();
        $second->save();
        $this->attempt($finished, $second);
        $this->assertStudents($operator, ['exam_progress' => 'never'], [$never->id, $archived->id]);
        $this->assertStudents($operator, ['exam_progress' => 'in_progress'], [$working->id, $finished->id]);
        $this->assertStudents($operator, ['exam_progress' => 'processing'], [$processing->id]);
        $this->assertStudents($operator, ['exam_progress' => 'submitted'], [$finished->id]);
    }

    public function test_activity_filter_pagination_and_select_all_share_the_full_filtered_set(): void
    {
        [$school, $operator] = $this->scenario();
        $students = User::factory()->count(27)->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'grade_level' => 6, 'is_active' => true, 'student_login_restricted' => false, 'last_login_at' => now()]);
        foreach ($students as $student) {
            Cache::put('student-presence:'.$student->id, ['seen_at' => now()->timestamp,
                'version' => (int) $student->student_session_version, 'attempt_id' => null], 300);
        }
        $this->student($school, ['student_login_restricted' => true]);
        $otherSchool = School::create(['name' => 'Sekolah Lain TOA', 'npsn' => '41000002']);
        $foreign = $this->student($otherSchool, ['last_login_at' => now(), 'student_login_restricted' => false]);
        Cache::put('student-presence:'.$foreign->id, ['seen_at' => now()->timestamp,
            'version' => (int) $foreign->student_session_version, 'attempt_id' => null], 300);
        $filters = ['activity' => 'online', 'login_access' => 'free', 'login_history' => 'logged_in', 'page' => 2];
        $this->actingAs($operator)->get(route('school.students.index', $filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('students.total', 27)->has('students.data', 2)
            ->where('students.links.1.url', fn ($url) => str_contains($url, 'activity=online') && str_contains($url, 'login_access=free')));
        $this->get(route('school.students.index', $filters), ['X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'Schools/Students/Index', 'X-Inertia-Partial-Data' => 'selectionStudents'])
            ->assertOk()->assertJsonCount(27, 'props.selectionStudents')
            ->assertJsonMissingPath('props.selectionStudents.0.password');
    }

    public function test_working_filter_does_not_load_questions_or_answers(): void
    {
        [$school, $operator, $assessment] = $this->scenario();
        $student = $this->student($school);
        $attempt = $this->attempt($student, $assessment);
        Cache::put('student-presence:'.$student->id, ['seen_at' => now()->timestamp,
            'version' => (int) $student->student_session_version, 'attempt_id' => $attempt->public_id], 300);
        DB::enableQueryLog();
        $this->assertStudents($operator, ['activity' => 'working'], [$student->id]);
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertFalse($queries->contains(fn ($query) => str_contains($query['query'], '"questions"') || str_contains($query['query'], '"attempt_answers"')));
    }

    public function test_activity_filter_handles_candidates_beyond_its_first_chunk(): void
    {
        [$school, $operator] = $this->scenario();
        $students = User::factory()->count(501)->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'grade_level' => 6, 'is_active' => true]);
        $student = $students->last();
        Cache::put('student-presence:'.$student->id, ['seen_at' => now()->timestamp,
            'version' => (int) $student->student_session_version, 'attempt_id' => null], 300);
        $this->assertStudents($operator, ['activity' => 'online'], [$student->id]);
    }

    public function test_admin_activity_filter_respects_the_selected_school(): void
    {
        [$school] = $this->scenario();
        $otherSchool = School::create(['name' => 'Sekolah Lain TOA', 'npsn' => '41000002']);
        $student = $this->student($school);
        $foreign = $this->student($otherSchool);
        foreach ([$student, $foreign] as $user) {
            Cache::put('student-presence:'.$user->id, ['seen_at' => now()->timestamp,
                'version' => (int) $user->student_session_version, 'attempt_id' => null], 300);
        }
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->assertStudents($admin, ['activity' => 'online', 'school_id' => $school->id], [$student->id]);
        $this->assertStudents($admin, ['activity' => 'online'], [$student->id, $foreign->id]);
    }

    public function test_invalid_filter_parameters_are_rejected(): void
    {
        [, $operator] = $this->scenario();
        foreach (['activity' => 'invalid', 'login_access' => 'invalid', 'schedule_date' => '2026-99-99',
            'session_number' => 5, 'login_history' => 'invalid', 'exam_progress' => 'invalid'] as $field => $value) {
            $this->actingAs($operator)->get(route('school.students.index', [$field => $value]))
                ->assertRedirect()->assertSessionHasErrors($field);
        }
    }
}
