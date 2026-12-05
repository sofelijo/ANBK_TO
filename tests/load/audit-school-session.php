<?php
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.connections.pgsql.database')!=='toa_loadtest_20261205')throw new RuntimeException('Isolated database required');
$correct=Illuminate\Support\Facades\DB::table('question_options')->where('content','Pilihan A')->pluck('id','question_id');
$mismatch=0;$answers=0;
foreach(Illuminate\Support\Facades\DB::table('attempt_answers')->cursor() as $row){$answers++;$r=json_decode($row->response,true);if(($r['option_ids']??null)!==[(int)$correct[$row->question_id]])$mismatch++;}
$attempts=App\Models\Attempt::query();
echo json_encode(['attempts_by_status'=>(clone $attempts)->selectRaw('status,count(*) as count')->groupBy('status')->pluck('count','status'),'participants_with_answers'=>Illuminate\Support\Facades\DB::table('attempt_answers')->distinct()->count('attempt_id'),'saved_answers'=>$answers,'mismatched_answers'=>$mismatch,'wrong_scores'=>(clone $attempts)->where('status','submitted')->where(fn($q)=>$q->where('score','!=',30)->orWhere('max_score','!=',30))->count(),'failed_grading'=>(clone $attempts)->whereNotNull('grading_failed_at')->count(),'failed_jobs'=>Illuminate\Support\Facades\DB::table('failed_jobs')->count(),'schools'=>App\Models\School::count(),'students'=>App\Models\User::where('role','student')->count(),'operators'=>App\Models\User::where('role','operator')->count(),'analysis_generations'=>App\Models\AiGeneration::where('type','school_assessment_analysis')->count()],JSON_PRETTY_PRINT).PHP_EOL;
