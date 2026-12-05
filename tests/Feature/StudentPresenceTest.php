<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StudentPresenceTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Cache::flush();
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id, 'is_active' => true]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id, 'grade_level' => 6, 'is_active' => true]);
        $assessment = Assessment::create(['created_by' => $operator->id, 'title' => 'Simulasi Adaptif', 'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'published']);
        $attempt = Attempt::create(['public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'user_id' => $student->id, 'status' => 'in_progress', 'started_at' => now(), 'deadline_at' => now()->addMinutes(60)]);

        return [$operator, $student, $attempt];
    }

    private function assertActivity(User $operator, bool $online, ?string $title): void
    {
        $this->actingAs($operator)->get(route('school.students.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('students.data.0.is_online', $online)->where('students.data.0.working_on', $title));
    }

    public function test_presence_tracks_online_working_and_expiry(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $this->assertActivity($operator, false, null);
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $this->assertActivity($operator, true, null);
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $this->assertActivity($operator, true, 'Simulasi Adaptif');
        $this->travel(121)->seconds();
        $this->assertActivity($operator, false, null);
    }

    public function test_completed_expired_and_foreign_attempts_are_not_shown_as_working(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $attempt->update(['status' => 'processing']);
        $this->assertActivity($operator, true, null);
        $attempt->update(['status' => 'in_progress', 'deadline_at' => now()]);
        $this->assertActivity($operator, true, null);
        $attempt->update(['deadline_at' => null, 'started_at' => now()->subMinutes(61)]);
        $this->assertActivity($operator, true, null);
        $other = User::factory()->create(['role' => UserRole::Student]);
        $attempt->update(['user_id' => $other->id, 'deadline_at' => now()->addHour()]);
        $this->assertActivity($operator, true, null);
    }

    public function test_logout_and_revoked_sessions_clear_online_status(): void
    {
        [$operator, $student] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertActivity($operator, false, null);
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $student->increment('student_session_version');
        $this->assertActivity($operator, false, null);
    }

    public function test_operator_cannot_send_student_presence_or_see_other_school_students(): void
    {
        [$operator, $student] = $this->scenario();
        $this->actingAs($operator)->postJson(route('student.presence'))->assertForbidden();
        $student->update(['school_id' => School::create(['name' => 'Sekolah Lain', 'npsn' => '87654321'])->id]);
        $this->get(route('school.students.index'))->assertInertia(fn (Assert $page) => $page->has('students.data', 0));
    }
}
