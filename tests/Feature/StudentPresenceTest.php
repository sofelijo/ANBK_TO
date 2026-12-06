<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StudentPresenceTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        Cache::flush();
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '12345678']);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id, 'is_active' => true]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id, 'grade_level' => 6, 'is_active' => true]);
        $assessment = Assessment::create(['created_by' => $operator->id, 'title' => 'Simulasi Adaptif', 'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'published']);
        $attempt = Attempt::create(['public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'user_id' => $student->id, 'status' => 'in_progress', 'started_at' => now(), 'deadline_at' => now()->addMinutes(60)]);

        return [$operator, $student, $attempt];
    }

    private function assertActivity(User $operator, bool $online, ?string $title): void
    {
        $this->actingAs($operator)->get(route('school.students.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('students.data.0.is_online', $online)->where('students.data.0.working_on', $title));
    }

    public function test_presence_tracks_online_working_and_expiry(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $this->assertActivity($operator, false, null);
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $this->assertActivity($operator, true, null);
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $this->assertActivity($operator, true, 'Simulasi Adaptif');
        $this->travel(121)->seconds();
        $this->assertActivity($operator, true, 'Simulasi Adaptif');
        $this->travel(178)->seconds();
        $this->assertActivity($operator, true, 'Simulasi Adaptif');
        $this->travel(2)->seconds();
        $this->assertActivity($operator, false, null);
    }

    public function test_completed_expired_and_foreign_attempts_are_not_shown_as_working(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $attempt->update(['status' => 'processing']);
        $this->travel(31)->seconds();
        $this->assertActivity($operator, true, null);
        $attempt->update(['status' => 'in_progress', 'deadline_at' => now()]);
        $this->travel(31)->seconds();
        $this->assertActivity($operator, true, null);
        $attempt->update(['deadline_at' => null, 'started_at' => now()->subMinutes(61)]);
        $this->travel(31)->seconds();
        $this->assertActivity($operator, true, null);
        $other = User::factory()->create(['role' => UserRole::Student]);
        $attempt->update(['user_id' => $other->id, 'deadline_at' => now()->addHour()]);
        $this->travel(31)->seconds();
        $this->assertActivity($operator, true, null);
    }

    public function test_logout_and_revoked_sessions_clear_online_status(): void
    {
        [$operator, $student] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertActivity($operator, false, null);
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $student->increment('student_session_version');
        $this->assertActivity($operator, false, null);
    }

    public function test_operator_cannot_send_student_presence_or_see_other_school_students(): void
    {
        [$operator, $student] = $this->scenario();
        $this->actingAs($operator)->postJson(route('student.presence'))->assertForbidden();
        $student->update(['school_id' => School::create(['name' => 'Sekolah Lain', 'npsn' => '87654321'])->id]);
        $this->get(route('school.students.index'))->assertInertia(fn (Assert $page) => $page->has('students.data', 0));
    }

    public function test_operator_can_refresh_one_student_without_returning_the_whole_directory(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $student->update(['last_login_at' => now()]);
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $this->travel(130)->seconds();
        $response = $this->actingAs($operator)->getJson(route('school.students.presence', $student));
        $response->assertOk()->assertJsonPath('student_id', $student->id)
            ->assertJsonPath('is_online', true)->assertJsonPath('working_on', 'Simulasi Adaptif')
            ->assertJsonStructure(['last_seen_at', 'last_login_at', 'checked_at'])
            ->assertJsonMissingPath('students')->assertJsonMissingPath('password');
        $this->assertNotNull($response->json('last_seen_at'));
        $this->assertNotNull($response->json('last_login_at'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_manual_check_does_not_treat_last_login_as_proof_of_online_presence(): void
    {
        [$operator, $student] = $this->scenario();
        $student->update(['last_login_at' => now()]);
        $this->actingAs($operator)->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('is_online', false)->assertJsonPath('last_seen_at', null);
    }

    public function test_manual_check_respects_expiry_and_revoked_sessions(): void
    {
        [$operator, $student] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'))->assertNoContent();
        $student->increment('student_session_version');
        $this->actingAs($operator)->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('is_online', false)->assertJsonPath('last_seen_at', null);
        $this->actingAs($student)->withSession(['student_session_version' => $student->student_session_version])
            ->postJson(route('student.presence'))->assertNoContent();
        $this->travel(301)->seconds();
        $this->actingAs($operator)->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('is_online', false)->assertJsonPath('working_on', null);
    }

    public function test_manual_check_is_scoped_to_the_operators_school_and_student_role(): void
    {
        [$operator, $student] = $this->scenario();
        $foreign = User::factory()->create(['role' => UserRole::Student]);
        $this->actingAs($operator)->getJson(route('school.students.presence', $foreign))->assertNotFound();
        $this->getJson(route('school.students.presence', $operator))->assertNotFound();
        $this->actingAs($student)->getJson(route('school.students.presence', $student))->assertForbidden();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->getJson(route('school.students.presence', $foreign))->assertOk();
    }

    public function test_presence_cooldown_survives_directory_reload_and_avoids_reloading_attempts(): void
    {
        [$operator, $student, $attempt] = $this->scenario();
        $this->actingAs($student)->postJson(route('student.presence'), ['attempt_id' => $attempt->public_id])->assertNoContent();
        $checkedAt = null;
        $this->actingAs($operator)->get(route('school.students.index'))->assertInertia(function (Assert $page) use (&$checkedAt): void {
            $page->where('students.data.0.refresh_after_seconds', 30);
            $checkedAt = $page->toArray()['props']['students']['data'][0]['checked_at'];
        });
        $this->travel(10)->seconds();
        DB::enableQueryLog();
        $this->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('checked_at', $checkedAt)->assertJsonPath('refresh_after_seconds', 20)
            ->assertJsonPath('working_on', 'Simulasi Adaptif');
        $attemptQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "attempts"'));
        DB::disableQueryLog();
        $this->assertCount(0, $attemptQueries);
        $this->get(route('school.students.index'))->assertInertia(fn (Assert $page) => $page
            ->where('students.data.0.checked_at', $checkedAt)->where('students.data.0.refresh_after_seconds', 20));
        $this->travel(21)->seconds();
        $fresh = $this->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('refresh_after_seconds', 30);
        $this->assertNotSame($checkedAt, $fresh->json('checked_at'));
    }

    public function test_presence_cache_is_shared_but_never_bypasses_school_authorization(): void
    {
        [$operator, $student] = $this->scenario();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $first = $this->actingAs($admin)->getJson(route('school.students.presence', $student))->assertOk();
        $this->travel(5)->seconds();
        $this->actingAs($operator)->getJson(route('school.students.presence', $student))->assertOk()
            ->assertJsonPath('checked_at', $first->json('checked_at'))->assertJsonPath('refresh_after_seconds', 25);
        $otherOperator = User::factory()->create(['role' => UserRole::Operator]);
        $this->actingAs($otherOperator)->getJson(route('school.students.presence', $student))->assertNotFound();
    }

    public function test_directory_reload_spam_is_rate_limited_on_the_server(): void
    {
        [$operator] = $this->scenario();
        $this->actingAs($operator);
        for ($i = 0; $i < 30; $i++) {
            $this->get(route('school.students.index'))->assertOk();
        }
        $this->get(route('school.students.index'))->assertStatus(429)->assertHeader('Retry-After');
    }
}
