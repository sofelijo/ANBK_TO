<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RequiredSchoolSubdistrictTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_subdistrict_requires_completion_across_operator_pages_and_saving_clears_it(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678', 'settings' => ['address' => 'Jalan Pendidikan 1']]);
        $other = School::create(['name' => 'Sekolah Lain', 'npsn' => '87654321']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        foreach (['dashboard', 'school.students.index'] as $route) {
            $this->actingAs($operator)->get(route($route))->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('schoolSubdistrictRequirement.name', $school->name)
                    ->where('schoolSubdistrictRequirement.subdistricts', School::SUBDISTRICTS));
        }
        $this->from(route('dashboard'))->patch(route('school.subdistrict.update'), [
            'school_id' => $other->id, 'subdistrict' => 'Koja', 'name' => 'Nama Lain',
        ])->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
        $this->assertSame('Koja', $school->fresh()->subdistrict);
        $this->assertSame('Sekolah TOA', $school->fresh()->name);
        $this->assertSame(['address' => 'Jalan Pendidikan 1'], $school->fresh()->settings);
        $this->assertNull($other->fresh()->subdistrict);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $operator->id, 'auditable_id' => $school->id, 'action' => 'school.subdistrict_updated']);
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('schoolSubdistrictRequirement', null));
    }

    public function test_completion_requires_an_allowed_subdistrict(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        foreach (['', 'Kecamatan Lain'] as $subdistrict) {
            $this->actingAs($operator)->patch(route('school.subdistrict.update'), compact('subdistrict'))->assertSessionHasErrors('subdistrict');
        }
        $this->assertNull($school->fresh()->subdistrict);
    }

    public function test_completed_operator_schools_and_other_roles_do_not_get_the_popup(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678', 'subdistrict' => 'Cilincing']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $this->actingAs($operator)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('schoolSubdistrictRequirement', null));
        $school->update(['subdistrict' => null]);
        foreach ([UserRole::Admin, UserRole::Teacher, UserRole::Student] as $role) {
            $user = User::factory()->create(['role' => $role, 'school_id' => $school->id]);
            $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('schoolSubdistrictRequirement', null));
            $this->patch(route('school.subdistrict.update'), ['subdistrict' => 'Koja'])->assertForbidden();
        }
        $this->assertNull($school->fresh()->subdistrict);
    }
}
