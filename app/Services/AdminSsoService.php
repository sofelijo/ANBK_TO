<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Arr;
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

        $urls = [];
        foreach (['issuer', 'redirect_uri'] as $key) {
            $urls[$key] = parse_url((string) config('admin_sso.'.$key));
        }
        $localHttp = app()->environment('local') && config('admin_sso.allow_local_http')
            && collect($urls)->every(fn ($url) => is_array($url)
                && in_array($url['host'] ?? '', array_merge(
                    ['127.0.0.1', 'localhost', '[::1]'], config('admin_sso.local_http_hosts', [])
                ), true));

        foreach ($urls as $key => $url) {
            if (! $url || ! in_array($url['scheme'] ?? '', $localHttp ? ['http', 'https'] : ['https'], true) || empty($url['host'])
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
            'school.subdistrict' => ['nullable', 'string', 'max:255'],
        ] + $this->profileRules())->fails()
            || ($identity['issuer'] ?? null) !== config('admin_sso.issuer')
            || ($identity['audience'] ?? null) !== config('admin_sso.client_id')) {
            $this->reject('Identitas dari admin tidak valid. Hubungi pengelola TOA.');
        }

        if (array_key_exists('active', $identity['school']) && $identity['school']['active'] !== true) {
            $this->reject('Sekolah ini tidak aktif di Admin Sudin. Hubungi pengelola sekolah untuk pemeriksaan status.');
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

            $school = $user->school;
            $school->name = $identity['school']['name'];
            $sourceSubdistrict = Str::lower(trim($identity['school']['subdistrict'] ?? ''));
            $subdistrict = collect(School::SUBDISTRICTS)->first(
                fn (string $name) => Str::lower($name) === $sourceSubdistrict
            );
            if ($subdistrict !== null) {
                $school->subdistrict = $subdistrict;
            }
            $keys = collect(School::ADMIN_PROFILE_FIELDS)->flatMap(fn (array $fields) => array_keys($fields))->all();
            $profile = Arr::only($identity['school'], $keys);
            if ($subdistrict !== null) {
                $profile['subdistrict'] = $subdistrict;
            }
            $settings = $school->settings ?? [];
            $settings['admin_profile'] = array_replace($settings['admin_profile'] ?? [], $profile);
            $settings['admin_profile_synced_at'] = now()->toIso8601String();
            $settings['admin_profile_issuer'] = $identity['issuer'];
            foreach (['address' => 'address', 'headmaster_name' => 'principal_name',
                'headmaster_nip' => 'principal_nip', 'school_phone' => 'phone'] as $source => $target) {
                if (isset($profile[$source]) && trim((string) $profile[$source]) !== '') {
                    $settings[$target] = $profile[$source];
                }
            }
            if (empty($settings['admin_whatsapp']) && ! empty($profile['coordinator_phone'])) {
                $phone = preg_replace('/\D/', '', $profile['coordinator_phone']);
                $settings['admin_whatsapp'] = str_starts_with($phone, '0') ? '62'.substr($phone, 1) : $phone;
            }
            $school->settings = $settings;
            $school->save();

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

    private function profileRules(): array
    {
        $rules = [];
        foreach (School::ADMIN_PROFILE_FIELDS as $fields) {
            foreach ($fields as $key => $label) {
                $rules['school.'.$key] = ['nullable', 'string', 'max:2000'];
            }
        }
        foreach (['student_count', 'inclusion_student_count', 'rombel_count', 'teacher_count', 'staff_count', 'empty_seats'] as $key) {
            $rules['school.'.$key] = ['nullable', 'integer', 'min:0'];
        }
        $rules['school.latitude'] = ['nullable', 'numeric', 'between:-90,90'];
        $rules['school.longitude'] = ['nullable', 'numeric', 'between:-180,180'];
        $rules['school.empty_seats_by_grade'] = ['nullable', 'array', 'max:12'];
        $rules['school.empty_seats_by_grade.*'] = ['nullable', 'integer', 'min:0'];
        $rules['school.source_id'] = ['sometimes', 'integer', 'min:1'];
        $rules['school.active'] = ['sometimes', 'boolean'];
        $rules['school.source_updated_at'] = ['nullable', 'date'];

        return $rules;
    }
}
