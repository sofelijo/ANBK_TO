<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\User;
use App\Services\TogetherRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StudentPdfResultTest extends TestCase
{
    use RefreshDatabase;

    private function attempt(Assessment $assessment, string $name, int $score, int $duration = 600, array $extra = []): Attempt
    {
        $student = User::factory()->create(['name' => $name, 'role' => UserRole::Student]);

        return Attempt::create(array_merge([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
            'user_id' => $student->id, 'status' => 'submitted', 'score' => $score, 'max_score' => 30,
            'duration_seconds' => $duration, 'started_at' => now()->subHour(), 'submitted_at' => now()->subMinute(),
            'result_available_at' => now()->subSecond(),
        ], $extra));
    }

    private function assessment(): Assessment
    {
        return Assessment::create(['created_by' => User::factory()->create()->id, 'title' => 'Paket TOA',
            'grade_level' => 6, 'duration_minutes' => 90, 'status' => 'published',
            'settings' => ['type' => Assessment::TYPE_TOGETHER, 'review_release_at' => now()->subHour()->toIso8601String()]]);
    }

    public function test_pdf_rank_matches_package_ranking_and_excludes_other_packages_unfinished_and_archived_attempts(): void
    {
        $assessment = $this->assessment();
        $target = $this->attempt($assessment, 'Budi', 24, 700);
        $this->attempt($assessment, 'Zaki', 27, 900);
        $this->attempt($assessment, 'Ayu', 24, 500);
        $this->attempt($assessment, 'Ani', 24, 700);
        $this->attempt($assessment, 'Deni', 24, 700);
        $this->attempt($assessment, 'Belum selesai', 30, 100, ['status' => 'processing']);
        $this->attempt($assessment, 'Tanpa nilai', 0, 100, ['max_score' => 0]);
        $this->attempt($assessment, 'Arsip', 30, 100, ['archive_slot' => 1, 'archived_at' => now()]);
        $this->attempt($this->assessment(), 'Paket lain', 30);
        $service = app(TogetherRankingService::class);
        $expected = $service->individuals($service->attempts($assessment))->firstWhere('student.id', $target->user_id);
        $rank = $service->forAttempt($target);
        $this->assertSame(4, $rank['position']);
        $this->assertSame($expected['rank'], $rank['position']);
        $this->assertSame(5, $rank['participants']);
        $this->assertNotEmpty($rank['calculated_at']);
    }

    public function test_released_result_supplies_only_own_pdf_identity_score_and_rank_and_keeps_access_checks(): void
    {
        $assessment = $this->assessment();
        $attempt = $this->attempt($assessment, 'Siswa TOA', 24);
        $this->attempt($assessment, 'Peserta lain', 27);
        $this->actingAs($attempt->student)->get(route('attempts.result.details', $attempt->public_id))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attempts/Result')->where('pdfResult.student_name', 'Siswa TOA')
            ->where('pdfResult.score', 24)->where('pdfResult.max_score', 30)
            ->where('pdfResult.ranking.position', 2)->where('pdfResult.ranking.participants', 2)
            ->missing('pdfResult.ranking.positions'));
        $this->actingAs(User::factory()->create(['role' => UserRole::Student]))
            ->get(route('attempts.result.details', $attempt->public_id))->assertNotFound();
    }

    public function test_newly_finished_student_gets_a_rank_even_when_the_shared_snapshot_is_older(): void
    {
        $assessment = $this->assessment();
        $first = $this->attempt($assessment, 'Pertama', 27);
        $service = app(TogetherRankingService::class);
        $this->assertSame(1, $service->forAttempt($first)['participants']);
        $next = $this->attempt($assessment, 'Baru selesai', 24);
        $this->assertSame(2, $service->forAttempt($next)['position']);
        $this->assertSame(2, $service->forAttempt($next)['participants']);
    }

    public function test_locked_result_does_not_supply_pdf_details(): void
    {
        $assessment = $this->assessment();
        $assessment->update(['settings' => ['type' => Assessment::TYPE_TOGETHER, 'review_release_at' => now()->addDay()->toIso8601String()]]);
        $attempt = $this->attempt($assessment, 'Siswa TOA', 24);
        $this->actingAs($attempt->student)->get(route('attempts.result.details', $attempt->public_id))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('reviewRelease.locked', true)->missing('pdfResult')->where('questionReviews', []));
    }
}
