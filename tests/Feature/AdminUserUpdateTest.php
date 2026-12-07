<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminUserUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_edit_user_from_another_school_without_changing_password_or_approval(): void
    {
        [$admin, $user] = $this->users();
        $school = School::create(['name' => 'Sekolah Tujuan TOA', 'npsn' => '10000081']);
        $password = $user->password;
        $this->actingAs($admin)->patch(route('admin.users.update', $user), [
            ...$this->payload($user), 'name' => 'Nama Diperbarui', 'email' => 'updated@example.com',
            'school_id' => $school->id, 'password' => 'unwanted-password', 'is_active' => true,
            'approved_at' => now()->toDateTimeString(),
        ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');
        $user->refresh();
        $this->assertSame('Nama Diperbarui', $user->name);
        $this->assertSame('updated@example.com', $user->email);
        $this->assertSame($school->id, $user->school_id);
        $this->assertSame($password, $user->password);
        $this->assertFalse($user->is_active);
        $this->assertNull($user->approved_at);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'user.updated', 'auditable_id' => $user->id]);
    }

    public function test_student_can_be_updated_with_same_email_and_identifier(): void
    {
        [$admin, $user] = $this->users();
        $user->update(['role' => UserRole::Student, 'student_identifier' => '0012345601', 'grade_level' => 6]);
        $this->actingAs($admin)->patch(route('admin.users.update', $user), [
            ...$this->payload($user), 'grade_level' => 9, 'parent_email' => 'parent@example.com',
        ])->assertSessionHasNoErrors();
        $this->assertSame(9, $user->fresh()->grade_level);
        $this->assertSame('parent@example.com', $user->fresh()->parent_email);
    }

    public function test_validation_rejects_duplicate_identifiers_and_invalid_data_without_saving(): void
    {
        [$admin, $user] = $this->users();
        $other = User::factory()->create(['student_identifier' => '0012345602']);
        $base = [...$this->payload($user), 'role' => 'student', 'student_identifier' => '0012345603', 'grade_level' => 6];
        foreach ([
            ['email', $other->email], ['student_identifier', $other->student_identifier],
            ['school_id', 999999], ['role', 'invalid-role'], ['name', ''], ['email', 'bad-email'],
            ['grade_level', 7], ['student_identifier', ''], ['parent_email', 'bad-email'],
        ] as [$field, $value]) {
            $this->actingAs($admin)->patch(route('admin.users.update', $user), [...$base, $field => $value])
                ->assertSessionHasErrors($field);
        }
        $this->assertSame(UserRole::Teacher, $user->fresh()->role);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'user.updated']);
    }

    public function test_changing_student_role_clears_student_fields_and_keeps_approval(): void
    {
        [$admin, $user] = $this->users();
        $user->update(['role' => UserRole::Student, 'student_identifier' => '0012345604', 'grade_level' => 6, 'parent_email' => 'parent@example.com', 'is_active' => true, 'approved_at' => now(), 'approved_by' => $admin->id]);
        $approvedAt = $user->approved_at;
        $this->actingAs($admin)->patch(route('admin.users.update', $user), [...$this->payload($user), 'role' => 'teacher'])
            ->assertSessionHasNoErrors();
        $user->refresh();
        $this->assertSame(UserRole::Teacher, $user->role);
        $this->assertNull($user->student_identifier);
        $this->assertNull($user->grade_level);
        $this->assertNull($user->parent_email);
        $this->assertTrue($user->is_active);
        $this->assertTrue($approvedAt->equalTo($user->approved_at));
    }

    public function test_changing_operator_role_unlinks_sso_and_invalidates_old_reset_token(): void
    {
        [$admin, $user] = $this->users();
        $user->update(['role' => UserRole::Operator]);
        DB::table('external_identities')->insert(['user_id' => $user->id, 'issuer' => 'https://admin.example.com', 'subject' => 'operator-1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'old-token']);
        $this->actingAs($admin)->patch(route('admin.users.update', $user), [
            ...$this->payload($user), 'role' => 'teacher', 'email' => 'new-teacher@example.com',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('external_identities', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertSame(1, $user->fresh()->student_session_version);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_admin_can_promote_other_roles_to_admin_without_a_school(): void
    {
        [$admin, $user] = $this->users();
        $password = $user->password;

        foreach ([UserRole::SubAdmin, UserRole::Operator, UserRole::Teacher, UserRole::Student] as $role) {
            $user->update([
                'role' => $role, 'student_identifier' => '0012345605',
                'grade_level' => 6, 'parent_email' => 'parent@example.com',
            ]);
            DB::table('external_identities')->insert([
                'user_id' => $user->id, 'issuer' => 'https://admin.example.com',
                'subject' => 'promoted-user', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $sessionVersion = $user->student_session_version;

            $this->actingAs($admin)->patch(route('admin.users.update', $user), [
                ...$this->payload($user), 'role' => 'admin', 'school_id' => null,
            ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('success');

            $user->refresh();
            $this->assertSame(UserRole::Admin, $user->role);
            $this->assertNull($user->school_id);
            $this->assertNull($user->student_identifier);
            $this->assertNull($user->grade_level);
            $this->assertNull($user->parent_email);
            $this->assertSame($password, $user->password);
            $this->assertFalse($user->is_active);
            $this->assertNull($user->approved_at);
            $this->assertSame($sessionVersion + 1, $user->student_session_version);
            $this->assertDatabaseMissing('external_identities', ['user_id' => $user->id]);
            $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'user.updated', 'auditable_id' => $user->id]);
        }
    }

    public function test_admin_can_edit_own_details_but_admin_role_cannot_be_removed(): void
    {
        [$admin] = $this->users();
        $this->actingAs($admin)->patch(route('admin.users.update', $admin), [
            ...$this->payload($admin), 'name' => 'Admin Diperbarui', 'school_id' => null,
        ])->assertSessionHasNoErrors();
        $this->assertSame('Admin Diperbarui', $admin->fresh()->name);
        $this->assertNull($admin->fresh()->school_id);
        $this->actingAs($admin)->patch(route('admin.users.update', $admin), [
            ...$this->payload($admin), 'role' => 'teacher',
        ])->assertSessionHasErrors('role');
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_only_admins_can_edit_users_and_archived_accounts_cannot_be_edited(): void
    {
        [$admin, $user] = $this->users();
        foreach ([UserRole::SubAdmin, UserRole::Teacher, UserRole::Operator, UserRole::Student] as $role) {
            $user->update(['role' => $role, 'is_active' => true]);
            $this->actingAs($user)->patch(route('admin.users.update', $admin), $this->payload($admin))->assertForbidden();
            $this->actingAs($user)->patch(route('admin.users.update', $user), [
                ...$this->payload($user), 'role' => 'admin',
            ])->assertForbidden();
            $this->assertSame($role, $user->fresh()->role);
        }
        Auth::logout();
        $this->patch(route('admin.users.update', $user), $this->payload($user))->assertRedirect(route('login'));
        $user->delete();
        $this->actingAs($admin)->patch(route('admin.users.update', $user), $this->payload($user))->assertNotFound();
    }

    private function payload(User $user): array
    {
        return $user->only(['name', 'email', 'school_id', 'parent_email', 'student_identifier', 'grade_level']) + ['role' => $user->role->value];
    }

    private function users(): array
    {
        $school = School::create(['name' => 'Sekolah Edit TOA', 'npsn' => '10000080']);

        return [
            User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]),
            User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher, 'is_active' => false, 'approved_at' => null]),
        ];
    }
}
