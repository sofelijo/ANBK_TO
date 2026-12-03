<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AdminSchoolDirectoryService;
use App\Services\NotificationAudience;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $requestedRole = $request->string('account_type')->toString();

        if ($requestedRole === UserRole::Operator->value) {
            return to_route('login')->withErrors(['sso' => User::OPERATOR_SSO_MESSAGE]);
        }

        return Inertia::render('Auth/Register', [
            'initialAccountType' => in_array($requestedRole, [
                UserRole::Teacher->value,
            ], true) ? $requestedRole : UserRole::Student->value,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, NotificationAudience $audience, AdminSchoolDirectoryService $directory): RedirectResponse
    {
        if ($request->string('account_type')->toString() === UserRole::Operator->value) {
            throw ValidationException::withMessages(['account_type' => User::OPERATOR_SSO_MESSAGE]);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                Rule::requiredIf($request->string('account_type')->toString() !== UserRole::Student->value),
                'nullable',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class, 'email'),
            ],
            'parent_email' => [
                Rule::requiredIf($request->string('account_type')->toString() === UserRole::Student->value),
                'nullable',
                'string',
                'lowercase',
                'email',
                'max:255',
            ],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'npsn' => ['required', 'digits:8'],
            'account_type' => ['required', Rule::in([
                UserRole::Student->value,
                UserRole::Teacher->value,
            ])],
            'student_identifier' => [
                Rule::requiredIf($request->string('account_type')->toString() === UserRole::Student->value),
                'nullable',
                'digits:10',
            ],
            'grade_level' => [
                Rule::requiredIf($request->string('account_type')->toString() === UserRole::Student->value),
                'nullable',
                'integer',
                Rule::in([6, 9, 12]),
            ],
        ]);

        $npsn = trim($data['npsn']);
        $school = School::firstOrCreate(
            ['npsn' => $npsn],
            ['name' => "Sekolah NPSN {$npsn}"]
        );

        if ($school->wasRecentlyCreated || $school->subdistrict === null) {
            $directory->sync($school);
        }

        $role = UserRole::from($data['account_type']);

        if ($role === UserRole::Student) {
            $request->validate([
                'student_identifier' => [
                    Rule::unique('users'),
                ],
            ]);
        }

        $user = User::create([
            'school_id' => $school->id,
            'name' => $data['name'],
            'email' => $role === UserRole::Student
                ? "student.{$school->id}.{$data['student_identifier']}@toa.local"
                : $data['email'],
            'parent_email' => $role === UserRole::Student ? $data['parent_email'] : null,
            'password' => Hash::make($data['password']),
            'role' => $role,
            'student_identifier' => $role === UserRole::Student ? $data['student_identifier'] : null,
            'grade_level' => $role === UserRole::Student ? $data['grade_level'] : null,
            'is_active' => false,
            'approved_at' => null,
        ]);

        event(new Registered($user));

        $roleLabel = match ($role) {
            UserRole::Student => 'siswa',
            default => 'guru',
        };
        $audience->send(
            $audience->approversForRegistration($role, $school->id),
            new ActionNotification(
                'Pendaftaran baru menunggu persetujuan',
                "{$user->name} mendaftar sebagai {$roleLabel} di {$school->name}.",
                $role === UserRole::Student
                    ? route('school.students.index', ['status' => 'pending'], absolute: false)
                    : route('admin.users.index', ['status' => 'pending'], absolute: false),
                'warning',
                "registration:{$user->id}",
            ),
        );

        $status = match ($role) {
            UserRole::Student => 'Pendaftaran murid berhasil. Akun Anda menunggu persetujuan operator sekolah.',
            default => 'Pendaftaran guru berhasil. Akun Anda menunggu persetujuan admin sekolah.',
        };

        $redirect = to_route('login')->with('status', $status);

        if ($role === UserRole::Teacher) {
            $redirect = $redirect->with('pending_school_id', $school->id);
        }

        return $redirect;
    }
}
