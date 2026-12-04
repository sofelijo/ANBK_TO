<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\StudentLoginRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\StudentLoginAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StudentAccessController extends Controller
{
    public function __invoke(StudentLoginRequest $request, AuditLogger $auditLogger): RedirectResponse
    {
        $request->ensureIsNotRateLimited();

        $nisn = $request->string('nisn')->toString();
        $matches = User::query()->with('school')
            ->where('student_identifier', $nisn)
            ->limit(2)->get();
        if ($matches->count() > 1) {
            $request->recordFailedAttempt();
            throw ValidationException::withMessages([
                'nisn' => 'NISN terdaftar pada lebih dari satu akun. Hubungi operator sekolah untuk memperbaiki data akun.',
            ]);
        }
        $student = $matches->first();
        if ($student && $student->role !== UserRole::Student) {
            $request->recordFailedAttempt();

            throw ValidationException::withMessages([
                'nisn' => 'NISN tidak dapat digunakan untuk masuk sebagai siswa.',
            ]);
        }

        if ($student && ! $student->is_active) {
            $request->recordFailedAttempt();

            throw ValidationException::withMessages([
                'nisn' => $student->approved_at === null
                    ? 'Pendaftaran akun masih menunggu persetujuan operator sekolah.'
                    : 'Akun siswa sedang dinonaktifkan. Hubungi operator atau admin sekolah.',
            ]);
        }

        if (! $student) {
            $request->recordFailedAttempt();

            throw ValidationException::withMessages([
                'nisn' => 'Akun belum terdaftar. Silakan daftar sebagai murid terlebih dahulu.',
            ]);
        }

        if ($student->student_password_required
            && (! $request->filled('password') || ! Hash::check($request->string('password')->toString(), $student->password))) {
            $request->recordFailedAttempt();
            throw ValidationException::withMessages(['password' => 'Password siswa belum diisi atau tidak sesuai. Gunakan password dari operator sekolah.']);
        }

        if ($message = app(StudentLoginAccess::class)->denialMessage($student)) {
            throw ValidationException::withMessages(['nisn' => $message]);
        }

        Auth::login($student);
        $request->session()->regenerate();
        $request->session()->put('student_session_version', (int) $student->student_session_version);
        $student->update(['last_login_at' => now()]);
        $request->clearRateLimit();

        $auditLogger->log(
            $request,
            $student->student_password_required ? 'student.logged_in_with_password' : 'student.logged_in_without_password',
            $student,
            ['npsn' => $student->school?->npsn]
        );

        // The saved destination may belong to an operator using this browser earlier.
        $request->session()->forget('url.intended');

        return redirect()->route('dashboard');
    }
}
