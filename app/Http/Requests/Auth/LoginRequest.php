<?php

namespace App\Http\Requests\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\PeakTrafficAccess;
use App\Services\StudentLoginAccess;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $user = User::query()->where('email', $this->string('email')->lower()->toString())->first();

        if (! $user) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => 'Email tidak terdaftar. Periksa kembali email Anda atau daftar akun baru.',
            ]);
        }

        if ($user->requiresAdminSso()) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages(['email' => User::OPERATOR_SSO_MESSAGE]);
        }

        if (app(PeakTrafficAccess::class)->activeWindow($user->role)) {
            throw ValidationException::withMessages(['email' => PeakTrafficAccess::MESSAGE]);
        }

        if (! Hash::check($this->string('password')->toString(), $user->password)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'password' => 'Password salah. Periksa kembali password Anda.',
            ]);
        }

        if (! $user->is_active) {
            RateLimiter::hit($this->throttleKey());

            $message = match (true) {
                $user->role === UserRole::Student && $user->approved_at === null => 'Akun murid Anda masih menunggu persetujuan operator sekolah.',
                $user->role === UserRole::Teacher && $user->approved_at === null => 'Akun guru Anda masih menunggu persetujuan admin sekolah.',
                $user->role === UserRole::Operator && $user->approved_at === null => 'Akun operator Anda masih menunggu persetujuan admin sekolah.',
                default => 'Akun Anda sedang dinonaktifkan. Hubungi admin sekolah.',
            };

            throw ValidationException::withMessages(['email' => $message]);
        }

        if ($message = app(StudentLoginAccess::class)->denialMessage($user)) {
            throw ValidationException::withMessages(['email' => $message]);
        }

        Auth::login($user, $this->boolean('remember'));

        RateLimiter::clear($this->throttleKey());
        $this->user()->update(['last_login_at' => now()]);
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
