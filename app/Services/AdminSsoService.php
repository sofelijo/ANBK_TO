<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminSsoService
{
    public function enabled(): bool
    {
        if (! config('admin_sso.enabled') || strlen((string) config('admin_sso.client_secret')) < 32) {
            return false;
        }

        foreach (['issuer', 'redirect_uri'] as $key) {
            $url = parse_url((string) config('admin_sso.'.$key));
            if (! $url || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
                || isset($url['user']) || isset($url['pass'])
                || isset($url['query']) || isset($url['fragment'])) {
                return false;
            }
            if ($key === 'issuer' && ! empty($url['path'])) {
                return false;
            }
        }

        return true;
    }

    public function exchange(string $code, string $verifier): User
    {
        $response = Http::asForm()
            ->acceptJson()
            ->withBasicAuth(config('admin_sso.client_id'), config('admin_sso.client_secret'))
            ->connectTimeout(5)
            ->timeout(10)
            ->withoutRedirecting()
            ->post(config('admin_sso.issuer').'/api/sso/toa/token', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'code_verifier' => $verifier,
                'redirect_uri' => config('admin_sso.redirect_uri'),
            ]);

        if (! $response->successful()) {
            $this->reject('Login melalui admin belum berhasil. Silakan mulai lagi dari tombol masuk admin.');
        }

        $identity = $response->json();
        if (! is_array($identity) || Validator::make($identity, [
            'issuer' => ['required', 'string'],
            'audience' => ['required', 'string'],
            'user' => ['required', 'array'],
            'user.sub' => ['required', 'string', 'max:191', 'regex:/^dashboard:[1-9][0-9]*$/'],
            'user.name' => ['required', 'string', 'max:255'],
            'user.email' => ['required', 'string', 'email', 'max:255'],
            'user.role' => ['required', 'in:operator'],
            'school' => ['required', 'array'],
            'school.npsn' => ['required', 'string', 'regex:/^[0-9]{8}$/'],
            'school.name' => ['required', 'string', 'max:255'],
        ])->fails()
            || ($identity['issuer'] ?? null) !== config('admin_sso.issuer')
            || ($identity['audience'] ?? null) !== config('admin_sso.client_id')) {
            $this->reject('Identitas dari admin tidak valid. Hubungi pengelola TOA.');
        }

        return DB::transaction(function () use ($identity): User {
            $link = DB::table('external_identities')
                ->where('issuer', $identity['issuer'])
                ->where('subject', $identity['user']['sub'])
                ->lockForUpdate()->first();
            $email = Str::lower($identity['user']['email']);

            if ($link) {
                $user = User::query()->lockForUpdate()->find($link->user_id);
                if (! $user || $user->role !== UserRole::Operator || ! $user->is_active || ! $user->approved_at) {
                    $this->reject('Akun TOA ini tidak dapat masuk sebagai operator. Hubungi pengelola TOA.');
                }
                if ($user->school?->npsn !== $identity['school']['npsn']) {
                    $this->reject('Sekolah akun admin berbeda dengan akun TOA. Hubungi pengelola untuk pemeriksaan akun.');
                }
            } else {
                $user = new User;
            }

            // Email alone never grants access to an existing account, regardless of role.
            if (User::query()->whereRaw('LOWER(email) = ?', [$email])
                ->when($user->exists, fn ($query) => $query->where('id', '!=', $user->id))->exists()) {
                $this->reject('Email ini sudah digunakan akun TOA lain. Hubungi pengelola untuk pengaitan akun yang diverifikasi.');
            }

            if (! $link) {
                $school = School::firstOrCreate(['npsn' => $identity['school']['npsn']], [
                    'name' => $identity['school']['name'],
                    'timezone' => 'Asia/Jakarta',
                ]);
                $user->fill([
                    'school_id' => $school->id,
                    'role' => UserRole::Operator,
                    'password' => Str::random(64),
                    'is_active' => true,
                    'approved_at' => now(),
                ]);
            }

            $user->fill([
                'name' => $identity['user']['name'],
                'email' => $email,
                'last_login_at' => now(),
            ])->save();

            if (! $link) {
                DB::table('external_identities')->insert([
                    'user_id' => $user->id, 'issuer' => $identity['issuer'],
                    'subject' => $identity['user']['sub'], 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $user;
        });
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['sso' => $message]);
    }
}
