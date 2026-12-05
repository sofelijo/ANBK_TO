<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\ScheduleQuotaRequest;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AssessmentScheduleCapacityService;
use App\Services\AuditLogger;
use App\Services\NotificationAudience;
use App\Services\SchoolAssessmentQuotaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ScheduleQuotaRequestController extends Controller
{
    public function index(Request $request, SchoolAssessmentQuotaService $quotaService): Response
    {
        $isAdmin = $request->user()->canReadAdminData();
        $school = $isAdmin ? null : $request->user()->school;
        $assessments = Assessment::query()
            ->where('status', AssessmentStatus::Published)
            ->where('settings->type', Assessment::TYPE_TOGETHER)
            ->orderBy('title')->get(['id', 'title', 'grade_level']);
        $quotaRequests = ScheduleQuotaRequest::query()
            ->when(! $isAdmin, fn ($query) => $query->where('school_id', $school?->id))
            ->with(['school:id,name,npsn', 'assessment:id,title,grade_level', 'requester:id,name', 'reviewer:id,name'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id')->get()
            ->map(fn (ScheduleQuotaRequest $submission): array => [
                'id' => $submission->id, 'assessment' => $submission->assessment, 'school' => $submission->school,
                'requester' => $submission->requester, 'reviewer' => $submission->reviewer,
                'requested_count' => $submission->requested_count, 'approved_count' => $submission->approved_count,
                'status' => $submission->status, 'reason' => $submission->reason, 'review_note' => $submission->review_note,
                'created_at' => $submission->created_at->toISOString(), 'reviewed_at' => $submission->reviewed_at?->toISOString(),
                'evidence_url' => $submission->evidence_path ? route('schedules.quota.evidence', $submission, absolute: false) : null,
                'quota' => $quotaService->summary($submission->school, $submission->assessment),
            ]);

        return Inertia::render('Schedules/QuotaRequests', [
            'assessments' => $assessments,
            'schoolQuotas' => $school ? $assessments->map(fn (Assessment $assessment): array => $quotaService->summary($school, $assessment)) : [],
            'quotaRequests' => $quotaRequests,
            'isAdmin' => $isAdmin,
            'selectedAssessmentId' => $request->integer('assessment_id'),
        ]);
    }

    public function store(Request $request, AssessmentScheduleCapacityService $capacity, NotificationAudience $audience, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::Operator), 403);
        $data = $request->validate([
            'assessment_id' => ['required', 'integer', Rule::exists('assessments', 'id')],
            'requested_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['required', 'string', 'max:5000'],
            'evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
        $assessment = Assessment::findOrFail($data['assessment_id']);
        abort_unless($assessment->status === AssessmentStatus::Published && $assessment->requiresSchoolSchedule(), 422);
        $school = $request->user()->school()->firstOrFail();
        $path = null;
        try {
            $submission = DB::transaction(function () use ($request, $capacity, $school, $data, &$path, $audit) {
                $capacity->lockCapacitySetting();
                if (ScheduleQuotaRequest::where('school_id', $school->id)->where('assessment_id', $data['assessment_id'])->where('status', 'pending')->exists()) {
                    throw ValidationException::withMessages(['assessment_id' => 'Masih ada pengajuan paket ini yang menunggu keputusan admin.']);
                }
                if ($request->hasFile('evidence')) {
                    $path = $request->file('evidence')->store('schedule-quota-evidence', 'local');
                    abort_unless($path, 500, 'Bukti gagal disimpan. Silakan coba lagi.');
                }
                $submission = ScheduleQuotaRequest::create([
                    'assessment_id' => $data['assessment_id'], 'school_id' => $school->id,
                    'requested_by' => $request->user()->id, 'requested_count' => $data['requested_count'],
                    'reason' => $data['reason'], 'evidence_path' => $path,
                ]);
                $audit->log($request, 'schedule_quota.requested', $submission, ['requested_count' => $submission->requested_count]);

                return $submission;
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
        $audience->send(User::query()->whereIn('role', [UserRole::Admin, UserRole::SubAdmin])->where('is_active', true), new ActionNotification(
            'Pengajuan tambahan kuota sesi', "{$school->name} mengajukan tambahan {$submission->requested_count} peserta untuk {$assessment->title}.",
            route('schedules.quota.index', absolute: false), 'info',
        ));

        return back()->with('success', 'Pengajuan tambahan kuota dikirim kepada admin.');
    }

    public function review(Request $request, ScheduleQuotaRequest $quotaRequest, AssessmentScheduleCapacityService $capacity, NotificationAudience $audience, AuditLogger $audit): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::Admin, UserRole::SubAdmin), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'approved_count' => ['required_if:status,approved', 'nullable', 'integer', 'min:1', 'max:100000'],
            'review_note' => ['required', 'string', 'max:5000'],
        ]);
        DB::transaction(function () use ($request, $quotaRequest, $capacity, $data, $audit): void {
            $capacity->lockCapacitySetting();
            $submission = ScheduleQuotaRequest::lockForUpdate()->findOrFail($quotaRequest->id);
            if ($submission->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Pengajuan ini sudah diputuskan. Muat ulang halaman.']);
            }
            $submission->update([
                'status' => $data['status'],
                'approved_count' => $data['status'] === 'approved' ? $data['approved_count'] : 0,
                'review_note' => $data['review_note'] ?? null,
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
            ]);
            $audit->log($request, 'schedule_quota.reviewed', $submission, $data);
        });
        $quotaRequest->refresh()->load('assessment');
        $audience->send(User::query()->where('school_id', $quotaRequest->school_id)->where('role', UserRole::Operator)->where('is_active', true), new ActionNotification(
            'Keputusan tambahan kuota sesi',
            $quotaRequest->status === 'approved'
                ? "Tambahan {$quotaRequest->approved_count} peserta untuk {$quotaRequest->assessment->title} disetujui. Sekolah dapat mengambil sesi tambahan."
                : "Pengajuan tambahan kuota untuk {$quotaRequest->assessment->title} ditolak: {$quotaRequest->review_note}",
            route('schedules.quota.index', absolute: false), 'info',
        ));

        return back()->with('success', 'Keputusan pengajuan kuota disimpan.');
    }

    public function evidence(Request $request, ScheduleQuotaRequest $quotaRequest): StreamedResponse
    {
        abort_unless($request->user()->canReadAdminData()
            || ($request->user()->hasRole(UserRole::Operator) && $request->user()->school_id === $quotaRequest->school_id), 403);
        abort_unless($quotaRequest->evidence_path && Storage::disk('local')->exists($quotaRequest->evidence_path), 404);

        return Storage::disk('local')->download($quotaRequest->evidence_path);
    }
}
