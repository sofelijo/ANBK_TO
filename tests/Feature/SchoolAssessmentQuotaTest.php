<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\ScheduleQuotaRequest;
use App\Models\School;
use App\Models\User;
use App\Services\SchoolAssessmentQuotaService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolAssessmentQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-08-10 05:00'));
        $school = School::create(['name' => 'Sekolah Kuota', 'npsn' => '22222222']);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator, 'is_active' => true]);
        $admin = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Admin, 'is_active' => true]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'title' => 'Simulasi Adaptif Kelas 6', 'grade_level' => 6,
            'status' => AssessmentStatus::Published, 'duration_minutes' => 90,
            'settings' => ['type' => Assessment::TYPE_TOGETHER],
        ]);
        User::factory()->count(3)->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => true]);

        return [$operator, $admin, $assessment, $school];
    }

    private function booking(Assessment $assessment, int $count, int $session = 1): array
    {
        return ['assessment_id' => $assessment->id, 'scheduled_date' => '2026-08-11', 'session_number' => $session, 'student_count' => $count];
    }

    private function submit(User $operator, Assessment $assessment, int $count = 2): ScheduleQuotaRequest
    {
        $this->actingAs($operator)->post(route('schedules.quota.store'), [
            'assessment_id' => $assessment->id, 'requested_count' => $count, 'reason' => 'Mati lampu saat ujian.',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return ScheduleQuotaRequest::latest('id')->firstOrFail();
    }

    public function test_total_booking_is_limited_per_package_to_active_students_of_matching_grade(): void
    {
        [$operator, , $assessment, $school] = $this->scenario();
        User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 5, 'is_active' => true]);
        User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => false]);
        User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher, 'grade_level' => 6, 'is_active' => true]);
        $other = School::create(['name' => 'Sekolah Lain', 'npsn' => '33333333']);
        User::factory()->create(['school_id' => $other->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => true]);
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 2))->assertSessionHasNoErrors();
        $this->post(route('schedules.store'), $this->booking($assessment, 2, 2))->assertSessionHasErrors('student_count');
        $this->post(route('schedules.store'), $this->booking($assessment, 1, 2))->assertSessionHasNoErrors();
        $this->assertSame(3, (int) AssessmentSchedule::sum('student_count'));
        $otherPackage = $assessment->replicate();
        $otherPackage->title = 'Paket Kedua';
        $otherPackage->save();
        $this->post(route('schedules.store'), $this->booking($otherPackage, 3, 3))->assertSessionHasNoErrors();
        $this->assertSame(3, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['active_students']);
    }

    public function test_zero_students_prevents_booking_and_exposes_zero_quota_and_student_route(): void
    {
        [$operator, , $assessment] = $this->scenario();
        User::where('role', UserRole::Student)->update(['is_active' => false]);
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 1))->assertSessionHasErrors('student_count');
        $this->get(route('schedules.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('schoolQuotas.0.active_students', 0)->where('schoolQuotas.0.remaining', 0));
        $this->get(route('school.students.index'))->assertOk();
        $this->assertDatabaseCount('assessment_schedules', 0);
    }

    public function test_past_sessions_keep_consuming_quota_and_existing_bookings_are_preserved(): void
    {
        [$operator, , $assessment, $school] = $this->scenario();
        AssessmentSchedule::create([
            ...$this->booking($assessment, 5), 'school_npsn' => $school->npsn, 'scheduled_date' => '2026-08-07',
            'starts_at' => '2026-08-07 06:30', 'ends_at' => '2026-08-07 09:00', 'created_by' => $operator->id,
        ]);
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 1))->assertSessionHasErrors('student_count');
        $this->assertSame(5, AssessmentSchedule::sole()->student_count);
    }

    public function test_request_requires_reason_and_positive_count_and_prevents_duplicate_pending_requests(): void
    {
        [$operator, , $assessment] = $this->scenario();
        $this->actingAs($operator)->post(route('schedules.quota.store'), ['assessment_id' => $assessment->id, 'requested_count' => 0])->assertSessionHasErrors(['reason', 'requested_count']);
        $this->submit($operator, $assessment);
        $this->post(route('schedules.quota.store'), ['assessment_id' => $assessment->id, 'requested_count' => 5, 'reason' => 'Listrik padam'])->assertSessionHasErrors('assessment_id');
        $this->assertDatabaseCount('schedule_quota_requests', 1);
    }

    public function test_admin_can_approve_more_than_requested_once_and_operator_can_book_the_added_quota(): void
    {
        [$operator, $admin, $assessment, $school] = $this->scenario();
        $submission = $this->submit($operator, $assessment, 2);
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 4))->assertSessionHasErrors('student_count');
        $this->actingAs($admin)->patch(route('schedules.quota.review', $submission), ['status' => 'approved', 'approved_count' => 5, 'review_note' => 'Tambahan peserta disetujui.'])->assertSessionHasNoErrors();
        $this->assertSame(8, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['limit']);
        $this->patch(route('schedules.quota.review', $submission), ['status' => 'approved', 'approved_count' => 5, 'review_note' => 'Tambahan peserta disetujui.'])->assertSessionHasErrors('status');
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 8))->assertSessionHasNoErrors();
        $this->post(route('schedules.store'), $this->booking($assessment, 1, 2))->assertSessionHasErrors('student_count');
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(1, $operator->notifications()->count());
    }

    public function test_sub_admin_without_school_can_review_requests_and_operator_can_use_approved_quota(): void
    {
        [$operator, , $assessment, $school] = $this->scenario();
        $subAdmin = User::factory()->create(['role' => UserRole::SubAdmin, 'school_id' => null, 'is_active' => true]);
        $submission = $this->submit($operator, $assessment);
        $this->assertSame(1, $subAdmin->notifications()->count());
        $this->actingAs($subAdmin)->get(route('schedules.quota.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isAdmin', true)
                ->where('quotaRequests.0.id', $submission->id)
                ->where('auth.writePaths', fn ($paths) => collect($paths)->contains('schedules/quota-requests/{quotaRequest}')));
        $this->patch(route('schedules.quota.review', $submission), [
            'status' => 'approved', 'approved_count' => 2, 'review_note' => 'Disetujui untuk sesi pengganti.',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('schedule_quota_requests', [
            'id' => $submission->id, 'status' => 'approved', 'approved_count' => 2, 'reviewed_by' => $subAdmin->id,
            'review_note' => 'Disetujui untuk sesi pengganti.',
        ]);
        $this->assertNotNull($submission->fresh()->reviewed_at);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $subAdmin->id, 'action' => 'schedule_quota.reviewed']);
        $this->assertSame(5, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['limit']);
        $this->patch(route('schedules.quota.review', $submission), [
            'status' => 'approved', 'approved_count' => 2, 'review_note' => 'Ulangi persetujuan.',
        ])->assertSessionHasErrors('status');
        $this->assertSame(1, $operator->notifications()->count());
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 5))->assertSessionHasNoErrors();
        $rejected = $this->submit($operator, $assessment);
        $this->actingAs($subAdmin)->patch(route('schedules.quota.review', $rejected), [
            'status' => 'rejected', 'review_note' => 'Kuota tambahan sebelumnya masih cukup.',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('schedule_quota_requests', [
            'id' => $rejected->id, 'status' => 'rejected', 'approved_count' => 0, 'reviewed_by' => $subAdmin->id,
        ]);
        $this->assertSame(5, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['limit']);
        $this->post(route('schedules.quota.store'), [
            'assessment_id' => $assessment->id, 'requested_count' => 2, 'reason' => 'Pengajuan baru.',
        ])->assertForbidden();
        $this->patch(route('schedules.capacity.update'), [])->assertForbidden();
    }

    public function test_admin_and_sub_admin_must_provide_notes_for_both_approval_and_rejection(): void
    {
        [$operator, $admin, $assessment] = $this->scenario();
        $subAdmin = User::factory()->create(['role' => UserRole::SubAdmin, 'school_id' => null, 'is_active' => true]);
        $submission = $this->submit($operator, $assessment);
        foreach ([$admin, $subAdmin] as $reviewer) {
            foreach (['approved', 'rejected'] as $status) {
                foreach ([null, '', '   '] as $note) {
                    $payload = ['status' => $status, 'approved_count' => 2];
                    if ($note !== null) {
                        $payload['review_note'] = $note;
                    }
                    $this->actingAs($reviewer)->patch(route('schedules.quota.review', $submission), $payload)
                        ->assertSessionHasErrors('review_note');
                    $this->assertSame('pending', $submission->fresh()->status);
                }
            }
        }
        $this->assertDatabaseMissing('audit_logs', ['action' => 'schedule_quota.reviewed']);
        $this->assertSame(0, $operator->notifications()->count());
    }

    public function test_smaller_approvals_accumulate_only_on_the_requested_school_and_package(): void
    {
        [$operator, $admin, $assessment, $school] = $this->scenario();
        foreach ([2, 1] as $approved) {
            $submission = $this->submit($operator, $assessment, 10);
            $this->actingAs($admin)->patch(route('schedules.quota.review', $submission), ['status' => 'approved', 'approved_count' => $approved, 'review_note' => 'Tambahan peserta disetujui.'])->assertSessionHasNoErrors();
        }
        $this->assertSame(6, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['limit']);
        $other = School::create(['name' => 'Sekolah Lain', 'npsn' => '33333333']);
        $this->assertSame(0, app(SchoolAssessmentQuotaService::class)->summary($other, $assessment)['additional']);
        $otherAssessment = $assessment->replicate();
        $otherAssessment->save();
        $this->assertSame(0, app(SchoolAssessmentQuotaService::class)->summary($school, $otherAssessment)['additional']);
    }

    public function test_rejection_requires_note_and_grants_no_quota_but_allows_new_request(): void
    {
        [$operator, $admin, $assessment, $school] = $this->scenario();
        $submission = $this->submit($operator, $assessment);
        $this->actingAs($admin)->patch(route('schedules.quota.review', $submission), ['status' => 'rejected'])->assertSessionHasErrors('review_note');
        $this->patch(route('schedules.quota.review', $submission), ['status' => 'approved', 'approved_count' => 0])->assertSessionHasErrors('approved_count');
        $this->patch(route('schedules.quota.review', $submission), ['status' => 'rejected', 'review_note' => 'Jadwal pengganti belum diperlukan.'])->assertSessionHasNoErrors();
        $this->assertSame(3, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['limit']);
        $this->submit($operator, $assessment);
        $this->assertDatabaseCount('schedule_quota_requests', 2);
    }

    public function test_quota_requests_have_a_separate_page_with_school_quota_and_role_access(): void
    {
        [$operator, $admin, $assessment] = $this->scenario();
        $submission = $this->submit($operator, $assessment);
        $this->actingAs($operator)->get(route('schedules.quota.index', ['assessment_id' => $assessment->id]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Schedules/QuotaRequests')
            ->where('isAdmin', false)
            ->where('selectedAssessmentId', $assessment->id)
            ->where('schoolQuotas.0.active_students', 3)
            ->where('quotaRequests.0.id', $submission->id));
        $this->get(route('schedules.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('quotaRequests'));
        $this->actingAs($admin)->get(route('schedules.quota.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Schedules/QuotaRequests')->where('isAdmin', true)
            ->has('schoolQuotas', 0)->has('quotaRequests', 1));
        $student = User::where('role', UserRole::Student)->firstOrFail();
        $this->actingAs($student)->get(route('schedules.quota.index'))->assertForbidden();
    }

    public function test_evidence_is_optional_private_and_accessible_only_to_own_school_and_admin(): void
    {
        Storage::fake('local');
        [$operator, $admin, $assessment] = $this->scenario();
        $this->actingAs($operator)->post(route('schedules.quota.store'), [
            'assessment_id' => $assessment->id, 'requested_count' => 3, 'reason' => 'Mati lampu',
            'evidence' => UploadedFile::fake()->create('bukti.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $submission = ScheduleQuotaRequest::sole();
        Storage::disk('local')->assertExists($submission->evidence_path);
        $this->get(route('schedules.quota.evidence', $submission))->assertOk();
        $this->actingAs($admin)->get(route('schedules.quota.evidence', $submission))->assertOk();
        $otherSchool = School::create(['name' => 'Sekolah Lain', 'npsn' => '33333333']);
        $otherOperator = User::factory()->create(['school_id' => $otherSchool->id, 'role' => UserRole::Operator, 'is_active' => true]);
        $this->actingAs($otherOperator)->get(route('schedules.quota.evidence', $submission))->assertForbidden();
        $this->get(route('schedules.quota.index'))->assertInertia(fn (Assert $page) => $page->component('Schedules/QuotaRequests')->has('quotaRequests', 0));
        $this->actingAs($admin)->get(route('schedules.quota.index'))->assertInertia(fn (Assert $page) => $page->component('Schedules/QuotaRequests')->has('quotaRequests', 1)->missing('quotaRequests.0.evidence_path'));
    }

    public function test_operators_cannot_review_and_admins_and_students_cannot_submit_school_requests(): void
    {
        [$operator, $admin, $assessment] = $this->scenario();
        $submission = $this->submit($operator, $assessment);
        $this->actingAs($operator)->patch(route('schedules.quota.review', $submission), ['status' => 'approved', 'approved_count' => 100])->assertForbidden();
        $payload = ['assessment_id' => $assessment->id, 'requested_count' => 3, 'reason' => 'Mati lampu'];
        $this->actingAs($admin)->post(route('schedules.quota.store'), $payload)->assertForbidden();
        $student = User::where('role', UserRole::Student)->firstOrFail();
        $this->actingAs($student)->post(route('schedules.quota.store'), $payload)->assertForbidden();
        $this->get(route('schedules.quota.evidence', $submission))->assertForbidden();
        $this->assertSame('pending', $submission->fresh()->status);
    }

    public function test_cancelling_future_unused_sessions_restores_quota_but_started_sessions_cannot_be_deleted(): void
    {
        [$operator, , $assessment, $school] = $this->scenario();
        $this->actingAs($operator)->post(route('schedules.store'), $this->booking($assessment, 3))->assertSessionHasNoErrors();
        $schedule = AssessmentSchedule::sole();
        $this->delete(route('schedules.destroy', $schedule))->assertSessionHasNoErrors();
        $this->assertSame(3, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['remaining']);
        $this->post(route('schedules.store'), $this->booking($assessment, 3))->assertSessionHasNoErrors();
        $schedule = AssessmentSchedule::sole();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 06:30'));
        $this->delete(route('schedules.destroy', $schedule))->assertSessionHasErrors('schedule');
        $this->travelTo(CarbonImmutable::parse('2026-08-12 05:00'));
        $this->delete(route('schedules.destroy', $schedule))->assertSessionHasErrors('schedule');
        $this->assertSame(0, app(SchoolAssessmentQuotaService::class)->summary($school, $assessment)['remaining']);
        $this->assertDatabaseCount('assessment_schedules', 1);
    }

    public function test_draft_or_regular_packages_cannot_receive_requests_and_oversized_evidence_is_rejected(): void
    {
        [$operator, , $assessment] = $this->scenario();
        $payload = ['assessment_id' => $assessment->id, 'requested_count' => 2, 'reason' => 'Mati lampu'];
        $this->actingAs($operator)->post(route('schedules.quota.store'), $payload + [
            'evidence' => UploadedFile::fake()->create('bukti.pdf', 10241, 'application/pdf'),
        ])->assertSessionHasErrors('evidence');
        $assessment->update(['status' => AssessmentStatus::Draft]);
        $this->post(route('schedules.quota.store'), $payload)->assertUnprocessable();
        $assessment->update(['status' => AssessmentStatus::Published, 'settings' => ['type' => Assessment::TYPE_REGULAR]]);
        $this->post(route('schedules.quota.store'), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('schedule_quota_requests', 0);
    }

    public function test_spoofed_school_cannot_receive_another_schools_extra_quota_and_unsupported_files_are_rejected(): void
    {
        [$operator, , $assessment] = $this->scenario();
        $this->actingAs($operator)->post(route('schedules.quota.store'), [
            'assessment_id' => $assessment->id, 'requested_count' => 2, 'reason' => 'Mati lampu',
            'school_id' => 99999, 'evidence' => UploadedFile::fake()->create('bukti.exe', 1, 'application/x-msdownload'),
        ])->assertSessionHasErrors('evidence');
        $this->post(route('schedules.quota.store'), [
            'assessment_id' => $assessment->id, 'requested_count' => 2, 'reason' => 'Mati lampu',
            'school_id' => 99999, 'status' => 'approved', 'approved_count' => 99999,
        ])->assertSessionHasNoErrors();
        $this->assertSame($operator->school_id, ScheduleQuotaRequest::sole()->school_id);
        $this->assertSame('pending', ScheduleQuotaRequest::sole()->status);
        $this->assertSame(0, ScheduleQuotaRequest::sole()->approved_count);
    }
}
