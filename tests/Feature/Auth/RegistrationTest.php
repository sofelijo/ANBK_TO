<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_teacher_registration_link_opens_teacher_form(): void
    {
        $this->get('/register?account_type=teacher')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('initialAccountType', UserRole::Teacher->value));
    }

    public function test_student_registration_rejects_nisn_from_another_school(): void
    {
        $school = School::create(['name' => 'SD TOA', 'npsn' => '10000020']);
        School::create(['name' => 'SD TOA Lain', 'npsn' => '10000021']);
        User::factory()->create([
            'school_id' => $school->id, 'role' => UserRole::Student,
            'student_identifier' => '0012345678',
        ]);
        $this->post('/register', [
            'name' => 'Siswa Baru', 'parent_email' => 'orangtua@example.com',
            'npsn' => '10000021', 'account_type' => UserRole::Student->value,
            'student_identifier' => '0012345678', 'grade_level' => 6,
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertSessionHasErrors('student_identifier');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_new_student_registration_waits_for_operator_approval(): void
    {
        School::create(['name' => 'Sekolah Uji', 'npsn' => '10000004']);

        $response = $this->post('/register', [
            'name' => 'Test User',
            'parent_email' => 'test@example.com',
            'npsn' => '10000004',
            'account_type' => UserRole::Student->value,
            'student_identifier' => '0012345678',
            'grade_level' => 6,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $student = User::query()->where('parent_email', 'test@example.com')->firstOrFail();
        $this->assertGuest();
        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status');
        $this->assertSame(UserRole::Student, $student->role);
        $this->assertSame('test@example.com', $student->parent_email);
        $this->assertStringEndsWith('@toa.local', $student->email);
        $this->assertFalse($student->is_active);
        $this->assertNull($student->approved_at);
    }

    public function test_siblings_can_use_the_same_parent_email(): void
    {
        School::create(['name' => 'Sekolah Uji', 'npsn' => '10000014']);
        $basePayload = [
            'parent_email' => 'orang-tua-bersama@example.com',
            'npsn' => '10000014',
            'account_type' => UserRole::Student->value,
            'grade_level' => 6,
            'password' => 'password',
            'password_confirmation' => 'password',
        ];

        $this->post('/register', [...$basePayload, 'name' => 'Anak Pertama', 'student_identifier' => '0012345688'])
            ->assertRedirect(route('login'));
        $this->post('/register', [...$basePayload, 'name' => 'Anak Kedua', 'student_identifier' => '0012345689'])
            ->assertRedirect(route('login'));

        $this->assertDatabaseCount('users', 2);
        $this->assertSame(2, User::query()->where('parent_email', 'orang-tua-bersama@example.com')->count());
    }

    public function test_teacher_registration_waits_for_admin_approval(): void
    {
        $school = School::create(['name' => 'Sekolah Uji', 'npsn' => '10000005']);
        $admin = User::create([
            'name' => 'Admin Persetujuan',
            'email' => 'admin-persetujuan@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);

        $response = $this->post('/register', [
            'name' => 'Guru Pendaftar',
            'email' => 'guru-pendaftar@example.com',
            'npsn' => '10000005',
            'account_type' => UserRole::Teacher->value,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $teacher = User::query()->where('email', 'guru-pendaftar@example.com')->firstOrFail();
        $response->assertRedirect(route('login'));
        $response->assertSessionHas('status');
        $this->assertGuest();
        $this->assertSame(UserRole::Teacher, $teacher->role);
        $this->assertFalse($teacher->is_active);
        $this->assertNull($teacher->approved_at);
        $this->assertNull($teacher->student_identifier);
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame('Pendaftaran baru menunggu persetujuan', $admin->notifications()->firstOrFail()->data['title']);

        $this->post('/login', [
            'email' => 'guru-pendaftar@example.com',
            'password' => 'password',
        ])->assertSessionHasErrors([
            'email' => 'Akun guru Anda masih menunggu persetujuan admin sekolah.',
        ]);
        $this->assertGuest();
    }

    public function test_operator_registration_is_rejected_in_favor_of_admin_sso(): void
    {
        School::create(['name' => 'Sekolah Uji', 'npsn' => '10000015']);

        $response = $this->post('/register', [
            'name' => 'Operator Pendaftar',
            'email' => 'operator-pendaftar@example.com',
            'npsn' => '10000015',
            'account_type' => UserRole::Operator->value,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors(['account_type' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'operator-pendaftar@example.com']);
    }

    public function test_registration_requires_eight_digit_npsn_and_creates_new_school_group(): void
    {
        $payload = [
            'name' => 'Guru NPSN',
            'email' => 'guru-npsn@example.com',
            'account_type' => UserRole::Teacher->value,
            'password' => 'password',
            'password_confirmation' => 'password',
        ];

        $this->post('/register', [...$payload, 'npsn' => '1234'])
            ->assertSessionHasErrors('npsn');

        $this->post('/register', [...$payload, 'npsn' => '10000008'])
            ->assertRedirect(route('login'));

        $school = School::query()->where('npsn', '10000008')->firstOrFail();
        $teacher = User::query()->where('email', $payload['email'])->firstOrFail();

        $this->assertSame($school->id, $teacher->school_id);
        $this->assertSame('Sekolah NPSN 10000008', $school->name);
    }

    public function test_teacher_and_student_with_same_npsn_are_grouped_in_same_school(): void
    {
        $this->post(route('register'), [
            'npsn' => '10000009',
            'name' => 'Siswa Satu',
            'parent_email' => 'orang-tua-siswa@example.com',
            'account_type' => UserRole::Student->value,
            'student_identifier' => '0098765432',
            'grade_level' => 6,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
        $student = User::query()->where('student_identifier', '0098765432')->firstOrFail();

        $this->post(route('register'), [
            'name' => 'Guru Satu',
            'email' => 'guru-satu@example.com',
            'npsn' => '10000009',
            'account_type' => UserRole::Teacher->value,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
        $teacher = User::query()->where('email', 'guru-satu@example.com')->firstOrFail();

        $this->assertSame($student->school_id, $teacher->school_id);
        $this->assertDatabaseCount('schools', 1);
    }
}
