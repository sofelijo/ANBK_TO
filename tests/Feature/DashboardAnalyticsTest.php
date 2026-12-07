<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\School;
use App\Models\User;
use App\Services\TogetherRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_sees_only_active_and_upcoming_school_sessions_for_their_grade(): void
    {
        $this->travelTo(now()->startOfDay()->setTime(8, 0));
        $school = School::create(['name' => 'SD TOA', 'npsn' => '30000001']);
        $student = $this->student($school, 'Siswa TOA', 'TOA-01');
        $assessment = Assessment::create([
            'created_by' => $student->id,
            'title' => 'Try Out Bersama Kelas 6',
            'grade_level' => 6,
            'duration_minutes' => 60,
            'status' => AssessmentStatus::Published,
            'settings' => ['type' => Assessment::TYPE_TOGETHER],
        ]);
        $makeSchedule = fn (array $overrides = []) => AssessmentSchedule::create([
            'assessment_id' => $assessment->id,
            'school_npsn' => $school->npsn,
            'scheduled_date' => now()->toDateString(),
            'session_number' => 1,
            'student_count' => 20,
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addMinutes(30),
            'created_by' => $student->id,
            ...$overrides,
        ]);

        // Create the upcoming session first to verify chronological ordering.
        $upcoming = $makeSchedule([
            'session_number' => 2,
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
        ]);
        $active = $makeSchedule();
        $makeSchedule(['school_npsn' => '30000002']);
        $makeSchedule(['session_number' => 3, 'starts_at' => now()->subHours(2), 'ends_at' => now()]);
        $otherGrade = $assessment->replicate();
        $otherGrade->grade_level = 5;
        $otherGrade->save();
        $makeSchedule(['assessment_id' => $otherGrade->id, 'session_number' => 4]);
        $draft = $assessment->replicate();
        $draft->status = AssessmentStatus::Draft;
        $draft->save();
        $makeSchedule(['assessment_id' => $draft->id, 'session_number' => 5]);

        $this->actingAs($student)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('mode', 'student')
                ->has('schoolSchedules', 2)
                ->where('schoolSchedules.0.id', $active->id)
                ->where('schoolSchedules.0.assessmentTitle', $assessment->title)
                ->where('schoolSchedules.0.sessionNumber', 1)
                ->where('schoolSchedules.0.time', '07:30–08:30')
                ->where('schoolSchedules.0.isActive', true)
                ->where('schoolSchedules.1.id', $upcoming->id)
                ->where('schoolSchedules.1.isActive', false));
    }

    public function test_student_without_a_school_has_no_school_sessions(): void
    {
        $student = User::factory()->create([
            'role' => UserRole::Student,
            'school_id' => null,
            'grade_level' => 6,
            'is_active' => true,
        ]);

        $this->actingAs($student)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('schoolSchedules', 0));
    }

    public function test_admin_and_sub_admin_dashboard_skip_analytics_until_requested(): void
    {
        $this->mock(TogetherRankingService::class)
            ->shouldNotReceive('preview');

        foreach ([UserRole::Admin, UserRole::SubAdmin] as $role) {
            $user = User::factory()->create([
                'role' => $role,
                'is_active' => true,
                'approved_at' => now(),
            ]);

            DB::enableQueryLog();
            DB::flushQueryLog();
            $response = $this->actingAs($user)->get(route('dashboard'));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $response->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('mode', 'admin')
                ->where('analyticsLoaded', false)
                ->missing('stats')
                ->missing('schools')
                ->missing('districts')
                ->missing('rankingPreview'));

            foreach ($queries as $query) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(?:from|join)\s+["`]*(?:schools|attempts|assessments)\b/i',
                    $query['query'],
                    'The initial dashboard must not query analytics tables.',
                );
            }

            $this->actingAs($user)->get(route('dashboard', ['show_data' => 0]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('analyticsLoaded', false)
                    ->missing('stats'));
        }
    }

    public function test_admin_sees_regional_analytics_for_all_three_subdistricts(): void
    {
        $kelapaGading = School::create([
            'name' => 'SD Kelapa Gading',
            'npsn' => '10000001',
            'subdistrict' => 'Kelapa Gading',
        ]);
        $cilincing = School::create([
            'name' => 'SD Cilincing',
            'npsn' => '10000002',
            'subdistrict' => 'Cilincing',
        ]);
        $koja = School::create([
            'name' => 'SD Koja',
            'npsn' => '10000003',
            'subdistrict' => 'Koja',
        ]);
        $unclassified = School::create([
            'name' => 'SD Belum Lengkap',
            'npsn' => '10000004',
        ]);
        $admin = $this->user($unclassified, 'Admin Wilayah', UserRole::Admin, 'admin-wilayah@toa.local');

        $kelapaStudentOne = $this->student($kelapaGading, 'Siswa KG 1', 'KG-01');
        $this->student($kelapaGading, 'Siswa KG 2', 'KG-02');
        $cilincingStudent = $this->student($cilincing, 'Siswa Cilincing', 'CL-01');
        $this->student($koja, 'Siswa Koja', 'KJ-01');

        $this->completedAttempt($kelapaGading, $admin, $kelapaStudentOne, 8, 10);
        $this->completedAttempt($cilincing, $admin, $cilincingStudent, 5, 10);

        foreach ([UserRole::Admin, UserRole::SubAdmin] as $role) {
            $admin->update(['role' => $role]);
            $this->actingAs($admin)
                ->get(route('dashboard', ['show_data' => 1]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Dashboard')
                    ->where('mode', 'admin')
                    ->where('analyticsLoaded', true)
                    ->where('stats.schools', 4)
                    ->where('stats.students', 4)
                    ->where('stats.participants', 2)
                    ->where('stats.completedAttempts', 2)
                    ->where('stats.participationRate', 50)
                    ->where('stats.averageScore', 65)
                    ->where('stats.unclassifiedSchools', 1)
                    ->has('districts', 3)
                    ->where('districts.0.name', 'Kelapa Gading')
                    ->where('districts.0.students', 2)
                    ->where('districts.0.participationRate', 50)
                    ->where('districts.0.averageScore', 80)
                    ->where('districts.1.name', 'Cilincing')
                    ->where('districts.1.participationRate', 100)
                    ->where('districts.2.name', 'Koja')
                    ->where('districts.2.completedAttempts', 0)
                    ->has('schools', 4));
        }
    }

    public function test_warm_regional_dashboard_does_not_repeat_analytics_queries(): void
    {
        $school = School::create(['name' => 'Sekolah Cache TOA', 'npsn' => '10000005']);
        $admin = $this->user($school, 'Admin TOA', UserRole::Admin, 'admin-cache@toa.local');
        config(['cache.stores.array.serialize' => true]);
        Cache::purge('array');
        $this->actingAs($admin)->get(route('dashboard', ['show_data' => 1]))->assertOk();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $response = $this->get(route('dashboard', ['show_data' => 1]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stats.schools', 1)
            ->where('schools.0.name', $school->name)
            ->has('districts', 3));
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/\b(?:from|join)\s+["`]*(?:schools|attempts|assessments)\b/i', $query['query']);
        }
    }

    public function test_regional_dashboard_defaults_to_all_packages_and_isolates_filtered_summaries(): void
    {
        $school = School::create(['name' => 'SD Filter TOA', 'npsn' => '30000009', 'subdistrict' => 'Koja']);
        $admin = $this->user($school, 'Admin Filter TOA', UserRole::Admin, 'admin-filter@toa.local');
        $student = $this->student($school, 'Siswa Filter Satu', 'FILTER-01');
        $other = $this->student($school, 'Siswa Filter Dua', 'FILTER-02');
        $first = $this->completedAttempt($school, $admin, $student, 8, 10);
        $second = $this->completedAttempt($school, $admin, $student, 2, 10);
        $extra = $second->replicate();
        $extra->fill(['user_id' => $other->id, 'public_id' => (string) Str::uuid(), 'score' => 6]);
        $extra->save();
        $empty = $first->assessment->replicate();
        $empty->title = 'Paket TOA Belum Dikerjakan';
        $empty->save();
        $url = route('dashboard', ['show_data' => 1]);
        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('selectedAssessment', null)->has('assessmentOptions', 3)
            ->where('stats.students', 2)->where('stats.completedAttempts', 3)->where('stats.participants', 2));
        foreach ([[$first->assessment_id, 1, 1, 80, 50], [$second->assessment_id, 2, 2, 40, 100]] as [$id, $completed, $participants, $average, $rate]) {
            $this->get(route('dashboard', ['show_data' => 1, 'assessment_id' => $id]))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('selectedAssessment.id', $id)->where('stats.students', 2)
                    ->where('stats.completedAttempts', $completed)->where('stats.participants', $participants)
                    ->where('stats.averageScore', $average)->where('stats.participationRate', $rate)
                    ->where('districts.2.completedAttempts', $completed)->where('districts.2.averageScore', $average)
                    ->where('schools.0.completedAttempts', $completed)->where('schools.0.participants', $participants)
                    ->where('rankingPreview.assessmentCount', 1)->where('rankingPreview.participantCount', $participants)
                    ->where('rankingPreview.schools.0.averageScore', $average));
        }
        $this->get(route('dashboard', ['show_data' => 1, 'assessment_id' => $empty->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selectedAssessment.id', $empty->id)->where('stats.completedAttempts', 0)
                ->where('stats.participants', 0)->where('stats.averageScore', 0)
                ->has('rankingPreview.schools', 0));
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('selectedAssessment', null)->where('stats.completedAttempts', 3)->where('stats.participants', 2));
        $this->get(route('dashboard', ['show_data' => 1, 'assessment_id' => 999999]))
            ->assertSessionHasErrors('assessment_id');
    }

    public function test_operator_dashboard_exposes_school_subdistrict_and_performance(): void
    {
        $school = School::create([
            'name' => 'SD Koja Utara',
            'npsn' => '20000001',
            'subdistrict' => 'Koja',
        ]);
        $operator = $this->user($school, 'Operator Koja', UserRole::Operator, 'operator-koja@toa.local');
        $student = $this->student($school, 'Siswa Koja', 'KJ-11');
        $this->completedAttempt($school, $operator, $student, 9, 10);

        $this->actingAs($operator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('mode', 'operator')
                ->where('school.subdistrict', 'Koja')
                ->where('stats.students', 1)
                ->where('stats.completedAttempts', 1)
                ->where('stats.participationRate', 100)
                ->where('stats.averageScore', 90));
    }

    private function user(School $school, string $name, UserRole $role, string $email): User
    {
        return User::create([
            'school_id' => $school->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password',
            'role' => $role,
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);
    }

    private function student(School $school, string $name, string $identifier): User
    {
        return User::create([
            'school_id' => $school->id,
            'name' => $name,
            'email' => strtolower($identifier).'@toa.local',
            'password' => 'password',
            'role' => UserRole::Student,
            'student_identifier' => $identifier,
            'grade_level' => 6,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function completedAttempt(
        School $school,
        User $creator,
        User $student,
        int $score,
        int $maxScore,
    ): Attempt {
        $assessment = Assessment::create([
            'school_id' => $school->id,
            'created_by' => $creator->id,
            'title' => "Try Out {$school->name}",
            'grade_level' => 6,
            'duration_minutes' => 60,
            'status' => AssessmentStatus::Published,
        ]);

        return Attempt::create([
            'public_id' => (string) Str::uuid(),
            'assessment_id' => $assessment->id,
            'user_id' => $student->id,
            'status' => AttemptStatus::Submitted,
            'started_at' => now()->subHour(),
            'submitted_at' => now(),
            'duration_seconds' => 3600,
            'score' => $score,
            'max_score' => $maxScore,
        ]);
    }
}
