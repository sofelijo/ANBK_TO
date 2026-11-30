<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class OperatorSsoOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_password_login_is_rejected_even_with_correct_credentials_and_sso_disabled(): void
    {
        $user = User::factory()->create(['role' => UserRole::Operator]);
        config(['admin_sso.enabled' => false]);
        $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => true])
            ->assertSessionHasErrors(['email' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertGuest();
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_teacher_and_admin_password_login_remain_available(): void
    {
        foreach ([UserRole::Teacher, UserRole::Admin] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->post('/login', ['email' => $user->email, 'password' => 'password'])
                ->assertRedirect(route('dashboard', absolute: false));
            $this->assertAuthenticatedAs($user);
            $this->post('/logout');
        }
    }

    public function test_operator_registration_shortcut_points_back_to_admin_login(): void
    {
        $this->get('/register?account_type=operator')->assertRedirect(route('login'))
            ->assertSessionHasErrors(['sso' => User::OPERATOR_SSO_MESSAGE]);
    }

    public function test_operator_cannot_request_reset_link_or_redeem_an_existing_reset_token(): void
    {
        Notification::fake();
        $user = User::factory()->create(['role' => UserRole::Operator]);
        $password = $user->password;
        $this->post('/forgot-password', ['email' => $user->email])
            ->assertSessionHasErrors(['email' => User::OPERATOR_SSO_MESSAGE]);
        Notification::assertNothingSent();
        $token = Password::createToken($user);
        $this->post('/reset-password', [
            'email' => $user->email, 'token' => $token,
            'password' => 'changed-password', 'password_confirmation' => 'changed-password',
        ])->assertSessionHasErrors(['email' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertSame($password, $user->fresh()->password);
        $this->assertGuest();
    }

    public function test_operator_cannot_set_a_local_password_from_profile(): void
    {
        $user = User::factory()->create(['role' => UserRole::Operator]);
        $password = $user->password;
        $this->actingAs($user)->from('/profile')->put('/password', [
            'current_password' => 'password', 'password' => 'changed-password',
            'password_confirmation' => 'changed-password',
        ])->assertSessionHasErrorsIn('updatePassword', ['current_password' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertSame($password, $user->fresh()->password);
    }

    public function test_old_operator_session_requires_admin_login_again(): void
    {
        $user = User::factory()->create(['role' => UserRole::Operator]);
        $this->actingAs($user)->withSession(['admin_sso_user_id' => null])->get('/dashboard')
            ->assertRedirect(route('login'))->assertSessionHasErrors(['sso' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertGuest();
    }

    public function test_sso_session_marker_must_belong_to_the_authenticated_operator(): void
    {
        $user = User::factory()->create(['role' => UserRole::Operator]);
        $this->actingAs($user)->withSession(['admin_sso_user_id' => $user->id + 1])->getJson('/dashboard')
            ->assertStatus(401)->assertJson(['message' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertGuest();
    }

    public function test_legacy_remember_cookie_cannot_sign_operator_back_in(): void
    {
        $user = User::factory()->create(['role' => UserRole::Operator, 'remember_token' => 'legacy-remember-token']);
        $cookie = Auth::guard('web')->getRecallerName();
        $this->withCookie($cookie, $user->id.'|'.$user->remember_token.'|'.$user->password)->get('/dashboard')
            ->assertRedirect(route('login'))->assertSessionHasErrors(['sso' => User::OPERATOR_SSO_MESSAGE]);
        $this->assertGuest();
        $this->assertNotSame('legacy-remember-token', $user->fresh()->remember_token);
    }
}
