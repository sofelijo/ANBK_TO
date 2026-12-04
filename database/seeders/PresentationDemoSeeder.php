<?php

namespace Database\Seeders;

use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PresentationDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo presentasi hanya boleh dibuat pada lingkungan lokal.');
        }

        DB::transaction(function (): void {
            $school = School::firstOrCreate(['npsn' => '31999990'], [
                'name' => 'SD TOA Demo Presentasi', 'subdistrict' => 'Koja', 'timezone' => 'Asia/Jakarta',
            ]);
            $admin = User::firstOrCreate(['email' => 'admin.presentasi@toa.local'], [
                'school_id' => $school->id, 'name' => 'Admin Demo Presentasi TOA',
                'password' => 'ToaDemo2026!', 'role' => UserRole::Admin,
                'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
            ]);
            foreach (range(1, 10) as $number) {
                User::firstOrCreate(['email' => "siswa.presentasi.{$number}@toa.local"], [
                    'school_id' => $school->id, 'name' => sprintf('Siswa Demo TOA %02d', $number),
                    'password' => 'ToaDemo2026!', 'role' => UserRole::Student,
                    'student_identifier' => sprintf('99000000%02d', $number),
                    'student_password_required' => true, 'grade_level' => 6,
                    'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
                ]);
            }
            $subject = Subject::firstOrCreate(['school_id' => $school->id, 'code' => 'MAT-PRESENTASI'], [
                'name' => 'Matematika', 'ai_question_format' => 'direct',
            ]);
            $competency = Competency::firstOrCreate(['school_id' => $school->id, 'code' => 'NUM6-PRESENTASI'], [
                'subject_id' => $subject->id, 'name' => 'Bilangan, pengukuran, dan data',
                'domain' => 'Numerasi', 'grade_level' => 6,
            ]);
            // Create a new session on each invocation; completed demo attempts remain intact.
            $assessment = Assessment::create([
                'subject_id' => $subject->id, 'created_by' => $admin->id,
                'title' => 'TOA Demo Presentasi · '.now()->format('d-m-Y H:i:s'),
                'description' => 'Satu sesi berisi 10 soal dummy untuk presentasi TOA. Seluruh soal hanya untuk menguji alur aplikasi.',
                'grade_level' => 6, 'duration_minutes' => 20,
                'status' => AssessmentStatus::Published, 'starts_at' => now()->subMinute(),
                'ends_at' => now()->addHour(),
                'settings' => ['type' => Assessment::TYPE_TOGETHER, 'selection_mode' => 'manual',
                    'question_count' => 10, 'shuffle_questions' => false, 'shuffle_options' => false,
                    'require_all_answers' => true],
                'competency_slots' => [$competency->id],
            ]);
            $items = [];
            foreach (range(1, 10) as $number) {
                $correct = ($number - 1) % 4;
                $label = chr(65 + $correct);
                $items[] = [
                    "[DEMO] Soal simulasi nomor {$number}. Untuk menguji pengisian jawaban, pilih opsi {$label}.",
                    ['Pilihan demo A', 'Pilihan demo B', 'Pilihan demo C', 'Pilihan demo D'],
                    $correct,
                    "Ini hanya data dummy untuk presentasi TOA. Jawaban simulasi: {$label}.",
                ];
            }
            foreach ($items as $index => [$prompt, $options, $correct, $explanation]) {
                $question = Question::create([
                    'author_id' => $admin->id, 'competency_id' => $competency->id,
                    'title' => 'TOA Demo Presentasi '.$assessment->id.' · Soal '.($index + 1),
                    'type' => QuestionType::SingleChoice, 'status' => QuestionStatus::Published,
                    'prompt' => $prompt, 'explanation' => $explanation,
                    'difficulty' => $index < 3 ? 1 : 2, 'grade_level' => 6,
                    'approved_by' => $admin->id, 'approved_at' => now(),
                ]);
                foreach ($options as $position => $content) {
                    $question->options()->create(['label' => chr(65 + $position), 'content' => $content,
                        'is_correct' => $position === $correct, 'position' => $position + 1]);
                }
                $assessment->questions()->attach($question, ['position' => $index + 1, 'points' => 1]);
            }
            app(QuestionSnapshotService::class)->snapshotAssessment($assessment);
            $schedule = AssessmentSchedule::create([
                'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
                'scheduled_date' => now()->toDateString(), 'session_number' => 1, 'student_count' => 10,
                'starts_at' => $assessment->starts_at, 'ends_at' => $assessment->ends_at, 'created_by' => $admin->id,
            ]);
            $this->command?->info("Demo siap: paket {$assessment->id}, sesi {$schedule->id}, berakhir {$schedule->ends_at->format('H:i')} WIB.");
        });
    }
}
