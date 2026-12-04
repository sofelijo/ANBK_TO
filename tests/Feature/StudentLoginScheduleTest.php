<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StudentLoginScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $this->travelTo(now()->startOfMinute());
        $school = School::create(['name' => 'Sekolah Sesi TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator]);
        $student = User::factory()->create([
            'school_id' => $school->id, 'role' => UserRole::Student, 'student_identifier' => '0012345678',
            'grade_level' => 6, 'is_active' => true, 'student_password_required' => true,
        ]);
        $assessment = Assessment::create([
            'created_by' => $operator->id, 'title' => 'Try Out Bersama TOA', 'grade_level' => 6,
            'duration_minutes' => 60, 'status' => 'published', 'settings' => ['type' => 'together'],
        ]);
        $schedule = AssessmentSchedule::create([
            'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            'scheduled_date' => now()->toDateString(), 'session_number' => 1, 'student_count' => 30,
            'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2), 'created_by' => $operator->id,
        ]);

        return [$operator, $student, $schedule];
    }

    public function test_operator_can_choose_school_session_and_restore_free_login_with_audit(): void
    {
        [$operator, $student, $schedule] = $this->scenario();
        $this->assertFalse($student->fresh()->student_login_restricted);
        $url = route('school.students.login-access.update', $student);
        $this->actingAs($operator)->patch($url, ['restricted' => true, 'schedule_id' => $schedule->id])->assertSessionHasNoErrors();
        $this->assertTrue($student->fresh()->student_login_restricted);
        $this->assertSame($schedule->id, $student->fresh()->student_login_schedule_id);
        $this->get(route('school.students.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canManageLoginAccess', true)->where('students.data.0.student_login_schedule_id', $schedule->id)
            ->where('loginSchedules.0.id', $schedule->id));
        $this->patch($url, ['restricted' => false])->assertSessionHasNoErrors();
        $this->assertFalse($student->fresh()->student_login_restricted);
        $this->assertNull($student->fresh()->student_login_schedule_id);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $operator->id, 'action' => 'student.login_access.updated']);
    }

    public function test_operator_cannot_edit_another_school_or_assign_foreign_expired_unpublished_or_wrong_grade_sessions(): void
    {
        [$operator, $student, $schedule] = $this->scenario();
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '87654321']);
        $other = User::factory()->create(['role' => UserRole::Student, 'school_id' => $otherSchool->id]);
        $this->actingAs($operator)->patch(route('school.students.login-access.update', $other), ['restricted' => false])->assertNotFound();
        $this->patch(route('school.students.login-access.update', $operator), ['restricted' => false])->assertNotFound();
        $url = route('school.students.login-access.update', $student);
        $this->patch($url, ['restricted' => true])->assertSessionHasErrors('schedule_id');
        $this->patch($url, ['restricted' => true, 'schedule_id' => 99999])->assertSessionHasErrors('schedule_id');
        $schedule->update(['school_npsn' => $otherSchool->npsn]);
        $this->patch($url, ['restricted' => true, 'schedule_id' => $schedule->id])->assertSessionHasErrors('schedule_id');
        $schedule->update(['school_npsn' => $student->school->npsn, 'ends_at' => now()]);
        $this->patch($url, ['restricted' => true, 'schedule_id' => $schedule->id])->assertSessionHasErrors('schedule_id');
        $schedule->update(['ends_at' => now()->addHours(2)]);
        $schedule->assessment->update(['grade_level' => 9]);
        $this->patch($url, ['restricted' => true, 'schedule_id' => $schedule->id])->assertSessionHasErrors('schedule_id');
        $schedule->assessment->update(['grade_level' => 6, 'status' => 'draft']);
        $this->patch($url, ['restricted' => true, 'schedule_id' => $schedule->id])->assertSessionHasErrors('schedule_id');
        $this->assertFalse($student->fresh()->student_login_restricted);
    }

    public function test_sub_admin_can_read_settings_but_cannot_change_them(): void
    {
        [, $student, $schedule] = $this->scenario();
        $subAdmin = User::factory()->create(['role' => UserRole::SubAdmin]);
        $this->actingAs($subAdmin)->get(route('school.students.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canManageLoginAccess', false));
        $this->patch(route('school.students.login-access.update', $student), ['restricted' => true, 'schedule_id' => $schedule->id])->assertForbidden();
    }

    public function test_nisn_and_email_login_obey_selected_session_boundaries_and_other_sessions_do_not_unlock_it(): void
    {
        [, $student, $schedule] = $this->scenario();
        $student->update(['student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id]);
        $another = $schedule->replicate();
        $another->fill(['session_number' => 2, 'starts_at' => now()->subHour(), 'ends_at' => now()->addMinutes(30)])->save();
        $nisn = ['nisn' => $student->student_identifier, 'password' => 'password'];
        $email = ['email' => $student->email, 'password' => 'password', 'remember' => true];
        $this->post(route('student-login'), $nisn)->assertSessionHasErrors('nisn');
        $this->post(route('login'), $email)->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertNull($student->fresh()->last_login_at);
        $this->travelTo($schedule->starts_at);
        $this->post(route('student-login'), $nisn)->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($student);
        $this->post(route('logout'));
        $this->post(route('login'), $email)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($student);
        $this->post(route('logout'));
        $this->travelTo($schedule->ends_at);
        $this->post(route('student-login'), $nisn)->assertSessionHasErrors('nisn');
        $this->post(route('login'), $email)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_existing_sessions_are_rejected_outside_chosen_session_including_json_requests(): void
    {
        [, $student, $schedule] = $this->scenario();
        $student->update(['student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id]);
        $this->actingAs($student->fresh())->get(route('dashboard'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        $this->travelTo($schedule->starts_at);
        $this->actingAs($student->fresh())->get(route('dashboard'))->assertOk();
        $this->travelTo($schedule->ends_at);
        $this->actingAs($student->fresh())->getJson(route('dashboard'))->assertUnauthorized()->assertJsonStructure(['message']);
        $this->assertGuest();
    }

    public function test_deleted_session_does_not_restore_free_login_and_free_students_need_no_schedule(): void
    {
        [, $student, $schedule] = $this->scenario();
        $student->update(['student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id]);
        $schedule->delete();
        $this->assertNull($student->fresh()->student_login_schedule_id);
        $this->assertTrue($student->fresh()->student_login_restricted);
        $this->post(route('student-login'), ['nisn' => $student->student_identifier, 'password' => 'password'])->assertSessionHasErrors('nisn');
        $this->assertGuest();
        $student->update(['student_login_restricted' => false]);
        $this->post(route('student-login'), ['nisn' => $student->student_identifier, 'password' => 'password'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($student);
    }
}
