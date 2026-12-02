<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class StudentAccountActionsTest extends TestCase
{
    use RefreshDatabase;

    private function accounts(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => (string) random_int(10000000, 99999999)]);

        return [User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]), User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id, 'is_active' => true])];
    }

    private function action(User $operator, User $student, string $action, array $extra = [])
    {
        return $this->actingAs($operator)->withSession(['admin_sso_user_id' => $operator->id])->post(route('school.students.actions'), [...['student_ids' => [$student->id], 'action' => $action, 'confirmation' => 'KONFIRMASI'], ...$extra]);
    }

    public function test_operator_can_logout_disable_activate_and_reset_password(): void
    {
        [$operator,$student] = $this->accounts();
        $this->action($operator, $student, 'logout')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(1, $student->fresh()->student_session_version);
        $this->action($operator, $student, 'deactivate')->assertSessionHasNoErrors();
        $this->assertFalse($student->fresh()->is_active);
        $this->action($operator, $student, 'activate')->assertSessionHasNoErrors();
        $this->assertTrue($student->fresh()->is_active);
        $this->action($operator, $student, 'password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-password', $student->fresh()->password));
        $this->assertTrue($student->fresh()->student_password_required);
    }

    public function test_foreign_school_and_non_student_are_forbidden_and_batch_is_atomic(): void
    {
        [$operator,$student] = $this->accounts();
        $other = User::factory()->create(['role' => UserRole::Student, 'school_id' => School::create(['name' => 'Sekolah TOA', 'npsn' => (string) random_int(10000000, 99999999)])->id]);
        $this->action($operator, $other, 'logout')->assertNotFound();
        $this->action($operator, $operator, 'logout')->assertNotFound();
        $this->action($operator, $student, 'deactivate', ['student_ids' => [$student->id, $other->id]])->assertNotFound();
        $this->assertTrue($student->fresh()->is_active);
    }

    public function test_edit_unique_nisn_and_confirmation_are_validated(): void
    {
        [$operator,$student] = $this->accounts();
        $this->action($operator, $student, 'edit', ['name' => 'Nama baru', 'nisn' => '0012345678', 'parent_email' => 'parent@example.com'])->assertSessionHasNoErrors();
        $this->assertSame('0012345678', $student->fresh()->student_identifier);
        $this->action($operator, $student, 'delete', ['confirmation' => ''])->assertSessionHasErrors('confirmation');
        $this->assertDatabaseHas('users', ['id' => $student->id]);
        $this->action($operator, $student, 'delete')->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('users', ['id' => $student->id]);
    }

    public function test_deletion_preserves_accounts_with_exam_history_and_batch_rolls_back(): void
    {
        [$operator,$student] = $this->accounts();
        $other = User::factory()->create(['role' => UserRole::Student, 'school_id' => $student->school_id]);
        $assessment = Assessment::create(['created_by' => $operator->id, 'title' => 'Try Out TOA', 'grade_level' => 6, 'duration_minutes' => 60]);
        Attempt::create(['public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'user_id' => $other->id, 'status' => 'in_progress', 'started_at' => now()]);
        $this->action($operator, $student, 'delete', ['student_ids' => [$student->id, $other->id]])->assertSessionHasErrors('student_ids');
        $this->assertDatabaseHas('users', ['id' => $student->id]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_revoked_session_is_logged_out_and_current_session_is_accepted(): void
    {
        [, $student] = $this->accounts();
        $student->forceFill(['student_session_version' => 2])->save();
        $this->actingAs($student)->withSession(['student_session_version' => 1])->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->actingAs($student)->withSession(['student_session_version' => 2])->get(route('dashboard'))->assertOk();
    }
}
