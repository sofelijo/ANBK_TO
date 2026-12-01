<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors([
            'password' => 'Password salah. Periksa kembali password Anda.',
        ]);

        $this->assertGuest();
    }

    public function test_unknown_staff_email_shows_a_specific_error(): void
    {
        $this->post('/login', [
            'email' => 'tidak.terdaftar@toa.local',
            'password' => 'password',
        ])->assertSessionHasErrors([
            'email' => 'Email tidak terdaftar. Periksa kembali email Anda atau daftar akun baru.',
        ]);

        $this->assertGuest();
    }

    public function test_inactive_users_cannot_authenticate(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_unknown_student_cannot_create_account_from_login_form(): void
    {
        $this->post(route('student-login'), [
            'nisn' => '0012345678',
        ])->assertSessionHasErrors([
            'nisn' => 'Akun belum terdaftar. Silakan daftar sebagai murid terlebih dahulu.',
        ]);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_existing_student_can_login_without_entering_their_name(): void
    {
        $school = School::create([
            'name' => 'SD Negeri Uji',
            'npsn' => '10001002',
        ]);
        $student = User::factory()->create([
            'school_id' => $school->id,
            'role' => UserRole::Student,
            'student_identifier' => '0012345679',
            'grade_level' => 6,
            'is_active' => true,
        ]);

        $response = $this->post(route('student-login'), [
            'nisn' => $student->student_identifier,
        ]);

        $this->assertAuthenticatedAs($student);
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $student->id,
            'action' => 'student.logged_in_without_password',
        ]);
    }

    public function test_pending_student_cannot_login_before_operator_approval(): void
    {
        $school = School::create([
            'name' => 'SD Negeri Uji',
            'npsn' => '10001003',
        ]);

        User::factory()->create([
            'school_id' => $school->id,
            'role' => UserRole::Student,
            'student_identifier' => '0012345680',
            'is_active' => false,
            'approved_at' => null,
        ]);

        $this->post(route('student-login'), [
            'nisn' => '0012345680',
        ])->assertSessionHasErrors([
            'nisn' => 'Pendaftaran akun masih menunggu persetujuan operator sekolah.',
        ]);

        $this->assertGuest();
    }

    public function test_inactive_student_cannot_login_with_nisn(): void
    {
        $school = School::create([
            'name' => 'SD Negeri Uji',
            'npsn' => '10001004',
        ]);
        User::factory()->create([
            'school_id' => $school->id,
            'role' => UserRole::Student,
            'student_identifier' => '0012345681',
            'is_active' => false,
        ]);

        $this->post(route('student-login'), [
            'nisn' => '0012345681',
        ])->assertSessionHasErrors('nisn');

        $this->assertGuest();
    }

    public function test_student_login_validates_identifiers_and_is_rate_limited(): void
    {
        $this->post(route('student-login'), [
            'nisn' => '5678',
        ])->assertSessionHasErrors(['nisn']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('student-login'), [
                'npsn' => (string) (10001999 + $attempt),
                'nisn' => '0012345699',
            ])->assertSessionHasErrors('nisn');
        }

        $this->post(route('student-login'), [
            'npsn' => '10001999',
            'nisn' => '0012345699',
        ])->assertSessionHasErrors(['nisn' => trans('auth.throttle', ['seconds' => 60, 'minutes' => 1])]);

        $this->assertGuest();
        $this->assertDatabaseMissing('schools', ['npsn' => '10001999']);
    }

    public function test_login_derives_school_from_nisn_and_ignores_submitted_npsn(): void
    {
        $school = School::create(['name' => 'SD TOA', 'npsn' => '10001005']);
        $student = User::factory()->create([
            'school_id' => $school->id, 'role' => UserRole::Student,
            'student_identifier' => '0012345682', 'is_active' => true,
            'student_password_required' => true,
        ]);
        $this->post(route('student-login'), [
            'nisn' => '0012345682', 'password' => 'password', 'npsn' => 'wrong-school',
        ])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($student);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $student->id, 'action' => 'student.logged_in_with_password']);
    }

    public function test_duplicate_legacy_nisn_does_not_log_into_an_arbitrary_school(): void
    {
        foreach (['10001006', '10001007'] as $npsn) {
            $school = School::create(['name' => 'SD TOA', 'npsn' => $npsn]);
            User::factory()->create([
                'school_id' => $school->id, 'role' => UserRole::Student,
                'student_identifier' => '0012345683', 'is_active' => true,
            ]);
        }
        $this->post(route('student-login'), ['nisn' => '0012345683'])
            ->assertSessionHasErrors(['nisn' => 'NISN terdaftar pada lebih dari satu akun. Hubungi operator sekolah untuk memperbaiki data akun.']);
        $this->assertGuest();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_student_login_discards_saved_operator_destination_and_opens_student_dashboard(): void
    {
        $school = School::create(['name' => 'SD TOA', 'npsn' => '10001008']);
        $student = User::factory()->create([
            'school_id' => $school->id, 'role' => UserRole::Student,
            'student_identifier' => '0012345684', 'grade_level' => 6,
            'is_active' => true, 'email_verified_at' => now(),
            'student_password_required' => true,
        ]);
        $this->get(route('school.students.index'))->assertRedirect(route('login'));
        $this->assertSame(route('school.students.index'), session('url.intended'));

        $this->post(route('student-login'), ['nisn' => '0012345684', 'password' => 'password'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($student);
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('mode', 'student'));
        $this->get(route('school.students.index'))->assertForbidden();
    }
}
