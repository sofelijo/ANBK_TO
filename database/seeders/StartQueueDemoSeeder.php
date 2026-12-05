<?php

namespace Database\Seeders;

use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class StartQueueDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo antrean hanya boleh dibuat di lokal.');
        }

        [$assessment, $schedule, $students] = DB::transaction(function (): array {
            $school = School::firstOrCreate(['npsn' => '31999994'], [
                'name' => 'SD TOA Demo Antrean', 'subdistrict' => 'Koja', 'timezone' => 'Asia/Jakarta',
            ]);
            $admin = User::firstOrCreate(['email' => 'admin.antrean@toa.local'], [
                'name' => 'Admin Demo Antrean', 'role' => 'admin', 'password' => 'ToaAntrean2026!',
                'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
            ]);
            // Hash once: all 1,201 local dummy accounts use the same demo password.
            $password = Hash::make('ToaAntrean2026!');
            $existing = User::withTrashed()->where('email', 'like', 'siswa%.antrean@toa.local')->pluck('email')->all();
            $rows = [];
            foreach (range(1, 1201) as $number) {
                $email = "siswa{$number}.antrean@toa.local";
                $nisn = sprintf('991100%04d', $number);
                if (User::withTrashed()->where('student_identifier', $nisn)->where('email', '!=', $email)->exists()) {
                    throw new RuntimeException("NISN dummy {$nisn} sudah digunakan akun lain.");
                }
                if (in_array($email, $existing, true)) {
                    continue;
                }
                $rows[] = [
                    'school_id' => $school->id, 'name' => sprintf('Siswa Demo Antrean %04d', $number),
                    'email' => $email, 'student_identifier' => $nisn, 'role' => 'student', 'grade_level' => 6,
                    'password' => $password, 'student_password_required' => true, 'is_active' => true,
                    'approved_at' => now(), 'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table('users')->insert($chunk);
            }
            $students = User::where('school_id', $school->id)->where('role', 'student')
                ->where('email', 'like', 'siswa%.antrean@toa.local')->orderBy('student_identifier')->get();
            if ($students->count() !== 1201) {
                throw new RuntimeException('Akun demo telah berubah. Periksa sekolah demo sebelum mengisi antrean.');
            }
            $subject = Subject::firstOrCreate(['code' => 'MAT-DEMO-ANTREAN'], ['name' => 'Matematika Demo Antrean']);
            $competency = Competency::firstOrCreate(['code' => 'MAT6-DEMO-ANTREAN'], [
                'subject_id' => $subject->id, 'name' => 'Penjumlahan', 'domain' => 'Bilangan', 'grade_level' => 6,
            ]);
            $assessment = Assessment::firstOrCreate(['subject_id' => $subject->id, 'created_by' => $admin->id], [
                'title' => 'TOA Demo Antrean', 'grade_level' => 6,
                'duration_minutes' => 30, 'status' => 'published',
                'settings' => ['type' => 'together', 'selection_mode' => 'manual', 'question_count' => 1,
                    'local_start_queue_demo' => true],
            ]);
            // Reset only the tester's current dummy attempt; retain its answers as history.
            foreach ($assessment->attempts()->where('user_id', $students->last()->id)->get() as $attempt) {
                $attempt->update(['archive_slot' => $attempt->id, 'archived_at' => now()]);
            }
            $revision = (int) data_get($assessment->settings, 'local_demo_revision', 0) + 1;
            $assessment->update(['title' => 'TOA Demo Antrean', 'settings' => [
                ...$assessment->settings, 'local_demo_revision' => $revision,
            ]]);
            // A new snapshot produces a fresh packet hash, so the browser prepares it again.
            $number = 2 + $revision;
            $correct = $number + 3;
            $question = Question::firstOrCreate(['competency_id' => $competency->id], [
                'prompt' => 'Hasil 2 + 3 adalah …',
                'author_id' => $admin->id, 'type' => 'single_choice', 'status' => 'published',
                'grade_level' => 6, 'difficulty' => 1, 'explanation' => '2 + 3 = 5.',
            ]);
            $question->update(['prompt' => "Hasil {$number} + 3 adalah …", 'explanation' => "{$number} + 3 = {$correct}."]);
            foreach (['A' => $correct, 'B' => $correct + 1, 'C' => $correct + 2, 'D' => $correct + 3] as $label => $value) {
                $question->options()->updateOrCreate(['label' => $label], [
                    'position' => ord($label) - 64, 'content' => (string) $value, 'is_correct' => $label === 'A',
                ]);
            }
            $assessment->questions()->syncWithoutDetaching([$question->id => [
                'position' => 1, 'points' => 1,
                'snapshot' => json_encode(app(QuestionSnapshotService::class)->build($question), JSON_THROW_ON_ERROR),
            ]]);
            // Session 99 isolates the dummy queue from real school sessions 1–4.
            $schedule = AssessmentSchedule::updateOrCreate([
                'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            ], [
                'scheduled_date' => now()->toDateString(), 'session_number' => 99, 'student_count' => 1201,
                'starts_at' => now()->subMinute(), 'ends_at' => now()->addHours(2), 'created_by' => $admin->id,
            ]);

            return [$assessment, $schedule, $students];
        });

        $slot = 'assessment-start:'.$schedule->scheduled_date->toDateString().':99';
        Cache::lock($slot.':demo-setup', 60)->block(3, function () use ($slot, $schedule, $students): void {
            Cache::forget($slot.':next');
            Cache::forget($slot.':next:240');
            foreach ($students as $student) {
                Cache::forget("assessment-start:ticket:{$schedule->id}:{$student->id}");
                Cache::forget("assessment-start:ticket:{$schedule->id}:{$student->id}:joined-at");
            }
            Cache::put("assessment-start:demo:{$schedule->id}:{$students->last()->id}",
                $students->take(1200)->modelKeys(), $schedule->ends_at->copy()->addMinute());
        });

        $this->command?->info('1.200 peserta di depan; akunmu urutan 1.201 (5 menit pada 240 peserta/menit).');
        $this->command?->info('NISN: 9911001201 | Password: ToaAntrean2026!');
        $this->command?->info('Buka: '.route('attempts.prepare', $assessment));
        $this->command?->info('Soal akan disiapkan ulang. Antrean 5 menit dimulai setelah menekan Mulai.');
    }
}
