<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StudentLoginCardController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'students' => ['required', 'array', 'min:1', 'max:100'],
            'students.*.id' => ['required', 'integer', 'distinct'],
            'students.*.password' => ['required', 'string', 'max:72'],
        ]);
        $students = User::query()->where('role', UserRole::Student)
            ->when(! $request->user()->hasRole(UserRole::Admin), fn ($query) => $query
                ->where('school_id', $request->user()->school_id)->whereNotNull('school_id'))
            ->whereIn('id', array_column($data['students'], 'id'))
            ->with('school:id,name')->get()->keyBy('id');
        abort_unless($students->count() === count($data['students']), 404);

        $errors = [];
        $passwordChecks = [];
        foreach ($data['students'] as $index => $input) {
            $student = $students[$input['id']];
            $passwordValid = false;
            if ($student->is_active) {
                // Imports may reuse a hash for a shared password. Cache checks within this request only.
                $key = hash('sha256', $student->password."\0".$input['password']);
                $passwordValid = $passwordChecks[$key] ??= Hash::check($input['password'], $student->password);
            }
            if (! $student->is_active) {
                $errors["students.{$index}.password"] = 'Akun siswa belum aktif. Aktifkan akun sebelum mencetak kartu login.';
            } elseif (! $passwordValid) {
                $errors["students.{$index}.password"] = 'Password tidak cocok dengan akun siswa. Isi password yang digunakan saat login.';
            } elseif (! preg_match('/^[0-9]{10}$/D', (string) $student->student_identifier)) {
                $errors["students.{$index}.password"] = 'Lengkapi NISN 10 digit pada akun siswa terlebih dahulu.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $cards = array_map(function (array $input) use ($students): array {
            $student = $students[$input['id']];

            return [
                'id' => $student->id,
                'name' => $student->name,
                'nisn' => $student->student_identifier,
                'password' => $input['password'],
                'school_name' => $student->school?->name ?? 'TOA',
            ];
        }, $data['students']);
        $audit->log($request, 'students.login_cards.prepared', metadata: [
            'student_ids' => array_column($cards, 'id'), 'count' => count($cards),
        ]);

        return response()->json([
            'cards' => $cards,
            'loginUrl' => preg_replace('#^https?://#', '', rtrim(config('app.url'), '/').'/login'),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
