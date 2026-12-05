<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use App\Services\PeakTrafficAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PeakTrafficAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_sub_admin_and_teacher_are_blocked_on_all_four_dates_only_during_sessions_one_to_three(): void
    {
        foreach ([UserRole::SubAdmin, UserRole::Teacher] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user);
            foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
                foreach (['06:30:00', '08:30:00', '10:30:00', '12:29:59'] as $time) {
                    $this->at("{$date} {$time}");
                    $this->get(route('profile.edit'))->assertStatus(423)
                        ->assertSee('Akses sementara dihentikan')
                        ->assertHeader('Cache-Control', 'no-store, private');
                }
                foreach (['06:29:59', '12:30:00', '13:00:00'] as $time) {
                    $this->at("{$date} {$time}");
                    $this->get(route('profile.edit'))->assertOk();
                }
            }
            foreach (['2026-12-06 08:00:00', '2026-12-11 08:00:00', '2027-12-07 08:00:00'] as $outside) {
                $this->at($outside);
                $this->get(route('profile.edit'))->assertOk();
            }
        }
    }

    public function test_admin_students_and_operators_keep_access_during_peak_sessions(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '30000099', 'subdistrict' => 'Koja']);
        $this->at('2026-12-09 08:30:00');
        foreach ([UserRole::Admin, UserRole::Student, UserRole::Operator] as $role) {
            $user = User::factory()->create(['role' => $role, 'school_id' => $school->id, 'grade_level' => 6]);
            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('peakTrafficPolicy', null));
        }
    }

    public function test_restriction_runs_before_bindings_shared_props_and_controller_queries_for_all_methods(): void
    {
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($teacher);
        $this->at('2026-12-07 07:00:00');
        $requests = [
            ['GET', route('dashboard')],
            ['GET', route('reports.index', ['assessment_id' => 99999, 'show_analysis' => 1])],
            ['GET', route('chat.messages.index', 99999)],
            ['GET', route('questions.show', 99999)],
            ['POST', route('questions.store')],
            ['PATCH', route('profile.update')],
            ['DELETE', route('questions.destroy', 99999)],
            ['POST', route('logout')],
        ];
        DB::enableQueryLog();
        foreach ($requests as [$method, $url]) {
            DB::flushQueryLog();
            $this->json($method, $url)->assertStatus(423)
                ->assertJsonPath('code', 'peak_session_restricted')
                ->assertJsonPath('endsAt', '2026-12-07T12:30:00+07:00');
            $this->assertSame([], DB::getQueryLog(), 'Blocked requests must not load bindings or page data.');
        }
        DB::disableQueryLog();
    }

    public function test_inertia_requests_move_to_a_static_pause_page_without_shared_data_or_assets(): void
    {
        $user = User::factory()->create(['role' => UserRole::SubAdmin]);
        $this->at('2026-12-08 10:30:00');
        $this->actingAs($user)->get(route('dashboard'), ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('access.restricted'));
        $this->get(route('access.restricted'))->assertStatus(423)
            ->assertDontSee('/build/assets', false)->assertDontSee('data-page=', false)
            ->assertDontSee('setInterval', false)->assertDontSee('fetch(', false)
            ->assertHeader('Retry-After', '7200');
    }

    public function test_restricted_roles_cannot_login_during_peak_hours_and_can_login_afterwards(): void
    {
        foreach ([UserRole::Teacher, UserRole::SubAdmin] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->at('2026-12-10 06:30:00');
            $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])
                ->assertSessionHasErrors(['email' => PeakTrafficAccess::MESSAGE]);
            $this->assertGuest();
        }
        $this->at('2026-12-10 12:30:00');
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_decision_uses_wib_even_when_application_timezone_is_utc(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 00:30:00', 'UTC'));
        $user = User::factory()->create(['role' => UserRole::Teacher]);
        $this->actingAs($user)->get(route('dashboard'))->assertStatus(423);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 05:30:00', 'UTC'));
        $this->get(route('profile.edit'))->assertOk();
    }

    private function at(string $datetime): void
    {
        $this->travelTo(CarbonImmutable::parse($datetime, 'Asia/Jakarta'));
    }
}
