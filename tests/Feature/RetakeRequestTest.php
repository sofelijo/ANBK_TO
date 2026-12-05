<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\GradeAttempt;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\RetakeRequest;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RetakeRequestTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $school = School::create(['name' => 'SD TOA', 'npsn' => '12345678', 'subdistrict' => 'Koja']);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator, 'is_active' => true, 'approved_at' => now()]);
        $assessment = Assessment::create(['created_by' => $operator->id, 'title' => 'Paket TOA', 'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'published']);
        $students = User::factory()->count(2)->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => true, 'approved_at' => now()]);
        foreach ($students as $student) {
            Attempt::create(['assessment_id' => $assessment->id, 'user_id' => $student->id, 'public_id' => (string) Str::uuid(), 'status' => 'submitted', 'started_at' => now()->subHour(), 'submitted_at' => now(), 'score' => 75]);
        }

        return [$operator, $assessment, $students];
    }

    private function payload(Assessment $assessment, $students): array
    {
        return ['assessment_id' => $assessment->id, 'student_ids' => $students->modelKeys(), 'reason' => 'Koneksi sekolah terputus saat pengerjaan.'];
    }

    public function test_operator_can_submit_multiple_students_with_private_evidence_and_notifications(): void
    {
        Storage::fake('local');
        [$operator, $assessment, $students] = $this->scenario();
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $subAdmin = User::factory()->create(['role' => UserRole::SubAdmin, 'is_active' => true]);
        $this->actingAs($operator)->post(route('retakes.store'), [...$this->payload($assessment, $students), 'evidence' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors()->assertRedirect();
        $submission = RetakeRequest::sole();
        $this->assertSame('pending', $submission->status);
        $this->assertCount(2, $submission->students);
        $this->assertSame(2, Attempt::count());
        Storage::disk('local')->assertExists($submission->evidence_path);
        $this->get(route('retakes.evidence', $submission))->assertOk();
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(1, $subAdmin->notifications()->count());
        $this->get(route('retakes.index', ['assessment_id' => $assessment->id]))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Retakes/Index')->has('students', 0)->has('submissions.data', 1)->has('submissions.data.0.students', 2));
    }

    public static function reviewers(): array
    {
        return [['admin'], ['sub_admin']];
    }

    public function test_request_search_and_status_filter_apply_before_pagination_and_preserve_school_scope(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        $submission = RetakeRequest::sole();
        $submission->update(['reason' => 'Gangguan listrik khusus', 'status' => 'rejected']);
        for ($i = 0; $i < 21; $i++) {
            RetakeRequest::create([
                'school_id' => $operator->school_id, 'assessment_id' => $assessment->id,
                'requested_by' => $operator->id, 'reason' => 'Koneksi terputus', 'status' => 'pending',
            ]);
        }
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]);
        foreach (['listrik khusus', 'SD TOA', '12345678', 'Paket TOA', '#'.$submission->id, $operator->name] as $search) {
            $this->actingAs($admin)->get(route('retakes.index', ['search' => $search, 'status' => 'rejected']))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', $search)->where('filters.status', 'rejected')
                ->where('submissions.total', 1)->where('submissions.data.0.id', $submission->id));
        }
        $this->get(route('retakes.index', ['status' => 'pending']))->assertInertia(fn (Assert $page) => $page
            ->has('submissions.data', 20)->where('submissions.total', 21)
            ->where('submissions.next_page_url', fn ($url) => str_contains($url, 'status=pending') && str_contains($url, 'page=2')));
        $this->get(route('retakes.index', ['search' => 'Tidak ditemukan']))->assertInertia(fn (Assert $page) => $page->where('submissions.total', 0));
        $other = User::factory()->create(['role' => UserRole::Operator, 'school_id' => School::create(['name' => 'SD Lain', 'npsn' => '87654321'])->id, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($other)->get(route('retakes.index', ['search' => 'Paket TOA']))
            ->assertInertia(fn (Assert $page) => $page->where('submissions.total', 0));
    }

    #[DataProvider('reviewers')]
    public function test_approval_archives_originals_and_allows_one_new_attempt(string $role): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $old = Attempt::where('user_id', $students[0]->id)->firstOrFail();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students))->assertSessionHasNoErrors();
        $submission = RetakeRequest::sole();
        $reviewer = User::factory()->create(['role' => $role, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($reviewer)->get(route('retakes.index'))->assertOk();
        $this->patch(route('retakes.review', $submission), ['status' => 'approved'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertSame($reviewer->id, $submission->fresh()->reviewed_by);
        $this->assertSame(0, Attempt::count());
        $this->assertDatabaseHas('attempts', ['id' => $old->id, 'archive_slot' => $old->id, 'score' => 75]);
        $this->assertSame(2, Attempt::withoutGlobalScope('current')->count());
        $this->actingAs($students[0])->get(route('attempts.show', $old->public_id))->assertNotFound();
        $this->post(route('attempts.start', $assessment))->assertRedirect();
        $new = Attempt::sole();
        $this->assertNotSame($old->public_id, $new->public_id);
        $this->post(route('attempts.start', $assessment))->assertRedirect(route('attempts.show', $new->public_id));
        $this->assertSame(1, Attempt::count());
        $this->actingAs($reviewer)->patch(route('retakes.review', $submission), ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->assertNotNull(Attempt::find($new->id));
        $this->assertTrue($operator->notifications()->exists());
    }

    public function test_rejection_requires_a_note_and_keeps_attempts_and_allows_resubmission(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        $submission = RetakeRequest::sole();
        $reviewer = User::factory()->create(['role' => UserRole::SubAdmin, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($reviewer)->patch(route('retakes.review', $submission), ['status' => 'rejected'])->assertSessionHasErrors('review_note');
        $this->patch(route('retakes.review', $submission), ['status' => 'rejected', 'review_note' => 'Kendala belum menjelaskan kebutuhan mengulang.'])->assertSessionHasNoErrors();
        $this->assertSame(2, Attempt::count());
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students))->assertSessionHasNoErrors();
        $this->assertSame(2, RetakeRequest::count());
    }

    public function test_validation_rejects_blank_reason_wrong_package_foreign_students_and_duplicates(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $payload = $this->payload($assessment, $students);
        $this->actingAs($operator)->post(route('retakes.store'), [...$payload, 'reason' => '  '])->assertSessionHasErrors('reason');
        $this->post(route('retakes.store'), [...$payload, 'student_ids' => []])->assertSessionHasErrors('student_ids');
        $this->post(route('retakes.store'), [...$payload, 'student_ids' => [$students[0]->id, $students[0]->id]])->assertSessionHasErrors('student_ids.0');
        $other = School::create(['name' => 'SD Lain', 'npsn' => '87654321']);
        $students[1]->update(['school_id' => $other->id]);
        $this->post(route('retakes.store'), $payload)->assertSessionHasErrors('student_ids');
        $students[1]->update(['school_id' => $operator->school_id]);
        $assessment->update(['status' => 'draft']);
        $this->post(route('retakes.store'), $payload)->assertSessionHasErrors('assessment_id');
        $assessment->update(['status' => 'published']);
        $this->post(route('retakes.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('retakes.store'), $payload)->assertSessionHasErrors('student_ids');
        $this->assertSame(1, RetakeRequest::count());
    }

    public function test_only_owner_school_and_reviewers_can_read_requests_and_evidence(): void
    {
        Storage::fake('local');
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), [...$this->payload($assessment, $students), 'evidence' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')]);
        $submission = RetakeRequest::sole();
        $other = User::factory()->create(['role' => UserRole::Operator, 'school_id' => School::create(['name' => 'SD Lain', 'npsn' => '87654321'])->id, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($other)->get(route('retakes.index', ['assessment_id' => $assessment->id]))->assertInertia(fn (Assert $page) => $page->has('submissions.data', 0)->has('students', 0));
        $this->get(route('retakes.evidence', $submission))->assertForbidden();
        $this->patch(route('retakes.review', $submission), ['status' => 'approved'])->assertForbidden();
        $this->actingAs($operator)->patch(route('retakes.review', $submission), ['status' => 'approved'])->assertForbidden();
        $this->actingAs($students[0])->get(route('retakes.index'))->assertForbidden();
        $this->post(route('retakes.store'), $this->payload($assessment, $students))->assertForbidden();
        $teacher = User::factory()->create(['role' => UserRole::Teacher, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($teacher)->get(route('retakes.index'))->assertForbidden();
    }

    public function test_changed_attempt_blocks_entire_approval(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        Attempt::where('user_id', $students[1]->id)->delete();
        $reviewer = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($reviewer)->patch(route('retakes.review', RetakeRequest::sole()), ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->assertSame('pending', RetakeRequest::sole()->status);
        $this->assertSame(1, Attempt::count());
    }

    public function test_archive_preserves_answers_and_blocks_pending_grading(): void
    {
        $this->seed();
        [$operator, $assessment, $students] = $this->scenario();
        $attempt = Attempt::where('user_id', $students[0]->id)->firstOrFail();
        $question = Question::firstOrFail();
        $attempt->answers()->create(['question_id' => $question->id, 'response' => ['text' => 'Jawaban sebelum kendala']]);
        $attempt->update(['status' => 'processing']);
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        $reviewer = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($reviewer)->patch(route('retakes.review', RetakeRequest::sole()), ['status' => 'approved'])->assertSessionHasNoErrors();
        app()->call([new GradeAttempt($attempt->id), 'handle']);
        $this->assertDatabaseHas('attempt_answers', ['attempt_id' => $attempt->id, 'question_id' => $question->id]);
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id, 'status' => 'processing', 'archive_slot' => $attempt->id]);
        $this->assertSame(2, DB::table('retake_request_students')->count());
        $this->actingAs($operator)->post(route('school.students.actions'), [
            'student_ids' => [$students[0]->id], 'action' => 'delete', 'confirmation' => 'KONFIRMASI',
        ])->assertSessionHasErrors('student_ids');
        $this->assertDatabaseHas('users', ['id' => $students[0]->id, 'deleted_at' => null]);
        $this->actingAs($reviewer)->delete(route('assessments.destroy', $assessment))->assertSessionHasErrors('deletion');
    }

    public function test_approval_does_not_bypass_package_period_or_school_schedule(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        $reviewer = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]);
        $this->actingAs($reviewer)->patch(route('retakes.review', RetakeRequest::sole()), ['status' => 'approved'])->assertSessionHasNoErrors();
        $assessment->update(['ends_at' => now()->subMinute()]);
        $this->actingAs($students[0])->post(route('attempts.start', $assessment))->assertForbidden();
        $assessment->update(['ends_at' => null, 'settings' => ['type' => 'together']]);
        $this->post(route('attempts.start', $assessment))->assertForbidden();
        $this->assertSame(0, Attempt::count());
    }

    public function test_deleted_attempt_in_pending_request_does_not_hide_other_students(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), [...$this->payload($assessment, $students), 'student_ids' => [$students[0]->id]]);
        Attempt::where('user_id', $students[0]->id)->delete();
        $this->get(route('retakes.index', ['assessment_id' => $assessment->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('students', 1)->where('students.0.id', $students[1]->id));
    }

    public function test_migration_preserves_existing_attempts(): void
    {
        [, , $students] = $this->scenario();
        $migration = require database_path('migrations/2026_12_06_000100_create_retake_requests.php');
        $migration->down();
        $this->assertSame(2, DB::table('attempts')->count());
        $migration->up();
        $this->assertSame(2, Attempt::count());
        $this->assertDatabaseHas('attempts', ['user_id' => $students[0]->id, 'archive_slot' => 0, 'score' => 75]);
    }

    public function test_account_self_deletion_preserves_retake_request_history(): void
    {
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), $this->payload($assessment, $students));
        foreach ([$operator, $students[0]] as $user) {
            $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasErrors('password');
            $this->assertDatabaseHas('users', ['id' => $user->id, 'deleted_at' => null]);
        }
        $this->assertSame(2, RetakeRequest::sole()->students()->count());
    }

    public function test_invalid_evidence_is_rejected(): void
    {
        Storage::fake('local');
        [$operator, $assessment, $students] = $this->scenario();
        $this->actingAs($operator)->post(route('retakes.store'), [...$this->payload($assessment, $students), 'evidence' => UploadedFile::fake()->create('script.exe', 10)])->assertSessionHasErrors('evidence');
        $this->post(route('retakes.store'), [...$this->payload($assessment, $students), 'evidence' => UploadedFile::fake()->create('besar.pdf', 10241, 'application/pdf')])->assertSessionHasErrors('evidence');
        $this->assertSame(0, RetakeRequest::count());
    }
}
