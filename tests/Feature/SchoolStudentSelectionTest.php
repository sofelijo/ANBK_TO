<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolStudentSelectionTest extends TestCase
{
    use RefreshDatabase;

    private function selection(User $user, array $filters = [])
    {
        return $this->actingAs($user)->get(route('school.students.index', $filters), [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create('/')) ?? '',
            'X-Inertia-Partial-Component' => 'Schools/Students/Index',
            'X-Inertia-Partial-Data' => 'selectionStudents',
        ]);
    }

    public function test_select_all_includes_120_students_across_pages_and_never_exposes_another_school_or_passwords(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $other = School::create(['name' => 'Sekolah TOA Lain', 'npsn' => '87654321']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $students = User::factory()->count(120)->sequence(fn (Sequence $sequence) => [
            'name' => sprintf('Siswa TOA %03d', $sequence->index + 1),
            'student_identifier' => sprintf('%010d', 1000 + $sequence->index),
        ])->create(['role' => UserRole::Student, 'school_id' => $school->id, 'grade_level' => 6, 'is_active' => true]);
        User::factory()->create(['role' => UserRole::Student, 'school_id' => $other->id]);
        User::factory()->create(['role' => UserRole::Teacher, 'school_id' => $school->id]);
        $this->actingAs($operator)->get(route('school.students.index'))
            ->assertInertia(fn (Assert $page) => $page->has('students.data', 25)
                ->where('students.total', 120)->missing('selectionStudents'));
        $response = $this->selection($operator, ['school_id' => $other->id, 'page' => 2])
            ->assertOk()->assertJsonCount(120, 'props.selectionStudents')->assertJsonMissingPath('props.students');
        $rows = $response->json('props.selectionStudents');
        $this->assertSame($students->modelKeys(), array_column($rows, 'id'));
        $this->assertSame('Siswa TOA 120', $rows[119]['name']);
        foreach ($rows as $row) {
            $this->assertEqualsCanonicalizing(['id', 'name', 'nisn', 'parent_email', 'attempts_count'], array_keys($row));
        }
    }

    public function test_select_all_uses_the_same_search_grade_and_status_filters_as_the_table(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $matching = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'name' => 'Siswa Pilihan', 'grade_level' => 6, 'is_active' => true]);
        foreach ([['name' => 'Siswa Lain'], ['grade_level' => 9], ['is_active' => false]] as $override) {
            User::factory()->create([...$matching->only(['role', 'school_id', 'name', 'grade_level', 'is_active']), ...$override]);
        }
        $this->selection($operator, ['search' => 'pilihan', 'grade' => 6, 'status' => 'active'])
            ->assertOk()->assertJsonCount(1, 'props.selectionStudents')
            ->assertJsonPath('props.selectionStudents.0.id', $matching->id);
    }

    public function test_table_search_finds_names_and_nisn_beyond_the_first_page_within_the_operator_school(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $other = School::create(['name' => 'Sekolah TOA Lain', 'npsn' => '87654321']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        User::factory()->count(26)->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'name' => 'Awal', 'grade_level' => 6]);
        $matching = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id,
            'name' => 'ZAHRA PUTRI', 'student_identifier' => '0012345678', 'grade_level' => 6]);
        User::factory()->create(['role' => UserRole::Student, 'school_id' => $other->id,
            'name' => 'ZAHRA PUTRI', 'student_identifier' => '0012345679', 'grade_level' => 6]);
        foreach (['zahra', '0012345678'] as $search) {
            $this->actingAs($operator)->get(route('school.students.index', ['search' => $search]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('students.total', 1)->where('students.data.0.id', $matching->id)
                ->where('filters.search', $search));
        }
    }

    public function test_admin_selection_respects_chosen_school_and_other_roles_cannot_use_it(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $other = School::create(['name' => 'Sekolah TOA Lain', 'npsn' => '87654321']);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $matching = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
        User::factory()->create(['role' => UserRole::Student, 'school_id' => $other->id]);
        $this->selection($admin, ['school_id' => $school->id])->assertOk()
            ->assertJsonCount(1, 'props.selectionStudents')->assertJsonPath('props.selectionStudents.0.id', $matching->id);
        foreach ([UserRole::Teacher, UserRole::Student] as $role) {
            $this->selection(User::factory()->create(['role' => $role, 'school_id' => $school->id]))->assertForbidden();
        }
    }
}
