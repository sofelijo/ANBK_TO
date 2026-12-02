<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentLoginCardsTest extends TestCase
{
    use RefreshDatabase;

    private function accounts(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $student = User::factory()->create([
            'role' => UserRole::Student, 'school_id' => $school->id, 'name' => 'Siswa TOA',
            'student_identifier' => '0012345678', 'password' => '000123',
            'student_password_required' => true, 'is_active' => true,
        ]);

        return [$operator, $student];
    }

    public function test_operator_can_prepare_cards_with_existing_passwords_without_changing_accounts_or_storing_credentials(): void
    {
        [$operator, $student] = $this->accounts();
        $before = $student->fresh()->getRawOriginal();
        $response = $this->actingAs($operator)->postJson(route('school.students.login-cards'), [
            'students' => [['id' => $student->id, 'password' => '000123', 'name' => 'Nama yang salah', 'nisn' => '9999999999']],
        ])->assertOk()->assertJsonPath('cards.0.name', 'Siswa TOA')
            ->assertJsonPath('cards.0.nisn', '0012345678')->assertJsonPath('cards.0.password', '000123')
            ->assertJsonPath('cards.0.school_name', 'Sekolah TOA')
            ->assertJsonPath('loginUrl', preg_replace('#^https?://#', '', rtrim(config('app.url'), '/').'/login'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($before, $student->fresh()->getRawOriginal());
        $this->assertSame([
            'student_ids' => [$student->id], 'count' => 1,
        ], AuditLog::where('action', 'students.login_cards.prepared')->sole()->metadata);
        $response->assertSessionMissing('_old_input');
        $this->assertArrayNotHasKey('password', $student->fresh()->toArray());
    }

    public function test_card_password_preserves_leading_and_trailing_spaces(): void
    {
        [$operator, $student] = $this->accounts();
        $student->update(['password' => ' belajar6 ']);
        $this->actingAs($operator)->postJson(route('school.students.login-cards'), [
            'students' => [['id' => $student->id, 'password' => ' belajar6 ']],
        ])->assertOk()->assertJsonPath('cards.0.password', ' belajar6 ');
    }

    public function test_wrong_password_rejects_entire_batch_with_row_errors_and_does_not_flash_passwords(): void
    {
        [$operator, $student] = $this->accounts();
        $other = User::factory()->create([
            'role' => UserRole::Student, 'school_id' => $student->school_id,
            'student_identifier' => '0012345679', 'is_active' => true,
            'password' => $student->password,
        ]);
        $before = $student->password;
        $this->actingAs($operator)->postJson(route('school.students.login-cards'), [
            'students' => [
                ['id' => $student->id, 'password' => '000123'],
                ['id' => $other->id, 'password' => 'tidakcocok'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('students.1.password')
            ->assertJsonMissingPath('cards')->assertSessionMissing('_old_input');
        $this->assertSame($before, $student->fresh()->password);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'students.login_cards.prepared']);
    }

    public function test_operator_cannot_print_foreign_school_non_student_or_students_without_a_school(): void
    {
        [$operator, $student] = $this->accounts();
        $otherSchool = School::create(['name' => 'Sekolah TOA Lain', 'npsn' => '87654321']);
        $foreign = User::factory()->create(['role' => UserRole::Student, 'school_id' => $otherSchool->id]);
        $withoutSchool = User::factory()->create(['role' => UserRole::Student, 'school_id' => null]);
        foreach ([$foreign, $operator, $withoutSchool] as $forbidden) {
            $this->actingAs($operator)->postJson(route('school.students.login-cards'), [
                'students' => [
                    ['id' => $student->id, 'password' => '000123'],
                    ['id' => $forbidden->id, 'password' => '000123'],
                ],
            ])->assertNotFound()->assertJsonMissingPath('cards');
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'students.login_cards.prepared']);
    }

    public function test_admin_can_prepare_students_cards_across_schools(): void
    {
        [, $student] = $this->accounts();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->postJson(route('school.students.login-cards'), [
            'students' => [['id' => $student->id, 'password' => '000123']],
        ])->assertOk()->assertJsonPath('cards.0.id', $student->id);
    }

    public function test_teacher_student_and_guest_cannot_prepare_cards(): void
    {
        [, $student] = $this->accounts();
        $payload = ['students' => [['id' => $student->id, 'password' => '000123']]];
        $this->postJson(route('school.students.login-cards'), $payload)->assertUnauthorized();
        foreach ([UserRole::Teacher, UserRole::Student] as $role) {
            $user = User::factory()->create(['role' => $role, 'school_id' => $student->school_id]);
            $this->actingAs($user)->postJson(route('school.students.login-cards'), $payload)->assertForbidden();
        }
    }

    public function test_inactive_accounts_and_invalid_nisn_cannot_produce_login_cards(): void
    {
        [$operator, $student] = $this->accounts();
        $student->update(['is_active' => false]);
        $payload = ['students' => [['id' => $student->id, 'password' => '000123']]];
        $this->actingAs($operator)->postJson(route('school.students.login-cards'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('students.0.password');
        $student->update(['is_active' => true, 'student_identifier' => '123']);
        $this->postJson(route('school.students.login-cards'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('students.0.password');
    }

    public function test_empty_duplicate_and_oversized_requests_are_rejected(): void
    {
        [$operator, $student] = $this->accounts();
        $entry = ['id' => $student->id, 'password' => '000123'];
        $this->actingAs($operator)->postJson(route('school.students.login-cards'), ['students' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('students');
        $this->postJson(route('school.students.login-cards'), ['students' => [$entry, $entry]])
            ->assertUnprocessable()->assertJsonValidationErrors('students.0.id');
        $this->postJson(route('school.students.login-cards'), ['students' => array_fill(0, 101, $entry)])
            ->assertUnprocessable()->assertJsonValidationErrors('students');
    }

    public function test_120_selected_students_can_be_prepared_in_batches_without_changing_passwords(): void
    {
        [$operator, $student] = $this->accounts();
        $others = User::factory()->count(119)->sequence(fn ($sequence) => [
            'student_identifier' => sprintf('%010d', 1000 + $sequence->index),
        ])->create([
            'role' => UserRole::Student, 'school_id' => $student->school_id,
            'is_active' => true, 'password' => $student->password,
        ]);
        $students = collect([$student])->concat($others);
        $cards = [];
        foreach ($students->chunk(100) as $batch) {
            $response = $this->actingAs($operator)->postJson(route('school.students.login-cards'), [
                'students' => $batch->map(fn (User $user): array => ['id' => $user->id, 'password' => '000123'])->values()->all(),
            ])->assertOk()->assertJsonCount($batch->count(), 'cards');
            $cards = [...$cards, ...$response->json('cards')];
        }
        $this->assertCount(120, $cards);
        $this->assertSame($students->pluck('id')->all(), array_column($cards, 'id'));
        $this->assertSame($student->password, $others->last()->fresh()->password);
    }
}
