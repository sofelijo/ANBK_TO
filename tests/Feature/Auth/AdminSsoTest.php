<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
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
            'school' => ['npsn' => '00123456', 'name' => 'SD Uji TOA', 'jenjang' => 'SD'],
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
        $this->assertSame('Nama Lokal', $school->fresh()->name);
        $this->assertSame(['admin_whatsapp' => '62812345'], $school->fresh()->settings);
        $this->assertSame('new@example.test', Auth::user()->email);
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
