<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\AdminSsoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminSsoTest extends TestCase
{
    use RefreshDatabase;

    private array $pending;

    public function test_http_is_allowed_only_for_opted_in_local_loopback_configuration(): void
    {
        config([
            'admin_sso.issuer' => 'http://127.0.0.1:5002',
            'admin_sso.redirect_uri' => 'http://127.0.0.1:8000/auth/sso/admin/callback',
        ]);
        $sso = app(AdminSsoService::class);
        $this->assertFalse($sso->enabled());
        config(['admin_sso.allow_local_http' => true]);
        $this->app->detectEnvironment(fn () => 'local');
        $this->assertTrue($sso->enabled());
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFalse($sso->enabled());
        $this->app->detectEnvironment(fn () => 'local');
        config(['admin_sso.issuer' => 'http://admin.sudindikju2.com']);
        $this->assertFalse($sso->enabled());
    }

    public function test_lan_http_requires_explicit_host_opt_in_and_local_environment(): void
    {
        config([
            'admin_sso.allow_local_http' => true,
            'admin_sso.issuer' => 'http://192.168.1.10:5002',
            'admin_sso.redirect_uri' => 'http://192.168.1.10:8000/auth/sso/admin/callback',
        ]);
        $this->app->detectEnvironment(fn () => 'local');
        $sso = app(AdminSsoService::class);
        $this->assertFalse($sso->enabled());
        config(['admin_sso.local_http_hosts' => ['192.168.1.10']]);
        $this->assertTrue($sso->enabled());
        config(['admin_sso.issuer' => 'http://192.168.1.11:5002']);
        $this->assertFalse($sso->enabled());
        config(['admin_sso.issuer' => 'http://192.168.1.10:5002']);
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFalse($sso->enabled());
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'admin_sso.enabled' => true,
            'admin_sso.issuer' => 'https://admin.sudindikju2.com',
            'admin_sso.client_secret' => str_repeat('s', 48),
            'admin_sso.redirect_uri' => 'https://toa.sudindikju2.com/auth/sso/admin/callback',
        ]);
        $this->pending = ['state' => str_repeat('a', 43), 'verifier' => str_repeat('v', 43), 'expires_at' => now()->addMinutes(10)->timestamp];
        Http::preventStrayRequests();
    }

    private function identity(): array
    {
        return [
            'issuer' => config('admin_sso.issuer'), 'audience' => 'toa',
            'user' => ['id' => 7, 'sub' => 'dashboard:7', 'name' => 'Operator Sekolah', 'email' => 'operator@example.test', 'role' => 'operator'],
            'school' => ['npsn' => '00123456', 'name' => 'SD Uji TOA', 'jenjang' => 'SD', 'subdistrict' => 'CILINCING',
                'source_id' => 10, 'active' => true, 'source_updated_at' => '2026-11-29T10:00:00+00:00'],
        ];
    }

    private function mockIdentity(?array $identity = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([config('admin_sso.issuer').'/api/sso/toa/token' => Http::response($identity ?? $this->identity())]);
    }

    private function finishCallback(array $query = [])
    {
        return $this->get(route('admin-sso.callback', [
            'state' => $this->pending['state'], 'code' => str_repeat('c', 43), ...$query,
        ]));
    }

    private function exchange()
    {
        return $this->withSession(['admin_sso' => $this->pending])->finishCallback();
    }

    private function logout(): void
    {
        $this->post(route('logout'))->assertRedirect('/');
        $this->app['auth']->forgetGuards();
    }

    public function test_redirect_binds_random_state_and_s256_pkce_to_the_session(): void
    {
        $response = $this->get(route('admin-sso.redirect'));
        $response->assertRedirect();
        $response->assertHeader('Cache-Control', 'no-store, private');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $url = parse_url($response->headers->get('Location'));
        $this->assertSame('admin.sudindikju2.com', $url['host']);
        $this->assertSame('/auth/sso/toa/authorize', $url['path']);
        parse_str($url['query'], $params);
        $pending = session('admin_sso');
        $this->assertSame($pending['state'], $params['state']);
        $this->assertSame('toa', $params['client_id']);
        $this->assertSame('code', $params['response_type']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='), $params['code_challenge']);
        $this->assertLessThanOrEqual(now()->addMinutes(10)->timestamp, $pending['expires_at']);
        $this->assertStringNotContainsString(config('admin_sso.client_secret'), $url['query']);
        $this->get(route('admin-sso.redirect'));
        $this->assertNotSame($pending['state'], session('admin_sso.state'));
        Http::assertNothingSent();
    }

    public function test_success_creates_approved_operator_and_school_and_uses_backend_exchange(): void
    {
        $this->mockIdentity();
        $this->withSession(['url.intended' => 'https://evil.example']);
        $response = $this->exchange();
        $response->assertRedirect(route('dashboard'));
        $response->assertSessionMissing('admin_sso');
        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $response->assertSessionHas('admin_sso_user_id', $user->id);
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue($user->is_active);
        $this->assertNotNull($user->approved_at);
        $this->assertNotNull($user->last_login_at);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('00123456', $user->school->npsn);
        $this->assertSame('Cilincing', $user->school->subdistrict);
        $this->assertDatabaseHas('external_identities', ['issuer' => config('admin_sso.issuer'), 'subject' => 'dashboard:7', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $user->id, 'action' => 'operator.logged_in_via_admin']);
        Http::assertSent(fn (Request $request) => $request->url() === config('admin_sso.issuer').'/api/sso/toa/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('toa:'.config('admin_sso.client_secret')))
            && $request['grant_type'] === 'authorization_code'
            && $request['code_verifier'] === $this->pending['verifier']
            && $request['redirect_uri'] === config('admin_sso.redirect_uri'));
        Http::assertSentCount(1);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_portal_entry_switches_to_the_new_school_without_manual_logout(): void
    {
        $this->mockIdentity();
        $this->exchange()->assertRedirect(route('dashboard'));
        $previous = Auth::user();
        $oldSessionId = session()->getId();
        $this->withSession(['pending_school_id' => $previous->school_id, 'url.intended' => '/old-school']);

        $this->get(route('admin-sso.redirect'))
            ->assertRedirectContains('https://admin.sudindikju2.com/auth/sso/toa/authorize?')
            ->assertSessionMissing('admin_sso_user_id')
            ->assertSessionMissing('pending_school_id')
            ->assertSessionMissing('url.intended');
        $this->assertGuest();
        $this->assertNotSame($oldSessionId, session()->getId());
        $this->pending = session('admin_sso');

        $identity = $this->identity();
        $identity['user'] = ['id' => 8, 'sub' => 'dashboard:8', 'name' => 'Operator Sekolah Kedua', 'email' => 'second@example.test', 'role' => 'operator'];
        $identity['school']['npsn'] = '00876543';
        $identity['school']['name'] = 'SD Uji Kedua';
        $identity['school']['source_id'] = 11;
        $this->mockIdentity($identity);
        $this->finishCallback()->assertRedirect(route('dashboard'));

        $current = Auth::user();
        $this->assertNotSame($previous->id, $current->id);
        $this->assertSame('00876543', $current->school->npsn);
        $this->assertSame($current->id, session('admin_sso_user_id'));
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.id', $current->id)
            ->where('school.npsn', '00876543'));
        $this->assertSame('00123456', $previous->fresh()->school->npsn);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('schools', 2);
    }

    public function test_failed_account_switch_cannot_restore_the_previous_operator(): void
    {
        $this->mockIdentity();
        $this->exchange()->assertRedirect(route('dashboard'));
        $this->get(route('admin-sso.redirect'))->assertRedirect();
        $this->pending = session('admin_sso');
        $identity = $this->identity();
        $identity['school']['active'] = false;
        $this->mockIdentity($identity);

        $this->finishCallback()->assertRedirect(route('login'))
            ->assertSessionHasErrors('sso')
            ->assertSessionMissing('admin_sso_user_id');
        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_portal_entry_for_the_same_identity_reuses_the_existing_account(): void
    {
        $this->mockIdentity();
        $this->exchange()->assertRedirect(route('dashboard'));
        $id = Auth::id();

        $this->get(route('admin-sso.redirect'))->assertRedirect();
        $this->pending = session('admin_sso');
        $this->finishCallback()->assertRedirect(route('dashboard'));

        $this->assertSame($id, Auth::id());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('external_identities', 1);
        $this->assertDatabaseCount('schools', 1);
    }

    public function test_legacy_operator_session_can_start_a_fresh_portal_login(): void
    {
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $this->actingAs($operator)->withSession(['admin_sso_user_id' => null])
            ->get(route('admin-sso.redirect'))
            ->assertRedirectContains('https://admin.sudindikju2.com/auth/sso/toa/authorize?')
            ->assertSessionHas('admin_sso')
            ->assertSessionMissing('admin_sso_user_id');
        $this->assertGuest();
    }

    public function test_portal_entry_clears_a_previous_student_session(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $this->actingAs($student)->withSession(['student_session_version' => 0])
            ->get(route('admin-sso.redirect'))
            ->assertRedirectContains('https://admin.sudindikju2.com/auth/sso/toa/authorize?')
            ->assertSessionMissing('student_session_version')
            ->assertSessionHas('admin_sso');
        $this->assertGuest();
    }

    public function test_next_login_reuses_identity_and_preserves_existing_school_settings(): void
    {
        $school = School::create(['npsn' => '00123456', 'name' => 'Nama Lokal', 'settings' => ['admin_whatsapp' => '62812345']]);
        $this->mockIdentity();
        $this->exchange()->assertRedirect(route('dashboard'));
        $id = Auth::id();
        $this->logout();
        $identity = $this->identity();
        $identity['user']['email'] = 'new@example.test';
        $identity['user']['name'] = 'Nama Baru';
        $this->mockIdentity($identity);
        $this->exchange()->assertRedirect(route('dashboard'));
        $this->assertSame($id, Auth::id());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('external_identities', 1);
        $this->assertDatabaseCount('schools', 1);
        $this->assertSame('SD Uji TOA', $school->fresh()->name);
        $this->assertSame('62812345', $school->fresh()->settings['admin_whatsapp']);
        $this->assertSame('new@example.test', Auth::user()->email);
    }

    public function test_existing_school_receives_principal_region_and_complete_profile_on_each_sso_login(): void
    {
        $school = School::create(['npsn' => '00123456', 'name' => 'Sekolah Lokal', 'subdistrict' => 'Koja',
            'settings' => ['custom_setting' => 'keep', 'admin_whatsapp' => '628111111111']]);
        $identity = $this->identity();
        $identity['school'] += [
            'headmaster_name' => 'Kepala Sekolah Uji', 'headmaster_nip' => '001234567890123456',
            'address' => 'Jalan Sekolah 1', 'village' => 'Semper Barat', 'rt' => '001', 'rw' => '002',
            'postal_code' => '14130', 'school_phone' => '0211234567', 'coordinator_phone' => '081234567890',
            'student_count' => 300, 'teacher_count' => 20, 'empty_seats' => 0, 'empty_seats_by_grade' => ['6' => 0],
            'website' => 'https://school.example', 'unrelated_secret' => 'never-copy',
        ];
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasNoErrors();
        $settings = $school->fresh()->settings;
        $this->assertSame('Cilincing', $school->fresh()->subdistrict);
        $this->assertSame('Kepala Sekolah Uji', $settings['principal_name']);
        $this->assertSame('001234567890123456', $settings['principal_nip']);
        $this->assertSame('Jalan Sekolah 1', $settings['address']);
        $this->assertSame('001', $settings['admin_profile']['rt']);
        $this->assertSame(0, $settings['admin_profile']['empty_seats']);
        $this->assertSame('keep', $settings['custom_setting']);
        $this->assertSame('628111111111', $settings['admin_whatsapp']);
        $this->assertArrayNotHasKey('unrelated_secret', $settings['admin_profile']);
        $this->get(route('school.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('school.principal_name', 'Kepala Sekolah Uji')
            ->where('adminProfile.sections.2.fields.1.value', '001234567890123456')
            ->where('adminProfile.sections.3.fields.5.value', '0'));

        $this->logout();
        $identity['school']['headmaster_name'] = 'Kepala Sekolah Baru';
        $identity['school']['subdistrict'] = 'KOJA';
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasNoErrors();
        $this->assertSame('Koja', $school->fresh()->subdistrict);
        $this->assertSame('Kepala Sekolah Baru', $school->fresh()->settings['principal_name']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_missing_region_and_profile_do_not_erase_existing_local_values(): void
    {
        $school = School::create(['npsn' => '00123456', 'name' => 'Sekolah', 'subdistrict' => 'Koja',
            'settings' => ['principal_name' => 'Nama Kepala Lokal']]);
        $identity = $this->identity();
        unset($identity['school']['subdistrict']);
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasNoErrors();
        $this->assertSame('Koja', $school->fresh()->subdistrict);
        $this->assertSame('Nama Kepala Lokal', $school->fresh()->settings['principal_name']);
    }

    public function test_operator_contact_from_admin_can_fill_empty_whatsapp_setting(): void
    {
        $identity = $this->identity();
        $identity['school']['coordinator_phone'] = '081234567890';
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasNoErrors();
        $this->assertSame('6281234567890', User::sole()->school->settings['admin_whatsapp']);
    }

    public function test_source_school_provenance_is_stored_displayed_and_audited(): void
    {
        $this->mockIdentity();
        $this->exchange()->assertSessionHasNoErrors();
        $user = User::sole();
        $settings = $user->school->settings;
        $this->assertSame(10, $settings['admin_profile']['source_id']);
        $this->assertTrue($settings['admin_profile']['active']);
        $this->assertSame('2026-11-29T10:00:00+00:00', $settings['admin_profile']['source_updated_at']);
        $this->assertSame(config('admin_sso.issuer'), $settings['admin_profile_issuer']);
        $this->get(route('school.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('adminProfile.sections.0.fields.0.value', '10')
            ->where('adminProfile.sections.0.fields.1.value', 'Aktif')
            ->where('adminProfile.sections.0.fields.2.value', '29/11/2026 17:00:00 WIB'));
        $audit = AuditLog::query()->where('action', 'operator.logged_in_via_admin')->sole();
        $this->assertSame(10, $audit->metadata['admin_school_id']);
        $this->assertSame('2026-11-29T10:00:00+00:00', $audit->metadata['admin_school_updated_at']);
    }

    public function test_inactive_source_school_cannot_create_or_log_into_operator_account(): void
    {
        $identity = $this->identity();
        $identity['school']['active'] = false;
        $this->mockIdentity($identity);
        $this->exchange()->assertRedirect(route('login'))->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('schools', 0);

        $this->mockIdentity();
        $this->exchange()->assertSessionHasNoErrors();
        $this->logout();
        $this->mockIdentity($identity);
        $this->exchange()->assertRedirect(route('login'))->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_older_admin_without_optional_provenance_fields_remains_compatible(): void
    {
        $identity = $this->identity();
        unset($identity['school']['source_id'], $identity['school']['active'], $identity['school']['source_updated_at']);
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasNoErrors();
        $this->assertAuthenticated();
        $this->assertArrayNotHasKey('source_id', User::sole()->school->settings['admin_profile']);
    }

    public function test_malformed_source_id_date_or_active_status_cannot_be_imported(): void
    {
        foreach (['source_id' => -1, 'source_updated_at' => 'not-a-date', 'active' => 'true'] as $key => $value) {
            $identity = $this->identity();
            $identity['school'][$key] = $value;
            $this->mockIdentity($identity);
            $this->exchange()->assertSessionHasErrors('sso');
            $this->assertGuest();
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_state_and_code_are_checked_before_contacting_admin(): void
    {
        foreach ([['state' => 'wrong'], ['state' => ['bad']], ['code' => 'short'], ['code' => ['bad']]] as $query) {
            $this->withSession(['admin_sso' => $this->pending])->finishCallback($query)
                ->assertRedirect(route('login'))->assertSessionHasErrors('sso')->assertSessionMissing('admin_sso');
        }
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_missing_expired_and_consumed_sessions_cannot_exchange(): void
    {
        $this->finishCallback()->assertSessionHasErrors('sso');
        $pending = $this->pending;
        $pending['expires_at'] = now()->subSecond()->timestamp;
        $this->withSession(['admin_sso' => $pending])->finishCallback()->assertSessionHasErrors('sso');
        $this->finishCallback()->assertSessionHasErrors('sso');
        Http::assertNothingSent();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_upstream_identities_cannot_create_accounts(): void
    {
        foreach ([['issuer', 'https://evil.example'], ['audience', 'other'], ['user.role', 'admin'],
            ['user.email', 'bad-email'], ['user.sub', 'someone'], ['school.npsn', 12345678],
            ['school.npsn', '1234'], ['school.name', '']] as [$key, $value]) {
            $identity = $this->identity();
            data_set($identity, $key, $value);
            $this->mockIdentity($identity);
            $this->exchange()->assertRedirect(route('login'))->assertSessionHasErrors('sso');
            $this->assertGuest();
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('schools', 0);
        $this->assertDatabaseCount('external_identities', 0);
    }

    public function test_email_collision_never_links_or_promotes_an_existing_account(): void
    {
        $existing = User::factory()->create(['email' => 'operator@example.test', 'role' => UserRole::Admin]);
        $this->mockIdentity();
        $this->exchange()->assertRedirect(route('login'))->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertSame(UserRole::Admin, $existing->fresh()->role);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('external_identities', 0);
        $this->assertDatabaseCount('schools', 0);
    }

    public function test_linked_account_cannot_bypass_local_revocation_role_or_school_checks(): void
    {
        $this->mockIdentity();
        $this->exchange();
        $user = Auth::user();
        $schoolId = $user->school_id;
        $this->logout();
        foreach ([['is_active' => false], ['approved_at' => null], ['role' => UserRole::Teacher], ['school_id' => null]] as $changes) {
            $user->update(['is_active' => true, 'approved_at' => now(), 'role' => UserRole::Operator, 'school_id' => $schoolId]);
            $user->update($changes);
            $this->exchange()->assertRedirect(route('login'))->assertSessionHasErrors('sso');
            $this->assertGuest();
        }
    }

    public function test_email_change_does_not_take_over_another_local_account(): void
    {
        $this->mockIdentity();
        $this->exchange();
        $user = Auth::user();
        $this->logout();
        User::factory()->create(['email' => 'other@example.test']);
        $identity = $this->identity();
        $identity['user']['email'] = 'other@example.test';
        $this->mockIdentity($identity);
        $this->exchange()->assertSessionHasErrors('sso');
        $this->assertGuest();
        $this->assertSame('operator@example.test', $user->fresh()->email);
    }

    public function test_rejected_or_unavailable_exchange_is_not_retried_and_does_not_leak_callback_values(): void
    {
        foreach ([400, 401, 503, 302] as $status) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(['*' => Http::response(['error' => 'invalid_grant'], $status)]);
            $response = $this->exchange();
            $response->assertRedirect(route('login'))->assertSessionHasErrors('sso')->assertSessionMissing('admin_sso');
            $this->assertStringNotContainsString(str_repeat('c', 43), $response->headers->get('Location'));
            $this->assertGuest();
            Http::assertSentCount(1);
        }
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::failedConnection()]);
        $this->exchange()->assertSessionHasErrors('sso');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_feature_is_closed_when_disabled_or_configuration_is_insecure(): void
    {
        foreach ([['admin_sso.enabled' => false], ['admin_sso.client_secret' => 'short'],
            ['admin_sso.issuer' => 'http://admin.example'], ['admin_sso.issuer' => 'https://user@admin.example'],
            ['admin_sso.redirect_uri' => 'http://toa.example/callback']] as $settings) {
            $original = config('admin_sso');
            config($settings);
            $this->get(route('admin-sso.redirect'))->assertStatus(503);
            $this->exchange()->assertStatus(503);
            config(['admin_sso' => $original]);
        }
        Http::assertNothingSent();
    }

    public function test_login_page_advertises_sso_only_when_ready_and_displays_errors(): void
    {
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('adminSsoUrl', route('admin-sso.redirect')));
        config(['admin_sso.enabled' => false]);
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('adminSsoUrl', null));
        $this->finishCallback()->assertStatus(503);
        config(['admin_sso.enabled' => true]);
        $this->finishCallback();
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('ssoError', 'Sesi login admin tidak valid atau sudah berakhir. Silakan mulai lagi.'));
    }
}
