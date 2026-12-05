<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\RetakeRequest;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AuditLogger;
use App\Services\NotificationAudience;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RetakeRequestController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->hasRole(UserRole::Operator, UserRole::Admin, UserRole::SubAdmin), 403);
        $isAdmin = $user->canReadAdminData();
        abort_unless($isAdmin || $user->school_id, 403);
        $assessmentId = $request->integer('assessment_id');
        $search = mb_substr(trim($request->string('search')->toString()), 0, 200);
        $status = in_array($request->input('status'), ['pending', 'approved', 'rejected'], true) ? $request->input('status') : '';
        $pendingAttempts = DB::table('retake_request_students')
            ->join('retake_requests', 'retake_requests.id', '=', 'retake_request_students.retake_request_id')
            ->where('retake_requests.status', 'pending')->whereNotNull('attempt_id')->select('attempt_id');
        $students = ! $isAdmin && $assessmentId ? Attempt::query()
            ->where('assessment_id', $assessmentId)
            ->whereHas('student', fn ($query) => $query->where('school_id', $user->school_id)->where('role', UserRole::Student)->whereNull('deleted_at'))
            ->whereNotIn('id', $pendingAttempts)
            ->with('student:id,name,student_identifier,grade_level')->get()
            ->map(fn (Attempt $attempt) => [
                'id' => $attempt->user_id, 'name' => $attempt->student->name,
                'student_identifier' => $attempt->student->student_identifier, 'status' => $attempt->status->value,
            ])->sortBy('name')->values() : [];

        return Inertia::render('Retakes/Index', [
            'isAdmin' => $isAdmin,
            'selectedAssessmentId' => $assessmentId,
            'filters' => ['search' => $search, 'status' => $status],
            'assessments' => Assessment::query()->where('status', AssessmentStatus::Published)
                ->when(! $isAdmin, fn ($query) => $query->whereHas('attempts.student', fn ($students) => $students
                    ->where('school_id', $user->school_id)->where('role', UserRole::Student)->whereNull('deleted_at')))
                ->orderBy('title')->get(['id', 'title', 'grade_level']),
            'students' => $students,
            'submissions' => RetakeRequest::query()->when(! $isAdmin, fn ($query) => $query->where('school_id', $user->school_id))
                ->when($status, fn ($query) => $query->where('status', $status))
                ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search) {
                    $query->where('reason', 'like', "%{$search}%")
                        ->orWhereHas('school', fn ($school) => $school->where('name', 'like', "%{$search}%")->orWhere('npsn', 'like', "%{$search}%"))
                        ->orWhereHas('assessment', fn ($assessment) => $assessment->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('requester', fn ($requester) => $requester->where('name', 'like', "%{$search}%"));
                    if (ctype_digit(ltrim($search, '#'))) {
                        $query->orWhere('id', ltrim($search, '#'));
                    }
                }))
                ->with(['school:id,name,npsn', 'assessment:id,title', 'requester:id,name', 'reviewer:id,name', 'students:id'])
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id')->paginate(20)->withQueryString()
                ->through(fn (RetakeRequest $submission) => [
                    'id' => $submission->id, 'school' => $submission->school, 'assessment' => $submission->assessment,
                    'requester' => $submission->requester, 'reviewer' => $submission->reviewer,
                    'students' => $submission->students->map(fn (User $student) => [
                        'id' => $student->id, 'name' => $student->pivot->student_name, 'student_identifier' => $student->pivot->student_identifier,
                    ]),
                    'status' => $submission->status, 'reason' => $submission->reason,
                    'review_note' => $submission->review_note, 'created_at' => $submission->created_at->toISOString(),
                    'reviewed_at' => $submission->reviewed_at?->toISOString(),
                    'evidence_url' => $submission->evidence_path ? route('retakes.evidence', $submission, absolute: false) : null,
                ]),
        ]);
    }

    public function store(Request $request, AuditLogger $audit, NotificationAudience $audience): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::Operator) && $request->user()->school_id, 403);
        $data = $request->validate([
            'assessment_id' => ['required', 'integer', Rule::exists('assessments', 'id')->where('status', AssessmentStatus::Published->value)],
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['required', 'integer', 'distinct'],
            'reason' => ['required', 'string', 'max:5000'],
            'evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
        $path = null;
        try {
            $submission = DB::transaction(function () use ($request, $data, $audit, &$path) {
                $school = School::lockForUpdate()->findOrFail($request->user()->school_id);
                $attempts = Attempt::query()->where('assessment_id', $data['assessment_id'])->whereIn('user_id', $data['student_ids'])
                    ->whereHas('student', fn ($query) => $query->where('school_id', $school->id)->where('role', UserRole::Student)->whereNull('deleted_at'))
                    ->with('student')->orderBy('id')->lockForUpdate()->get();
                if ($attempts->count() !== count($data['student_ids'])) {
                    throw ValidationException::withMessages(['student_ids' => 'Pilih siswa sekolah Anda yang sudah memiliki pengerjaan pada paket ini. Muat ulang daftar siswa.']);
                }
                $duplicate = DB::table('retake_request_students')
                    ->join('retake_requests', 'retake_requests.id', '=', 'retake_request_students.retake_request_id')
                    ->where('retake_requests.status', 'pending')->whereIn('attempt_id', $attempts->modelKeys())->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['student_ids' => 'Sebagian siswa masih memiliki pengajuan yang menunggu keputusan.']);
                }
                if ($request->hasFile('evidence')) {
                    $path = $request->file('evidence')->store('retake-evidence', 'local');
                    abort_unless($path, 500, 'Bukti gagal disimpan. Silakan coba lagi.');
                }
                $submission = RetakeRequest::create([
                    'school_id' => $school->id, 'assessment_id' => $data['assessment_id'], 'requested_by' => $request->user()->id,
                    'reason' => $data['reason'], 'evidence_path' => $path,
                ]);
                $submission->students()->attach($attempts->mapWithKeys(fn (Attempt $attempt) => [$attempt->user_id => [
                    'attempt_id' => $attempt->id, 'student_name' => $attempt->student->name, 'student_identifier' => $attempt->student->student_identifier,
                ]])->all());
                $audit->log($request, 'retake.requested', $submission, ['student_ids' => $data['student_ids']]);

                return $submission;
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
        $audience->send(User::whereIn('role', [UserRole::Admin, UserRole::SubAdmin])->where('is_active', true), new ActionNotification(
            'Pengajuan try out ulang', "{$submission->school->name} mengajukan try out ulang untuk ".count($data['student_ids']).' siswa.',
            route('retakes.index', absolute: false), 'info',
        ));

        return to_route('retakes.index', ['assessment_id' => $data['assessment_id']])->with('success', 'Pengajuan try out ulang dikirim kepada admin dan sub admin.');
    }

    public function review(Request $request, RetakeRequest $retakeRequest, AuditLogger $audit, NotificationAudience $audience): RedirectResponse
    {
        abort_unless($request->user()->canReadAdminData(), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['required_if:status,rejected', 'nullable', 'string', 'max:5000'],
        ]);
        DB::transaction(function () use ($request, $retakeRequest, $data, $audit) {
            School::lockForUpdate()->findOrFail($retakeRequest->school_id);
            $submission = RetakeRequest::lockForUpdate()->findOrFail($retakeRequest->id);
            if ($submission->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Pengajuan sudah diputuskan. Muat ulang halaman.']);
            }
            if ($data['status'] === 'approved') {
                $ids = $submission->students()->pluck('retake_request_students.attempt_id');
                $attempts = Attempt::whereIn('id', $ids)->where('assessment_id', $submission->assessment_id)
                    ->whereHas('student', fn ($query) => $query->where('school_id', $submission->school_id)->where('role', UserRole::Student)->whereNull('deleted_at'))
                    ->orderBy('id')->lockForUpdate()->get();
                if ($attempts->count() !== $ids->count() || $ids->isEmpty()) {
                    throw ValidationException::withMessages(['status' => 'Data pengerjaan atau siswa sudah berubah. Tolak pengajuan ini dan minta operator mengajukan kembali.']);
                }
                foreach ($attempts as $attempt) {
                    $attempt->update(['archive_slot' => $attempt->id, 'archived_at' => now()]);
                }
            }
            $submission->update([
                'status' => $data['status'], 'review_note' => $data['review_note'] ?? null,
                'reviewed_by' => $request->user()->id, 'reviewed_at' => now(),
            ]);
            $audit->log($request, 'retake.reviewed', $submission, $data);
        });
        $audience->send(User::where('school_id', $retakeRequest->school_id)->where('role', UserRole::Operator)->where('is_active', true), new ActionNotification(
            'Keputusan try out ulang',
            'Pengajuan try out ulang untuk '.$retakeRequest->assessment->title.($data['status'] === 'approved'
                ? ' disetujui. Siswa dapat mulai lagi sesuai periode paket dan jadwal sekolah.' : ' ditolak: '.$data['review_note']),
            route('retakes.index', absolute: false), 'info',
        ));

        return back()->with('success', 'Keputusan pengajuan try out ulang disimpan.');
    }

    public function evidence(Request $request, RetakeRequest $retakeRequest): StreamedResponse
    {
        abort_unless($request->user()->canReadAdminData() || ($request->user()->hasRole(UserRole::Operator)
            && $request->user()->school_id === $retakeRequest->school_id), 403);
        abort_unless($retakeRequest->evidence_path && Storage::disk('local')->exists($retakeRequest->evidence_path), 404);

        return Storage::disk('local')->download($retakeRequest->evidence_path);
    }
}
