<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\RetakeRequest;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RetakeDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Data demo try out ulang hanya boleh dibuat di lokal.');
        }

        DB::transaction(function (): void {
            $school = School::firstOrCreate(['npsn' => '31999993'], [
                'name' => 'SD TOA Demo Try Out Ulang', 'subdistrict' => 'Koja', 'timezone' => 'Asia/Jakarta',
            ]);
            $staff = [];
            foreach (['admin' => 'Admin', 'sub_admin' => 'Sub Admin', 'operator' => 'Operator'] as $role => $label) {
                $staff[$role] = User::firstOrCreate(['email' => "{$role}.ulang@toa.local"], [
                    'school_id' => $school->id, 'name' => "{$label} Demo Try Out Ulang", 'role' => $role,
                    'password' => 'ToaUlang2026!', 'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
                ]);
            }
            $students = collect();
            foreach (range(1, 10) as $number) {
                $email = "siswa{$number}.ulang@toa.local";
                $nisn = sprintf('99000030%02d', $number);
                if (User::where('student_identifier', $nisn)->where('email', '!=', $email)->exists()) {
                    throw new RuntimeException("NISN demo {$nisn} sudah digunakan akun lain.");
                }
                $students->push(User::firstOrCreate(['email' => $email], [
                    'school_id' => $school->id, 'name' => sprintf('Siswa Demo Ulang %02d', $number),
                    'role' => UserRole::Student, 'student_identifier' => $nisn, 'grade_level' => 6,
                    'password' => 'ToaUlang2026!', 'student_password_required' => true,
                    'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
                ]));
            }
            foreach (['MAT' => 'Matematika', 'BIND' => 'Bahasa Indonesia'] as $code => $name) {
                $subject = Subject::firstOrCreate(['code' => "{$code}-DEMO-ULANG"], ['name' => $name]);
                $competency = Competency::firstOrCreate(['code' => "{$code}6-DEMO-ULANG"], [
                    'subject_id' => $subject->id, 'name' => $code === 'MAT' ? 'Operasi bilangan' : 'Memahami informasi',
                    'domain' => $name, 'grade_level' => 6,
                ]);
                $assessment = Assessment::firstOrCreate(['title' => "TOA Demo Ulang · {$name} Kelas 6"], [
                    'created_by' => $staff['admin']->id, 'subject_id' => $subject->id,
                    'description' => 'Paket demo pengajuan try out ulang. Sepuluh siswa memiliki pengerjaan awal untuk simulasi kendala koneksi.',
                    'grade_level' => 6, 'duration_minutes' => 30, 'status' => 'published',
                    'settings' => ['type' => 'regular', 'selection_mode' => 'manual', 'question_count' => 5, 'show_navigation' => true],
                ]);
                foreach (range(1, 5) as $number) {
                    $prompt = $code === 'MAT'
                        ? "Hasil {$number} + {$number} adalah …"
                        : "Rani membaca {$number} buku di perpustakaan. Berapa buku yang dibaca Rani?";
                    $question = Question::firstOrCreate(['competency_id' => $competency->id, 'prompt' => $prompt], [
                        'author_id' => $staff['admin']->id, 'type' => 'single_choice', 'status' => 'published',
                        'grade_level' => 6, 'difficulty' => 1,
                        'explanation' => $code === 'MAT' ? "{$number} + {$number} = ".($number * 2).'.' : "Teks menyebut Rani membaca {$number} buku.",
                    ]);
                    $correct = $code === 'MAT' ? $number * 2 : $number;
                    foreach (['A' => $correct, 'B' => $correct + 1, 'C' => $correct + 2, 'D' => $correct + 3] as $label => $value) {
                        $question->options()->firstOrCreate(['label' => $label], ['position' => ord($label) - 64, 'content' => (string) $value, 'is_correct' => $label === 'A']);
                    }
                    $assessment->questions()->syncWithoutDetaching([$question->id => ['position' => $number, 'points' => 1, 'snapshot' => json_encode(app(QuestionSnapshotService::class)->build($question), JSON_THROW_ON_ERROR)]]);
                }
                foreach ($students as $student) {
                    if (Attempt::withoutGlobalScope('current')->where('assessment_id', $assessment->id)->where('user_id', $student->id)->exists()) {
                        continue;
                    }
                    $attempt = Attempt::create([
                        'assessment_id' => $assessment->id, 'user_id' => $student->id, 'public_id' => (string) Str::uuid(),
                        'status' => 'submitted', 'started_at' => now()->subMinutes(45), 'submitted_at' => now()->subMinutes(30),
                        'duration_seconds' => 900, 'score' => 3, 'max_score' => 5, 'summary' => 'Pengerjaan awal demo sebelum pengajuan ulang karena koneksi terputus.',
                    ]);
                    foreach ($assessment->questions()->with('options')->get() as $index => $question) {
                        $attempt->questions()->attach($question->id, ['position' => $index + 1, 'points' => 1, 'snapshot' => $question->pivot->snapshot]);
                        $option = $question->options->firstWhere('label', $index < 3 ? 'A' : 'B');
                        $attempt->answers()->create(['question_id' => $question->id, 'response' => ['option_ids' => [$option->id]], 'is_correct' => $index < 3, 'points_awarded' => $index < 3 ? 1 : 0, 'answered_at' => now()->subMinutes(35)]);
                    }
                    $attempt->competencyResults()->create(['competency_id' => $competency->id, 'correct_count' => 3, 'question_count' => 5, 'percentage' => 60]);
                }
                if ($code === 'BIND') {
                    $submission = RetakeRequest::firstOrCreate([
                        'school_id' => $school->id, 'assessment_id' => $assessment->id,
                        'reason' => 'Koneksi internet sekolah terputus saat siswa 01–03 mengerjakan. Mohon izin mengerjakan ulang paket Bahasa Indonesia.',
                    ], ['requested_by' => $staff['operator']->id]);
                    if ($submission->wasRecentlyCreated) {
                        foreach ($students->take(3) as $student) {
                            $submission->students()->attach($student->id, [
                                'attempt_id' => Attempt::where('assessment_id', $assessment->id)->where('user_id', $student->id)->value('id'),
                                'student_name' => $student->name, 'student_identifier' => $student->student_identifier,
                            ]);
                        }
                    }
                }
            }
        });
    }
}
