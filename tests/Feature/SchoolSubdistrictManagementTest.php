<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolSubdistrictManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_unclassified_schools_and_set_their_subdistrict_without_changing_other_data(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678', 'timezone' => 'Asia/Jakarta', 'settings' => ['address' => 'Jalan Pendidikan 1']]);
        School::create(['name' => 'Sekolah Lengkap', 'npsn' => '87654321', 'subdistrict' => 'Koja']);
        $this->actingAs($admin)->get(route('admin.school-subdistricts.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/SchoolSubdistricts/Index')->where('schools.total', 1)
            ->where('schools.data.0.id', $school->id)->where('subdistricts', School::SUBDISTRICTS));
        $this->get(route('dashboard', ['show_data' => 1]))->assertInertia(fn (Assert $page) => $page->where('stats.unclassifiedSchools', 1));
        $this->from(route('admin.school-subdistricts.index'))->patch(route('admin.school-subdistricts.update', $school), [
            'subdistrict' => 'Cilincing', 'name' => 'Nama lain', 'npsn' => '11111111', 'settings' => [],
        ])->assertRedirect(route('admin.school-subdistricts.index'))->assertSessionHasNoErrors();
        $school->refresh();
        $this->assertSame('Cilincing', $school->subdistrict);
        $this->assertSame('Sekolah TOA', $school->name);
        $this->assertSame('12345678', $school->npsn);
        $this->assertSame('Asia/Jakarta', $school->timezone);
        $this->assertSame(['address' => 'Jalan Pendidikan 1'], $school->settings);
        $log = AuditLog::where('action', 'school.subdistrict_updated')->sole();
        $this->assertSame($admin->id, $log->actor_id);
        $this->assertSame($school->id, $log->auditable_id);
        $this->assertSame('Cilincing', $log->metadata['new_subdistrict']);
        $this->get(route('admin.school-subdistricts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('schools.total', 0));
        // The regional snapshot is shared until its refresh interval expires.
        $this->get(route('dashboard', ['show_data' => 1]))->assertInertia(fn (Assert $page) => $page->where('stats.unclassifiedSchools', 1));
        $this->travel(121)->seconds();
        $this->get(route('dashboard', ['show_data' => 1]))->assertInertia(fn (Assert $page) => $page->where('stats.unclassifiedSchools', 0));
    }

    public function test_admin_must_select_a_supported_subdistrict(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        foreach (['', 'Kecamatan Lain'] as $subdistrict) {
            $this->actingAs($admin)->patch(route('admin.school-subdistricts.update', $school), compact('subdistrict'))
                ->assertSessionHasErrors('subdistrict');
        }
        $this->assertNull($school->fresh()->subdistrict);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_other_roles_cannot_access_the_admin_list_or_change_school_subdistricts(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        foreach ([UserRole::Operator, UserRole::Teacher, UserRole::Student] as $role) {
            $user = User::factory()->create(['role' => $role, 'school_id' => $school->id]);
            $this->actingAs($user)->get(route('admin.school-subdistricts.index'))->assertForbidden();
            $this->patch(route('admin.school-subdistricts.update', $school), ['subdistrict' => 'Koja'])->assertForbidden();
        }
        $this->assertNull($school->fresh()->subdistrict);
    }
}
