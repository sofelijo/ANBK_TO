<?php

use App\Models\AiGeneration;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.pgsql.database') !== 'toa_loadtest_20261205') {
    throw new RuntimeException('Isolated database required');
}
$correct = DB::table('question_options')->where('content', 'Pilihan A')->pluck('id', 'question_id');
$mismatch = 0;
$answers = 0;
foreach (DB::table('attempt_answers')->cursor() as $row) {
    $answers++;
    $r = json_decode($row->response, true);
    if (($r['option_ids'] ?? null) !== [(int) $correct[$row->question_id]]) {
        $mismatch++;
    }
}
$attempts = Attempt::query();
echo json_encode(['attempts_by_status' => (clone $attempts)->selectRaw('status,count(*) as count')->groupBy('status')->pluck('count', 'status'), 'participants_with_answers' => DB::table('attempt_answers')->distinct()->count('attempt_id'), 'saved_answers' => $answers, 'mismatched_answers' => $mismatch, 'wrong_scores' => (clone $attempts)->where('status', 'submitted')->where(fn ($q) => $q->where('score', '!=', 30)->orWhere('max_score', '!=', 30))->count(), 'failed_grading' => (clone $attempts)->whereNotNull('grading_failed_at')->count(), 'failed_jobs' => DB::table('failed_jobs')->count(), 'schools' => School::count(), 'students' => User::where('role', 'student')->count(), 'operators' => User::where('role', 'operator')->count(), 'analysis_generations' => AiGeneration::where('type', 'school_assessment_analysis')->count()], JSON_PRETTY_PRINT).PHP_EOL;
