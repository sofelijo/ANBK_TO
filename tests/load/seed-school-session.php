<?php

use App\Models\ApplicationSetting;
use App\Models\Assessment;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use App\Services\AssessmentScheduleCapacityService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Disposable test databases only. Never run this fixture against production data.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.pgsql.database') !== 'toa_loadtest_20261205'
    || ! str_contains(config('app.url'), ':18085') || User::count() !== 0) {
    throw new RuntimeException('A fresh isolated load-test database on port 18085 is required.');
}
$weights = [60, 45, 32, 31, 30, 30, 30, 29, 28, 27, 25, 24, 22, 21, 21, 20, 20, 20, 20, 20, 20, 20, 20, 20, 20, 20, 20, 20, 20, 19, 19, 18, 18, 17, 16, 16, 16, 16, 16, 16, 16, 16, 16, 15, 15, 15, 15, 15, 15, 13, 13, 13, 13, 13, 11, 9, 5];
$counts = array_map(fn ($n) => (int) floor($n * 1200 / array_sum($weights)), $weights);
$remainders = array_keys($weights);
usort($remainders, fn ($a, $b) => ($weights[$b] * 1200 % 1150) <=> ($weights[$a] * 1200 % 1150));
foreach (array_slice($remainders, 0, 1200 - array_sum($counts)) as $i) {
    $counts[$i]++;
}
$hash = Hash::make('load-test-only');
$owner = User::create(['name' => 'Admin Uji TOA', 'email' => 'admin@load.toa.invalid', 'password' => $hash, 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approved_at' => now()]);
$competency = Competency::create(['code' => 'LOAD6', 'domain' => 'Literasi', 'name' => 'Kompetensi Uji Beban TOA', 'grade_level' => 6]);
$questionIds = [];
for ($i = 1; $i <= 32; $i++) {
    $q = Question::create(['author_id' => $owner->id, 'competency_id' => $competency->id, 'type' => 'single_choice', 'status' => 'published', 'prompt' => "Soal sintetis TOA {$i}: pilih jawaban A.", 'stimulus' => str_repeat('Bacaan sintetis untuk pengujian layanan TOA. ', 20), 'difficulty' => 2, 'grade_level' => 6]);
    foreach (['A', 'B', 'C', 'D'] as $j => $label) {
        $q->options()->create(['label' => $label, 'content' => 'Pilihan '.$label, 'is_correct' => $j === 0, 'position' => $j + 1]);
    }
    $questionIds[] = $q->id;
}
$assessment = Assessment::create(['created_by' => $owner->id, 'title' => 'Uji 1200 Siswa dan 57 Operator TOA', 'grade_level' => 6, 'duration_minutes' => 90, 'status' => 'published', 'settings' => ['type' => 'together', 'selection_mode' => 'automatic', 'question_count' => 30, 'candidate_question_ids' => $questionIds, 'require_all_answers' => true, 'shuffle_questions' => true, 'shuffle_options' => true]]);
foreach ($questionIds as $i => $id) {
    $assessment->questions()->attach($id, ['position' => $i + 1, 'points' => 1]);
}
$students = [];
$operators = [];
$sequence = 0;
foreach ($counts as $i => $count) {
    $school = School::create(['name' => 'Sekolah Sintetis TOA '.($i + 1), 'npsn' => (string) (69000001 + $i), 'subdistrict' => 'Koja', 'settings' => ['student_grade_level' => 6]]);
    $operator = User::create(['school_id' => $school->id, 'name' => 'Operator Sintetis '.($i + 1), 'email' => 'operator'.($i + 1).'@load.toa.invalid', 'password' => $hash, 'role' => 'operator', 'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now()]);
    $schedule = $assessment->schedules()->create(['school_npsn' => $school->npsn, 'scheduled_date' => '2026-12-07', 'session_number' => 3, 'student_count' => $count, 'starts_at' => now()->subMinutes(10), 'ends_at' => now()->addMinutes(110), 'created_by' => $operator->id]);
    $firstStudent = null;
    for ($j = 0; $j < $count; $j++) {
        $sequence++;
        $student = User::create(['school_id' => $school->id, 'name' => 'Siswa Sintetis '.$sequence, 'email' => 'student'.$sequence.'@load.toa.invalid', 'password' => $hash, 'role' => 'student', 'student_identifier' => (string) (9000000000 + $sequence), 'grade_level' => 6, 'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(), 'student_password_required' => true, 'student_login_restricted' => true, 'student_login_schedule_id' => $schedule->id]);
        $firstStudent ??= $student->id;
        $students[] = ['id' => $student->id, 'nisn' => $student->student_identifier, 'npsn' => $school->npsn, 'school_id' => $school->id];
    }
    $session = $app['session']->driver();
    $session->setId(Str::random(40));
    $session->start();
    $session->flush();
    $session->put(Auth::guard('web')->getName(), $operator->id);
    $session->put('admin_sso_user_id', $operator->id);
    $session->regenerateToken();
    $session->save();
    $name = config('session.cookie');
    $value = CookieValuePrefix::create($name, $app['encrypter']->getKey()).$session->getId();
    $operators[] = ['school_id' => $school->id, 'student_id' => $firstStudent, 'cookie' => $app['encrypter']->encrypt($value, false)];
}
ApplicationSetting::updateOrCreate(['key' => AssessmentScheduleCapacityService::SETTINGS_KEY], ['value' => '1200']);
$fixture = ['assessment_id' => $assessment->id, 'cookie_name' => config('session.cookie'), 'students' => $students, 'operators' => $operators, 'counts' => $counts, 'reference' => ['date' => '2026-12-07', 'session' => 3, 'schools' => 57, 'booked_students' => 1150]];
file_put_contents('/tmp/toa-workload.json', json_encode($fixture, JSON_PRETTY_PRINT));
chmod('/tmp/toa-workload.json', 0600);
echo json_encode(['assessment_id' => $assessment->id, 'students' => count($students), 'operators' => count($operators), 'counts' => $counts]).PHP_EOL;
