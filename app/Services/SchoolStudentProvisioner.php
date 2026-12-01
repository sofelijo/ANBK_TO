<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchoolStudentProvisioner
{
    private array $passwordHashes = [];

    public function create(School $school, User $operator, array $input): User
    {
        $grade = $school->studentGradeLevel();
        if ($grade === null) {
            throw ValidationException::withMessages(['school_id' => 'Jenjang sekolah belum tersedia. Masuk ulang melalui Admin Sudin untuk menyinkronkan profil sekolah.']);
        }
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'nisn' => ['required', 'string', 'regex:/^\d{10}$/D', Rule::unique('users', 'student_identifier')],
            'parent_email' => ['nullable', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:6', 'max:72', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
                    $fail('Password maksimal 72 byte dan tidak boleh memuat karakter kosong.');
                }
            }],
        ], [
            'name.required' => 'Nama siswa wajib diisi.',
            'nisn.required' => 'NISN wajib diisi.',
            'nisn.regex' => 'NISN harus terdiri dari tepat 10 digit. Pertahankan angka nol di depan.',
            'nisn.unique' => 'NISN sudah terdaftar. Akun lama tidak diubah. Hubungi admin jika siswa pindah sekolah.',
            'parent_email.email' => 'Email orang tua tidak valid.',
            'password.required' => 'Password siswa wajib diisi.',
            'password.min' => 'Password siswa minimal 6 karakter.',
        ])->validate();

        // Reuse hashes for repeated passwords within this request only.
        $passwordKey = hash('sha256', $data['password']);
        $passwordHash = $this->passwordHashes[$passwordKey] ??= Hash::make($data['password']);

        try {
            return DB::transaction(fn (): User => User::create([
                'school_id' => $school->id,
                'role' => UserRole::Student,
                'name' => trim($data['name']),
                'student_identifier' => $data['nisn'],
                'grade_level' => $grade,
                'parent_email' => $data['parent_email'] ?? null,
                'email' => "student.{$school->id}.{$data['nisn']}@toa.local",
                'password' => $passwordHash,
                'student_password_required' => true,
                'is_active' => true,
                'approved_at' => now(),
                'approved_by' => $operator->id,
                'email_verified_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['nisn' => 'NISN sudah terdaftar di sekolah ini. Akun lama tidak diubah.']);
        }
    }
}
