<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentAccountActionController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:100'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
            'action' => ['required', Rule::in(['edit', 'password', 'logout', 'activate', 'deactivate', 'delete'])],
            'confirmation' => ['required', Rule::in(['KONFIRMASI'])],
            'name' => ['exclude_unless:action,edit', 'required_if:action,edit', 'nullable', 'string', 'max:255'],
            'nisn' => ['exclude_unless:action,edit', 'required_if:action,edit', 'nullable', 'regex:/^[0-9]{10}$/'],
            'parent_email' => ['exclude_unless:action,edit', 'nullable', 'email', 'max:255'],
            'password' => ['exclude_unless:action,password', 'required_if:action,password', 'nullable', 'string', 'min:6', 'max:72', 'confirmed'],
        ]);
        DB::transaction(function () use ($request, $data, $audit) {
            $students = User::query()->where('role', UserRole::Student)
                ->when(! $request->user()->hasRole(UserRole::Admin), fn ($q) => $q->where('school_id', $request->user()->school_id)->whereNotNull('school_id'))
                ->whereIn('id', $data['student_ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($students->count() === count($data['student_ids']), 404);
            if (in_array($data['action'], ['edit', 'password']) && $students->count() !== 1) {
                throw ValidationException::withMessages(['student_ids' => 'Edit dan reset password dilakukan satu siswa per tindakan.']);
            }
            foreach ($students as $student) {
                $before = $student->only(['name', 'student_identifier', 'parent_email', 'is_active']);
                switch ($data['action']) {
                    case 'edit':
                        if (User::where('student_identifier', $data['nisn'])->where('id', '!=', $student->id)->exists()) {
                            throw ValidationException::withMessages(['nisn' => 'NISN sudah digunakan akun lain.']);
                        }
                        $student->forceFill(['name' => $data['name'], 'student_identifier' => $data['nisn'], 'parent_email' => $data['parent_email'] ?? null]);
                        break;
                    case 'password': $student->forceFill(['password' => $data['password'], 'student_password_required' => true]);
                        break;
                    case 'activate': $student->forceFill(['is_active' => true, 'approved_at' => $student->approved_at ?? now(), 'approved_by' => $request->user()->id]);
                        break;
                    case 'deactivate': $student->forceFill(['is_active' => false, 'approved_at' => $student->approved_at ?? now()]);
                        break;
                    case 'delete':
                        if ($student->attempts()->withoutGlobalScope('current')->exists()
                            || DB::table('retake_request_students')->where('user_id', $student->id)->exists()
                            || AiGeneration::where('requested_by', $student->id)->exists()) {
                            throw ValidationException::withMessages(['student_ids' => 'Siswa memiliki riwayat pengerjaan. Nonaktifkan akun untuk menjaga jawaban dan nilai.']);
                        }
                        break;
                }
                if (in_array($data['action'], ['edit', 'password', 'logout', 'deactivate', 'delete'])) {
                    $student->forceFill(['student_session_version' => (int) $student->student_session_version + 1, 'remember_token' => Str::random(60)]);
                }
                $student->save();
                $audit->log($request, 'student.account.'.$data['action'], $student, ['school_id' => $student->school_id, 'before' => $before, 'after' => $student->only(['name', 'student_identifier', 'parent_email', 'is_active'])]);
                if ($data['action'] === 'delete') {
                    $student->forceDelete();
                }
            }
        });

        return back()->with('success', count($data['student_ids']).' akun siswa berhasil diperbarui.');
    }
}
