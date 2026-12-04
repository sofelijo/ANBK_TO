<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminUserWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_deactivate_school_user(): void
    {
        [$admin] = $this->users();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Murid Baru',
            'email' => 'murid-baru@example.com',
            'password' => 'password123',
            'school_id' => $admin->school_id,
            'role' => UserRole::Student->value,
            'student_identifier' => 'S-100',
            'grade_level' => 6,
        ])->assertRedirect();

        $student = User::query()->where('email', 'murid-baru@example.com')->firstOrFail();
        $this->assertTrue($student->is_active);
        $this->assertNotNull($student->approved_at);
        $this->assertSame($admin->id, $student->approved_by);

        $this->actingAs($admin)
            ->patch(route('admin.users.toggle-active', $student))
            ->assertRedirect();

        $this->assertFalse($student->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'user.status_changed',
        ]);
    }

    public function test_admin_can_approve_pending_teacher_registration(): void
    {
        [$admin] = $this->users();
        $teacher = User::create([
            'school_id' => $admin->school_id,
            'name' => 'Guru Menunggu',
            'email' => 'guru-menunggu@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingCount', 1)
                ->where('users.data.0.id', $teacher->id));

        $this->actingAs($admin)
            ->patch(route('admin.users.approve', $teacher))
            ->assertRedirect()
            ->assertSessionHas('success');

        $teacher->refresh();
        $this->assertTrue($teacher->is_active);
        $this->assertNotNull($teacher->approved_at);
        $this->assertSame($admin->id, $teacher->approved_by);
        $this->assertNotNull($teacher->email_verified_at);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'user.approved',
            'auditable_type' => User::class,
            'auditable_id' => $teacher->id,
        ]);

        Auth::logout();
        $this->post('/login', [
            'email' => 'guru-menunggu@example.com',
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($teacher);
    }

    public function test_admin_can_see_and_approve_pending_teacher_from_another_school(): void
    {
        [$admin] = $this->users();
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '10000007']);
        $teacher = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Guru Lintas Sekolah',
            'email' => 'guru-lintas-sekolah@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['status' => 'pending']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingCount', 1)
                ->where('users.data.0.id', $teacher->id)
                ->where('users.data.0.school.npsn', '10000007'));

        $this->actingAs($admin)
            ->patch(route('admin.users.approve', $teacher))
            ->assertRedirect()
            ->assertSessionHas('success');

        $teacher->refresh();
        $this->assertTrue($teacher->is_active);
        $this->assertSame($admin->id, $teacher->approved_by);
    }

    public function test_approved_teacher_from_another_school_remains_visible_in_global_teacher_list(): void
    {
        [$admin] = $this->users();
        $otherSchool = School::create(['name' => 'Sekolah Lain Aktif', 'npsn' => '10000027']);
        $teacher = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Guru Lintas Aktif',
            'email' => 'guru-lintas-aktif@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
            'is_active' => true,
            'approved_at' => now(),
            'approved_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get('/admin/users?role=teacher&search=&status=')
            ->assertInertia(fn (Assert $page) => $page
                ->where('users.data', fn ($users) => collect($users)->contains('id', $teacher->id))
                ->where('users.data', fn ($users) => collect($users)->contains(
                    fn (array $user): bool => data_get($user, 'school.npsn') === '10000027',
                )));
    }

    public function test_admin_can_toggle_user_from_another_school(): void
    {
        [$admin] = $this->users();
        $otherSchool = School::create(['name' => 'Sekolah Lain Kelola', 'npsn' => '10000037']);
        $teacher = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Guru Lintas Kelola',
            'email' => 'guru-lintas-kelola@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.toggle-active', $teacher))
            ->assertRedirect();

        $this->assertFalse($teacher->fresh()->is_active);
    }

    public function test_admin_can_approve_operator_from_another_school(): void
    {
        [$admin] = $this->users();
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '10000017']);
        $operator = User::create([
            'school_id' => $otherSchool->id,
            'name' => 'Operator Sekolah Lain',
            'email' => 'operator-sekolah-lain@example.com',
            'password' => 'password',
            'role' => UserRole::Operator,
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->patch(route('admin.users.approve', $operator))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertTrue($operator->fresh()->is_active);
        $this->assertSame($admin->id, $operator->fresh()->approved_by);
    }

    public function test_admin_can_create_school_operator(): void
    {
        [$admin] = $this->users();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Operator Baru',
            'email' => 'operator-baru@example.com',
            'password' => 'password123',
            'school_id' => $admin->school_id,
            'role' => UserRole::Operator->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'school_id' => $admin->school_id,
            'email' => 'operator-baru@example.com',
            'role' => UserRole::Operator->value,
            'is_active' => true,
        ]);
    }

    public function test_teacher_cannot_open_user_administration(): void
    {
        [, $teacher] = $this->users();

        $this->actingAs($teacher)->get(route('admin.users.index'))->assertForbidden();
    }

    public function test_admin_can_reset_teacher_password_then_teacher_can_login_and_change_it(): void
    {
        [$admin, $teacher] = $this->users();
        $teacher->forceFill(['remember_token' => 'old-token'])->save();

        $this->actingAs($admin)->from(route('admin.users.index'))
            ->patch(route('admin.users.reset-password', $teacher), [
                'password_mode' => 'default',
                'password' => 'ignored-custom-password',
            ])->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $teacher->refresh();
        $this->assertTrue(Hash::check('12345678', $teacher->password));
        $this->assertFalse(Hash::check('password', $teacher->password));
        $this->assertNotSame('old-token', $teacher->remember_token);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'user.password_reset',
            'auditable_type' => User::class,
            'auditable_id' => $teacher->id,
            'metadata' => null,
        ]);

        Auth::logout();
        $this->post('/login', [
            'email' => $teacher->email,
            'password' => '12345678',
        ])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($teacher);

        $this->from('/profile')->put('/password', [
            'current_password' => '12345678',
            'password' => 'password-baru-guru',
            'password_confirmation' => 'password-baru-guru',
        ])->assertRedirect('/profile')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('password-baru-guru', $teacher->refresh()->password));
    }

    public function test_admin_can_reset_custom_password_for_user_from_another_school(): void
    {
        [$admin, $teacher] = $this->users();
        $school = School::create(['name' => 'Sekolah Reset', 'npsn' => '10000047']);
        $teacher->update(['school_id' => $school->id, 'is_active' => false]);

        $this->actingAs($admin)->patch(route('admin.users.reset-password', $teacher), [
            'password_mode' => 'custom',
            'password' => 'custom-password-guru',
            'password_confirmation' => 'custom-password-guru',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('custom-password-guru', $teacher->refresh()->password));
        $this->assertFalse($teacher->is_active);
        $this->assertSame($school->id, $teacher->school_id);
    }

    public function test_reset_password_validates_mode_and_custom_password(): void
    {
        [$admin, $teacher] = $this->users();
        foreach ([
            [[], 'password_mode'],
            [['password_mode' => 'invalid'], 'password_mode'],
            [['password_mode' => 'custom'], 'password'],
            [['password_mode' => 'custom', 'password' => 'short', 'password_confirmation' => 'short'], 'password'],
            [['password_mode' => 'custom', 'password' => 'custom-password', 'password_confirmation' => 'different'], 'password'],
        ] as [$payload, $error]) {
            $this->actingAs($admin)->patch(route('admin.users.reset-password', $teacher), $payload)
                ->assertSessionHasErrors($error);
            $this->assertTrue(Hash::check('password', $teacher->refresh()->password));
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.password_reset']);
    }

    public function test_non_admins_cannot_reset_other_users_passwords(): void
    {
        [$admin, $teacher] = $this->users();
        foreach ([UserRole::Teacher, UserRole::Operator, UserRole::Student] as $role) {
            $teacher->update(['role' => $role]);
            $this->actingAs($teacher)->patch(route('admin.users.reset-password', $admin), [
                'password_mode' => 'default',
            ])->assertForbidden();
        }
        $this->assertTrue(Hash::check('password', $admin->refresh()->password));
        Auth::logout();
        $this->patch(route('admin.users.reset-password', $admin), [
            'password_mode' => 'default',
        ])->assertRedirect(route('login'));
    }

    public function test_admin_must_use_profile_to_change_own_password(): void
    {
        [$admin] = $this->users();
        $this->actingAs($admin)->patch(route('admin.users.reset-password', $admin), [
            'password_mode' => 'default',
        ])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $admin->refresh()->password));
    }

    public function test_rejection_releases_email_for_registration_with_another_role(): void
    {
        [$admin, $teacher] = $this->users();
        $teacher->update(['is_active' => false, 'approved_at' => null]);
        $email = $teacher->email;

        $this->actingAs($admin)->patch(route('admin.users.reject', $teacher))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($teacher);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.rejected', 'auditable_id' => $teacher->id]);
        $this->actingAs($admin)->get(route('admin.users.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pendingCount', 0)
                ->where('users.data', fn ($users) => ! collect($users)->contains('id', $teacher->id)));

        Auth::logout();
        $this->post('/register', [
            'name' => 'Pendaftar Ulang', 'email' => $email, 'parent_email' => $email,
            'password' => 'password123', 'password_confirmation' => 'password123',
            'npsn' => $admin->school->npsn, 'account_type' => UserRole::Student->value,
            'student_identifier' => '0012345699', 'grade_level' => 6,
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['parent_email' => $email, 'role' => 'student', 'deleted_at' => null]);
    }

    public function test_deletion_releases_identifiers_and_revokes_credentials(): void
    {
        [$admin, $teacher] = $this->users();
        $teacher->update(['student_identifier' => '0012345688']);
        $email = $teacher->email;
        DB::table('password_reset_tokens')->insert([
            'email' => $email, 'token' => 'old-token', 'created_at' => now(),
        ]);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $teacher))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($teacher);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'auditable_id' => $teacher->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $email]);
        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseMissing('users', ['student_identifier' => '0012345688']);
        $this->assertDatabaseHas('users', ['id' => $teacher->id, 'is_active' => false]);
        $this->actingAs($admin)->patch(route('admin.users.approve', $teacher))->assertNotFound();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Operator Pengganti', 'email' => $email, 'password' => 'password123',
            'school_id' => $admin->school_id, 'role' => UserRole::Operator->value,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => $email, 'role' => 'operator', 'deleted_at' => null]);
        Auth::logout();
        $this->post('/login', ['email' => $email, 'password' => 'password'])
            ->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_deletion_keeps_existing_exam_history_accessible(): void
    {
        [$admin, $teacher] = $this->users();
        $student = User::factory()->create(['school_id' => $admin->school_id, 'role' => UserRole::Student]);
        $subject = Subject::create(['name' => 'Literasi TOA', 'code' => 'literasi-toa']);
        $assessment = Assessment::create([
            'created_by' => $teacher->id, 'subject_id' => $subject->id, 'title' => 'Simulasi Adaptif',
            'grade_level' => 6, 'duration_minutes' => 30, 'status' => 'published',
        ]);
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
            'user_id' => $student->id, 'status' => 'submitted', 'started_at' => now(), 'submitted_at' => now(),
        ]);
        foreach ([$teacher, $student] as $user) {
            $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id, 'user_id' => $student->id]);
        $this->assertSame($student->name, $attempt->fresh()->student->name);
        $this->assertSame($teacher->name, $assessment->fresh()->creator->name);
    }

    public function test_rejection_requires_pending_registration_and_removal_protects_admins(): void
    {
        [$admin, $teacher] = $this->users();
        $this->actingAs($admin)->patch(route('admin.users.reject', $teacher))
            ->assertSessionHasErrors('user');
        $this->actingAs($admin)->delete(route('admin.users.destroy', $admin))
            ->assertSessionHasErrors('user');
        $otherAdmin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->delete(route('admin.users.destroy', $otherAdmin))
            ->assertSessionHasErrors('user');
        $this->assertNotNull($admin->fresh());
        $this->assertNotNull($teacher->fresh());
        $this->assertNotNull($otherAdmin->fresh());
    }

    public function test_non_admins_cannot_reject_or_delete_users(): void
    {
        [$admin, $teacher] = $this->users();
        foreach ([UserRole::Teacher, UserRole::Operator, UserRole::Student] as $role) {
            $teacher->update(['role' => $role]);
            $this->actingAs($teacher)->patch(route('admin.users.reject', $admin))->assertForbidden();
            $this->actingAs($teacher)->delete(route('admin.users.destroy', $admin))->assertForbidden();
        }
        Auth::logout();
        $this->delete(route('admin.users.destroy', $teacher))->assertRedirect(route('login'));
        $this->patch(route('admin.users.reject', $teacher))->assertRedirect(route('login'));
    }

    private function users(): array
    {
        $school = School::create(['name' => 'Sekolah Admin', 'npsn' => '10000006']);
        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'Admin',
            'email' => 'admin-test@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'email_verified_at' => now(),
        ]);
        $teacher = User::create([
            'school_id' => $school->id,
            'name' => 'Guru',
            'email' => 'teacher-admin-test@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
        ]);

        return [$admin, $teacher];
    }
}
