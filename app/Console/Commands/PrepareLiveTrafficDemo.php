<?php

namespace App\Console\Commands;

use App\Models\Assessment;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\ExamPacketService;
use App\Services\QuestionSnapshotService;
use Illuminate\Console\Command;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PrepareLiveTrafficDemo extends Command
{
    protected $signature = 'toa:prepare-live-traffic {--allow-production : Izinkan data sintetis pada server aktif}
        {--sessions-for= : Siapkan sesi login untuk file fixture sintetis yang sudah dibuat}';

    protected $description = 'Siapkan paket 10 soal, 1200 peserta sintetis dan satu akun penguji tanpa mengubah data lama';

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('allow-production')) {
            $this->error('Pengujian server aktif memerlukan --allow-production.');

            return self::FAILURE;
        }
        if ($this->option('sessions-for')) {
            return $this->prepareSessions((string) $this->option('sessions-for'));
        }
        $admin = User::where('role', 'admin')->where('is_active', true)->first();
        if (! $admin) {
            $this->error('Admin aktif diperlukan sebagai pembuat paket uji.');

            return self::FAILURE;
        }
        $run = now()->format('YmdHis').'-'.Str::lower(Str::random(6));
        $password = Str::random(24);
        $expires = now()->addHour();
        $fixture = DB::transaction(function () use ($admin, $run, $password, $expires): array {
            do {
                $prefix = '98'.random_int(1000, 9999);
            } while (User::withTrashed()->where('student_identifier', 'like', $prefix.'%')->exists());
            do {
                $npsn = '98'.random_int(100000, 999999);
            } while (School::where('npsn', $npsn)->exists());
            $school = School::create(['npsn' => $npsn, 'name' => 'SD TOA Uji Trafik '.$run, 'subdistrict' => 'Koja', 'timezone' => 'Asia/Jakarta']);
            $subject = Subject::firstOrCreate(['code' => 'TOA-LIVE-TRAFFIC'], ['name' => 'Matematika Uji Trafik']);
            $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'LIVE-'.$run,
                'name' => 'Penjumlahan', 'domain' => 'Bilangan', 'grade_level' => 6]);
            $assessment = Assessment::create(['subject_id' => $subject->id, 'created_by' => $admin->id,
                'title' => 'TOA Uji Trafik · 10 Soal · '.$run, 'grade_level' => 6,
                'duration_minutes' => 30, 'status' => 'published', 'starts_at' => now()->subMinute(), 'ends_at' => $expires,
                'settings' => ['type' => 'regular', 'selection_mode' => 'manual', 'question_count' => 10,
                    'shuffle_questions' => true, 'shuffle_options' => true, 'live_traffic_run' => $run]]);
            foreach (range(1, 10) as $number) {
                $question = Question::create([
                    'competency_id' => $competency->id, 'author_id' => $admin->id, 'type' => 'single_choice',
                    'status' => 'published', 'grade_level' => 6, 'difficulty' => 1,
                    'prompt' => "Hasil {$number} + 3 adalah …", 'explanation' => "{$number} + 3 = ".($number + 3).'.',
                ]);
                foreach (['A', 'B', 'C', 'D'] as $index => $label) {
                    $question->options()->create(['label' => $label, 'position' => $index + 1,
                        'content' => (string) ($number + 3 + $index), 'is_correct' => $index === 0]);
                }
                $assessment->questions()->attach($question->id, ['position' => $number, 'points' => 1,
                    'snapshot' => json_encode(app(QuestionSnapshotService::class)->build($question), JSON_THROW_ON_ERROR)]);
            }
            $schedule = $assessment->schedules()->create(['school_npsn' => $npsn, 'scheduled_date' => now()->toDateString(),
                'session_number' => 98, 'student_count' => 1201, 'starts_at' => now()->subMinute(), 'ends_at' => $expires, 'created_by' => $admin->id]);
            $hash = Hash::make($password);
            $rows = [];
            $students = [];
            foreach (range(1, 1201) as $number) {
                $nisn = $prefix.sprintf('%04d', $number);
                $rows[] = ['school_id' => $school->id, 'name' => 'Peserta Uji Trafik '.$number,
                    'email' => "live-{$run}-{$number}@toa.invalid", 'role' => 'student', 'grade_level' => 6,
                    'student_identifier' => $nisn, 'password' => $hash, 'student_password_required' => true,
                    'student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id,
                    'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()];
                $students[] = ['nisn' => $nisn];
            }
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table('users')->insert($chunk);
            }

            return ['run' => $run, 'base_url' => config('app.url'), 'assessment_id' => $assessment->id,
                'school_id' => $school->id, 'password' => $password, 'expires_at' => $expires->toISOString(),
                'students' => array_slice($students, 0, 1200), 'manual_student' => $students[1200]];
        });
        if (! app(ExamPacketService::class)->packet(Assessment::findOrFail($fixture['assessment_id']))) {
            $this->error('Data tersimpan, tetapi paket belum siap; jangan mulai trafik.');

            return self::FAILURE;
        }
        $path = 'load-tests/live-'.$run.'.json';
        Storage::disk('local')->put($path, json_encode($fixture, JSON_THROW_ON_ERROR));
        $absolute = Storage::disk('local')->path($path);
        chmod($absolute, 0600);
        $this->line(json_encode(['workload_path' => $absolute, 'run' => $run,
            'assessment_id' => $fixture['assessment_id'], 'prepare_url' => route('attempts.prepare', $fixture['assessment_id']),
            'manual_nisn' => $fixture['manual_student']['nisn'], 'password' => $password,
            'expires_at' => $fixture['expires_at']], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function prepareSessions(string $path): int
    {
        $root = Storage::disk('local')->path('load-tests').DIRECTORY_SEPARATOR;
        $absolute = realpath($path);
        if (! $absolute || ! str_starts_with($absolute, $root.'live-')) {
            $this->error('Gunakan file fixture privat yang dibuat oleh perintah ini.');

            return self::FAILURE;
        }
        $fixture = json_decode(file_get_contents($absolute), true, flags: JSON_THROW_ON_ERROR);
        $assessment = Assessment::findOrFail($fixture['assessment_id']);
        if (data_get($assessment->settings, 'live_traffic_run') !== $fixture['run'] || $assessment->ends_at->lte(now())) {
            $this->error('Paket uji tidak cocok atau sudah berakhir.');

            return self::FAILURE;
        }
        $students = User::where('school_id', $fixture['school_id'])->where('role', 'student')
            ->where('is_active', true)->get()->keyBy('student_identifier');
        $cookieName = config('session.cookie');
        $session = app('session')->driver();
        foreach ($fixture['students'] as &$account) {
            $student = $students->get($account['nisn']);
            if (! $student) {
                throw new \RuntimeException('Peserta sintetis tidak ditemukan di sekolah uji.');
            }
            $session->setId(Str::random(40));
            $session->start();
            $session->flush();
            $session->put(Auth::guard('web')->getName(), $student->id);
            $session->put('student_session_version', (int) $student->student_session_version);
            $session->regenerateToken();
            $session->save();
            $value = CookieValuePrefix::create($cookieName, app('encrypter')->getKey()).$session->getId();
            $account['cookie'] = app('encrypter')->encrypt($value, false);
        }
        unset($account);
        $fixture['cookie_name'] = $cookieName;
        file_put_contents($absolute, json_encode($fixture, JSON_THROW_ON_ERROR), LOCK_EX);
        chmod($absolute, 0600);
        $this->line(json_encode(['workload_path' => $absolute, 'sessions' => count($fixture['students'])]));

        return self::SUCCESS;
    }
}
