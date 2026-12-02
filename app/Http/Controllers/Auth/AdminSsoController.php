<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AdminSsoService;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AdminSsoController extends Controller
{
    public function redirect(Request $request, AdminSsoService $sso): RedirectResponse
    {
        abort_unless($sso->enabled(), 503, 'Login melalui admin belum diaktifkan.');

        // Never carry the previous school's identity or session data into a
        // portal login. A failed exchange must not fall back to that account.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $state = $this->randomToken();
        $verifier = $this->randomToken();
        $request->session()->put('admin_sso', [
            'state' => $state, 'verifier' => $verifier, 'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away(config('admin_sso.issuer').'/auth/sso/toa/authorize?'.http_build_query([
            'client_id' => config('admin_sso.client_id'),
            'response_type' => 'code',
            'redirect_uri' => config('admin_sso.redirect_uri'),
            'state' => $state,
            'code_challenge' => $this->base64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986))->withHeaders($this->privateHeaders());
    }

    public function callback(Request $request, AdminSsoService $sso, AuditLogger $auditLogger): RedirectResponse
    {
        $pending = $request->session()->pull('admin_sso');
        abort_unless($sso->enabled(), 503, 'Login melalui admin belum diaktifkan.');
        $state = $request->query('state');
        $code = $request->query('code');
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($state) || ! hash_equals($pending['state'], $state)
            || ! is_string($code) || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) {
            return $this->failure('Sesi login admin tidak valid atau sudah berakhir. Silakan mulai lagi.');
        }

        try {
            $user = $sso->exchange($code, $pending['verifier']);
        } catch (ValidationException $exception) {
            return $this->failure($exception->errors()['sso'][0]);
        } catch (ConnectionException) {
            return $this->failure('Server admin belum dapat dihubungi. Silakan coba lagi.');
        } catch (QueryException) {
            // Do not log the upstream identity or database bindings containing personal data.
            return $this->failure('Akun belum dapat disiapkan. Coba masuk lagi atau hubungi pengelola TOA.');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $auditLogger->log($request, 'operator.logged_in_via_admin', $user, [
            'school_npsn' => $user->school->npsn,
            'admin_issuer' => data_get($user->school->settings, 'admin_profile_issuer'),
            'admin_school_id' => data_get($user->school->settings, 'admin_profile.source_id'),
            'admin_school_updated_at' => data_get($user->school->settings, 'admin_profile.source_updated_at'),
        ]);
        $request->session()->put('admin_sso_user_id', $user->id);

        // Always leave callback parameters behind; do not follow an untrusted intended URL.
        return redirect()->route('dashboard')->withHeaders($this->privateHeaders());
    }

    private function failure(string $message): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['sso' => $message])->withHeaders($this->privateHeaders());
    }

    private function randomToken(): string
    {
        return $this->base64url(random_bytes(32));
    }

    private function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
    }
}
