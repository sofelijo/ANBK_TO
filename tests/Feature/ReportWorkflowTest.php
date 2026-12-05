<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\User;
use App\Services\ItemAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_view_and_export_school_report(): void
    {
        [$teacher, $assessment] = $this->scenario();

        $this->actingAs($teacher)
            ->get(route('reports.index', ['assessment_id' => $assessment->id, 'show_analysis' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reports/Index')
                ->where('summary.completed', 1)
                ->where('summary.average', 50)
                ->where('itemAnalysis.sample_size', 1)
                ->where('itemAnalysis.reliability.status', 'insufficient_data'));

        $this->actingAs($teacher)
            ->get(route('reports.export', ['assessment_id' => $assessment->id]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_admin_can_view_report_attempts_from_every_school(): void
    {
        [$teacher, $assessment] = $this->scenario();
        $adminSchool = School::create(['name' => 'Sekolah Admin', 'npsn' => '10000012']);
        $admin = User::create([
            'school_id' => $adminSchool->id,
            'name' => 'Admin Global',
            'email' => 'admin-global-report@example.com',
            'password' => 'password',
            'role' => UserRole::Admin,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $this->assertNotSame($teacher->school_id, $admin->school_id);

        $this->actingAs($admin)
            ->get(route('reports.index', ['assessment_id' => $assessment->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.completed', 1)
                ->where('students.0.name', 'Murid'));
    }

    public function test_advanced_item_analysis_flags_problematic_questions_and_calculates_reliability(): void
    {
        [$teacher, $assessment] = $this->analysisScenario();

        $this->actingAs($teacher)
            ->get(route('reports.index', ['assessment_id' => $assessment->id, 'show_analysis' => 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Reports/Index')
                ->where('itemAnalysis.sample_size', 30)
                ->where('itemAnalysis.flagged_count', 2)
                ->where('itemAnalysis.reliability.coefficient', 0)
                ->where('itemAnalysis.reliability.status', 'review')
                ->where('items.0.correct_percentage', 100)
                ->where('items.0.discrimination_percentage', 0)
                ->where('items.0.distractors.functioning', 0)
                ->where('items.0.status', 'review')
                ->where('items.0.flags', fn ($flags): bool => collect($flags)->contains('code', 'too_easy')
                    && collect($flags)->contains('code', 'low_discrimination')
                    && collect($flags)->contains('code', 'ineffective_distractor'))
                ->where('items.1.correct_percentage', 50)
                ->where('items.1.discrimination_percentage', 100)
                ->where('items.1.status', 'healthy')
                ->where('items.2.correct_percentage', 0)
                ->where('items.2.status', 'review'));
    }

    public function test_report_waits_for_a_package_and_does_not_compute_item_analysis_by_default(): void
    {
        [$teacher, $assessment] = $this->scenario();
        $this->mock(ItemAnalysisService::class)->shouldNotReceive('analyze');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->actingAs($teacher)->get(route('reports.index'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('selectedAssessmentId', null)
            ->where('summary', null)
            ->has('students', 0));
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/\bfrom\s+["`]*attempts\b/i', $query['query']);
        }

        $this->get(route('reports.index', ['assessment_id' => $assessment->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 1)
            ->where('analysisLoaded', false)
            ->where('itemAnalysis', null)
            ->has('items', 0));
    }

    public function test_report_paginates_results_but_keeps_summary_and_export_complete(): void
    {
        [$teacher, $assessment] = $this->scenario();
        $original = Attempt::where('assessment_id', $assessment->id)->firstOrFail();
        foreach (range(1, 54) as $index) {
            $student = User::factory()->create([
                'school_id' => $teacher->school_id,
                'role' => UserRole::Student,
                'student_identifier' => 'PAGE-'.$index,
                'grade_level' => 6,
            ]);
            $copy = $original->replicate();
            $copy->public_id = (string) Str::uuid();
            $copy->user_id = $student->id;
            $copy->save();
        }

        $this->actingAs($teacher)->get(route('reports.index', ['assessment_id' => $assessment->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 55)
            ->has('students', 50)
            ->where('studentPagination.currentPage', 1)
            ->where('studentPagination.previousPageUrl', null)
            ->where('studentPagination.nextPageUrl', fn ($url) => str_contains($url, 'page=2')));
        $this->get(route('reports.index', ['assessment_id' => $assessment->id, 'page' => 2]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 55)
            ->has('students', 5)
            ->where('studentPagination.currentPage', 2)
            ->where('studentPagination.nextPageUrl', null));

        $csv = $this->get(route('reports.export', ['assessment_id' => $assessment->id]))->streamedContent();
        $this->assertCount(56, array_filter(explode("\n", trim($csv))));
    }

    public function test_cached_reports_keep_school_scope_and_sub_admin_content_restrictions(): void
    {
        [$teacher, $assessment] = $this->scenario();
        config(['cache.stores.array.serialize' => true]);
        Cache::purge('array');
        $otherSchool = School::create(['name' => 'Sekolah Kedua TOA', 'npsn' => '10000013']);
        $otherTeacher = User::factory()->create(['school_id' => $otherSchool->id, 'role' => UserRole::Teacher]);
        $subAdmin = User::factory()->create(['role' => UserRole::SubAdmin]);

        // Warm the unrestricted analysis before a Sub Admin requests the same package.
        $this->actingAs($teacher)->get(route('reports.index', ['assessment_id' => $assessment->id, 'show_analysis' => 1]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 1)
            ->where('itemAnalysis.sample_size', 1)
            ->has('competencies', 1));
        $this->get(route('reports.index', ['assessment_id' => $assessment->id, 'show_analysis' => 1]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('itemAnalysis.sample_size', 1)
            ->where('competencies.0.competency.name', 'Kompetensi laporan'));
        $this->actingAs($otherTeacher)->get(route('reports.index', ['assessment_id' => $assessment->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 0)
            ->has('students', 0)
            ->has('competencies', 0));
        $this->actingAs($subAdmin)->get(route('reports.index', ['assessment_id' => $assessment->id, 'show_analysis' => 1]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 1)
            ->where('analysisAllowed', false)
            ->where('analysisLoaded', false)
            ->where('itemAnalysis', null)
            ->has('items', 0));
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah Laporan', 'npsn' => '10000002']);
        $teacher = User::create([
            'school_id' => $school->id,
            'name' => 'Guru',
            'email' => 'guru-report@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
        ]);
        $student = User::create([
            'school_id' => $school->id,
            'name' => 'Murid',
            'email' => 'murid-report@example.com',
            'password' => 'password',
            'role' => UserRole::Student,
            'student_identifier' => 'R-001',
            'grade_level' => 6,
            'email_verified_at' => now(),
        ]);
        $competency = Competency::create([
            'school_id' => $school->id,
            'code' => 'LIT6-REPORT',
            'domain' => 'Literasi',
            'name' => 'Kompetensi laporan',
            'grade_level' => 6,
        ]);
        $assessment = Assessment::create([
            'school_id' => $school->id,
            'created_by' => $teacher->id,
            'title' => 'Paket Laporan',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(),
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'status' => AttemptStatus::Submitted,
            'started_at' => now()->subMinutes(20),
            'submitted_at' => now(),
            'duration_seconds' => 1200,
            'score' => 1,
            'max_score' => 2,
            'summary' => 'Ringkasan.',
        ]);
        $attempt->competencyResults()->create([
            'competency_id' => $competency->id,
            'correct_count' => 1,
            'question_count' => 2,
            'percentage' => 50,
        ]);

        return [$teacher, $assessment];
    }

    private function analysisScenario(): array
    {
        $school = School::create(['name' => 'Sekolah Analisis', 'npsn' => '10000004']);
        $teacher = User::create([
            'school_id' => $school->id,
            'name' => 'Guru Analisis',
            'email' => 'guru-analysis@example.com',
            'password' => 'password',
            'role' => UserRole::Teacher,
            'email_verified_at' => now(),
        ]);
        $competency = Competency::create([
            'school_id' => $school->id,
            'code' => 'LIT6-ANALYSIS',
            'domain' => 'Literasi',
            'name' => 'Analisis kualitas soal',
            'grade_level' => 6,
        ]);
        $assessment = Assessment::create([
            'school_id' => $school->id,
            'created_by' => $teacher->id,
            'title' => 'Paket Analisis Butir',
            'grade_level' => 6,
            'duration_minutes' => 30,
            'status' => AssessmentStatus::Published,
        ]);
        $questions = collect([
            ['title' => 'Soal terlalu mudah', 'difficulty' => 1],
            ['title' => 'Soal pembeda baik', 'difficulty' => 2],
            ['title' => 'Soal terlalu sulit', 'difficulty' => 3],
        ])->map(function (array $data) use ($school, $teacher, $competency): Question {
            $question = Question::create([
                'school_id' => $school->id,
                'author_id' => $teacher->id,
                'competency_id' => $competency->id,
                'type' => 'single_choice',
                'status' => QuestionStatus::Published,
                'title' => $data['title'],
                'prompt' => 'Pilih jawaban yang tepat.',
                'difficulty' => $data['difficulty'],
                'grade_level' => 6,
            ]);
            $question->options()->createMany([
                ['label' => 'A', 'content' => 'Jawaban benar', 'is_correct' => true, 'position' => 1],
                ['label' => 'B', 'content' => 'Jawaban pengecoh', 'is_correct' => false, 'position' => 2],
            ]);

            return $question->load('options');
        });
        $assessment->questions()->attach($questions->values()->mapWithKeys(
            fn (Question $question, int $index): array => [$question->id => ['position' => $index + 1, 'points' => 1]],
        )->all());

        foreach (range(1, 30) as $index) {
            $topGroup = $index <= 15;
            $student = User::create([
                'school_id' => $school->id,
                'name' => "Murid {$index}",
                'email' => "murid-analysis-{$index}@example.com",
                'password' => 'password',
                'role' => UserRole::Student,
                'student_identifier' => sprintf('A-%03d', $index),
                'grade_level' => 6,
                'email_verified_at' => now(),
            ]);
            $attempt = Attempt::create([
                'public_id' => (string) Str::uuid(),
                'assessment_id' => $assessment->id,
                'user_id' => $student->id,
                'status' => AttemptStatus::Submitted,
                'started_at' => now()->subMinutes(20),
                'submitted_at' => now(),
                'duration_seconds' => 1200,
                'score' => $topGroup ? 2 : 1,
                'max_score' => 3,
            ]);

            foreach ($questions as $questionIndex => $question) {
                $isCorrect = match ($questionIndex) {
                    0 => true,
                    1 => $topGroup,
                    default => false,
                };
                $selectedOption = $question->options->firstWhere('is_correct', $isCorrect);
                $attempt->answers()->create([
                    'question_id' => $question->id,
                    'response' => ['option_ids' => [$selectedOption->id]],
                    'is_correct' => $isCorrect,
                    'points_awarded' => $isCorrect ? 1 : 0,
                    'duration_seconds' => 30 + $questionIndex,
                    'answered_at' => now(),
                ]);
            }
        }

        return [$teacher, $assessment];
    }
}
