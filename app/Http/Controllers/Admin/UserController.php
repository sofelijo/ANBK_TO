<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function reject(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        return $this->removeAccount($request, $user, $auditLogger, true);
    }

    public function destroy(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        return $this->removeAccount($request, $user, $auditLogger, false);
    }

    private function removeAccount(Request $request, User $user, AuditLogger $auditLogger, bool $reject): RedirectResponse
    {
        DB::transaction(function () use ($request, $user, $auditLogger, $reject) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->is($request->user()) || $user->role === UserRole::Admin) {
                throw ValidationException::withMessages([
                    'user' => 'Akun sendiri dan akun admin tidak dapat dihapus melalui menu ini.',
                ]);
            }

            if ($reject && (! in_array($user->role, [UserRole::Teacher, UserRole::Operator], true) || $user->approved_at !== null || $user->is_active)) {
                throw ValidationException::withMessages([
                    'user' => 'Hanya pendaftaran guru atau operator yang menunggu persetujuan yang dapat ditolak.',
                ]);
            }

            $auditLogger->log($request, $reject ? 'user.rejected' : 'user.deleted', $user, [
                'role' => $user->role->value,
                'email' => $user->email,
                'student_identifier' => $user->student_identifier,
            ]);
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('external_identities')->where('user_id', $user->id)->delete();

            // Release unique registration identifiers while preserving historical foreign keys.
            $user->forceFill([
                'email' => 'deleted.'.$user->id.'.'.Str::uuid().'@toa.local',
                'student_identifier' => null,
                'is_active' => false,
                'remember_token' => null,
                'password' => Str::random(64),
            ])->save();
            $user->delete();
        });

        return back()->with('success', $reject
            ? 'Pendaftaran ditolak. Email dapat digunakan untuk mendaftar kembali dengan peran yang sesuai.'
            : 'Akun dihapus. Email dan NIS dapat digunakan untuk mendaftar kembali. Riwayat aktivitas tetap tersimpan.');
    }

    public function update(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        DB::transaction(function () use ($request, $user, $auditLogger) {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $isAdmin = $user->role === UserRole::Admin;
            $isStudent = $request->string('role')->toString() === UserRole::Student->value;
            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'school_id' => [$isAdmin || in_array($request->input('role'), [UserRole::Admin->value, UserRole::SubAdmin->value], true) ? 'nullable' : 'required', 'integer', Rule::exists('schools', 'id')],
                'role' => ['required', Rule::in($isAdmin ? [UserRole::Admin->value] : [
                    UserRole::Admin->value, UserRole::SubAdmin->value, UserRole::Teacher->value, UserRole::Operator->value, UserRole::Student->value,
                ])],
                'parent_email' => [Rule::excludeIf(! $isStudent), 'nullable', 'email', 'max:255'],
                'student_identifier' => [
                    Rule::excludeIf(! $isStudent), Rule::requiredIf($isStudent),
                    'string', 'max:100', Rule::unique('users', 'student_identifier')->ignore($user->id),
                ],
                'grade_level' => [Rule::excludeIf(! $isStudent), Rule::requiredIf($isStudent), 'integer', Rule::in([6, 9, 12])],
            ]);
            $fields = ['name', 'email', 'school_id', 'role', 'parent_email', 'student_identifier', 'grade_level'];
            $before = $user->only($fields);
            $user->fill([
                'name' => $data['name'],
                'email' => $data['email'],
                'school_id' => $data['school_id'] ?? null,
                'role' => $data['role'],
                'parent_email' => $isStudent ? ($data['parent_email'] ?? null) : null,
                'student_identifier' => $isStudent ? $data['student_identifier'] : null,
                'grade_level' => $isStudent ? $data['grade_level'] : null,
            ]);

            if ($user->isDirty('email')) {
                DB::table('password_reset_tokens')->where('email', $before['email'])->delete();
                $user->email_verified_at = null;
            }
            if ($user->isDirty(['role', 'school_id'])) {
                DB::table('external_identities')->where('user_id', $user->id)->delete();
            }
            if ($user->isDirty(['email', 'role', 'school_id', 'student_identifier'])) {
                $user->forceFill([
                    'remember_token' => Str::random(60),
                    'student_session_version' => (int) $user->student_session_version + 1,
                ]);
                DB::table('sessions')->where('user_id', $user->id)
                    ->when($user->is($request->user()), fn ($query) => $query->where('id', '!=', $request->session()->getId()))
                    ->delete();
            }
            $user->save();
            $auditLogger->log($request, 'user.updated', $user, ['before' => $before, 'after' => $user->only($fields)]);
        });

        return back()->with('success', 'Data pengguna berhasil diperbarui.');
    }

    public function resetPassword(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'password' => 'Gunakan menu Profil untuk mengganti password akun sendiri.',
            ]);
        }

        $data = $request->validate([
            'password_mode' => ['required', Rule::in(['default', 'custom'])],
            'password' => ['exclude_unless:password_mode,custom', 'required', 'string', 'min:8', 'confirmed'],
        ]);

        $user->forceFill([
            'password' => $data['password_mode'] === 'default' ? '12345678' : $data['password'],
            'remember_token' => Str::random(60),
        ])->save();

        $auditLogger->log($request, 'user.password_reset', $user);

        return back()->with('success', "Password {$user->name} berhasil direset. Pengguna dapat login dan mengganti password melalui Profil.");
    }

    public function index(Request $request): Response
    {
        $users = User::query()
            ->with('school:id,name,npsn')
            ->when($request->string('search')->toString(), function ($query, string $search) {
                $query->where(fn ($nested) => $nested
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('student_identifier', 'like', "%{$search}%"));
            })
            ->when($request->string('role')->toString(), fn ($query, string $role) => $query->where('role', $role))
            ->when($request->string('status')->toString(), function ($query, string $status) {
                match ($status) {
                    'pending' => $query
                        ->whereIn('role', [UserRole::Teacher, UserRole::Operator])
                        ->whereNull('approved_at')
                        ->where('is_active', false),
                    'active' => $query->where('is_active', true),
                    'inactive' => $query
                        ->where('is_active', false)
                        ->where(fn ($inactive) => $inactive
                            ->whereNotNull('approved_at')
                            ->orWhere('role', '!=', UserRole::Teacher)),
                    default => null,
                };
            })
            ->orderByRaw(
                'CASE WHEN role IN (?, ?) AND approved_at IS NULL AND is_active = ? THEN 0 ELSE 1 END',
                [UserRole::Teacher->value, UserRole::Operator->value, false],
            )
            ->orderBy('role')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => $request->only(['search', 'role', 'status']),
            'schools' => School::query()->orderBy('name')->get(['id', 'name', 'npsn']),
            'pendingCount' => User::query()
                ->whereIn('role', [UserRole::Teacher, UserRole::Operator])
                ->whereNull('approved_at')
                ->where('is_active', false)
                ->count(),
        ]);
    }

    public function store(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8'],
            'school_id' => [$request->input('role') === UserRole::SubAdmin->value ? 'nullable' : 'required', 'integer', Rule::exists('schools', 'id')],
            'role' => ['required', Rule::in([
                UserRole::SubAdmin->value,
                UserRole::Operator->value,
                UserRole::Teacher->value,
                UserRole::Student->value,
            ])],
            'student_identifier' => [
                Rule::requiredIf($request->string('role')->toString() === UserRole::Student->value),
                'nullable',
                'string',
                'max:100',
                Rule::unique('users')->where('school_id', $request->integer('school_id')),
            ],
            'grade_level' => [
                Rule::requiredIf($request->string('role')->toString() === UserRole::Student->value),
                'nullable',
                'integer',
                Rule::in([6, 9, 12]),
            ],
        ]);

        $user = User::create([
            'school_id' => $data['school_id'] ?? null,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'student_identifier' => $data['role'] === UserRole::Student->value
                ? $data['student_identifier']
                : null,
            'grade_level' => $data['role'] === UserRole::Student->value
                ? $data['grade_level']
                : null,
            'email_verified_at' => now(),
            'is_active' => true,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
        ]);

        $auditLogger->log($request, 'user.created', $user, ['role' => $user->role->value]);

        return back()->with('success', 'Pengguna berhasil ditambahkan.');
    }

    public function toggleActive(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'user' => 'Anda tidak dapat menonaktifkan akun sendiri.',
            ]);
        }

        if (in_array($user->role, [UserRole::Teacher, UserRole::Operator], true) && $user->approved_at === null && ! $user->is_active) {
            throw ValidationException::withMessages([
                'user' => 'Gunakan tombol Setujui untuk akun guru atau operator yang masih menunggu.',
            ]);
        }

        $user->update([
            'is_active' => ! $user->is_active,
            'approved_at' => $user->approved_at ?? now(),
            'approved_by' => $user->approved_by ?? $request->user()->id,
        ]);
        $auditLogger->log($request, 'user.status_changed', $user, ['is_active' => $user->is_active]);
        $user->notify(new ActionNotification(
            $user->is_active ? 'Akun diaktifkan kembali' : 'Akun dinonaktifkan',
            $user->is_active
                ? 'Akun TOA Anda telah diaktifkan kembali oleh administrator.'
                : 'Akun TOA Anda dinonaktifkan oleh administrator. Hubungi pengelola sekolah bila memerlukan bantuan.',
            route('dashboard', absolute: false),
            $user->is_active ? 'success' : 'warning',
            "account-status:{$user->id}:{$user->updated_at?->timestamp}",
        ));

        return back()->with('success', $user->is_active ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.');
    }

    public function approve(Request $request, User $user, AuditLogger $auditLogger): RedirectResponse
    {
        if (! in_array($user->role, [UserRole::Teacher, UserRole::Operator], true) || $user->approved_at !== null || $user->is_active) {
            throw ValidationException::withMessages([
                'user' => 'Akun ini bukan pendaftaran guru atau operator yang sedang menunggu persetujuan.',
            ]);
        }

        $user->update([
            'is_active' => true,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);
        $auditLogger->log($request, 'user.approved', $user, ['role' => $user->role->value]);
        $user->notify(new ActionNotification(
            'Akun disetujui',
            'Akun TOA Anda telah disetujui dan sekarang dapat digunakan.',
            route('dashboard', absolute: false),
            'success',
        ));

        return back()->with('success', 'Akun guru atau operator disetujui dan sekarang dapat login.');
    }
}
