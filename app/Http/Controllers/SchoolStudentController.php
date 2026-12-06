<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\AssessmentSchedule;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AuditLogger;
use App\Services\SchoolStudentImport;
use App\Services\SchoolStudentProvisioner;
use App\Services\StudentPresenceSnapshots;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SchoolStudentController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'grade' => ['nullable', 'integer', Rule::in([6, 9, 12])],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'pending'])],
            'school_id' => ['nullable', 'integer', Rule::exists('schools', 'id')],
            'activity' => ['nullable', Rule::in(['online', 'offline', 'working'])],
            'login_access' => ['nullable', Rule::in(['free', 'restricted'])],
            'schedule_date' => ['nullable', 'date_format:Y-m-d'],
            'session_number' => ['nullable', 'integer', Rule::in([1, 2, 3, 4])],
            'login_history' => ['nullable', Rule::in(['logged_in', 'never'])],
            'exam_progress' => ['nullable', Rule::in(['never', 'in_progress', 'processing', 'submitted'])],
        ]);
        $isAdmin = $request->user()->canReadAdminData();
        $school = $isAdmin
            ? ($request->integer('school_id') ? School::query()->findOrFail($request->integer('school_id')) : null)
            : $request->user()->school()->firstOrFail();
        $baseQuery = User::query()
            ->when($school, fn ($query) => $query->where('school_id', $school->id))
            ->where('role', UserRole::Student);

        $filteredQuery = (clone $baseQuery)
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(fn ($student) => $student
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('student_identifier', "%{$search}%"));
            })
            ->when($filters['grade'] ?? null, fn ($query, int $grade) => $query->where('grade_level', $grade))
            ->when($filters['status'] ?? null, function ($query, string $status): void {
                match ($status) {
                    'pending' => $query->where('is_active', false)->whereNull('approved_at'),
                    'active' => $query->where('is_active', true),
                    'inactive' => $query->where('is_active', false)->whereNotNull('approved_at'),
                    default => null,
                };
            });

        $filteredQuery
            ->when($filters['login_access'] ?? null, fn ($query, string $access) => $query
                ->where('student_login_restricted', $access === 'restricted'))
            ->when(($filters['schedule_date'] ?? null) || ($filters['session_number'] ?? null), fn ($query) => $query
                ->where('student_login_restricted', true)
                ->whereHas('loginSchedule', fn ($schedule) => $schedule
                    ->when($filters['schedule_date'] ?? null, fn ($schedule, string $date) => $schedule->whereDate('scheduled_date', $date))
                    ->when($filters['session_number'] ?? null, fn ($schedule, int $session) => $schedule->where('session_number', $session))))
            ->when($filters['login_history'] ?? null, fn ($query, string $history) => $history === 'never'
                ? $query->whereNull('last_login_at') : $query->whereNotNull('last_login_at'))
            ->when($filters['exam_progress'] ?? null, fn ($query, string $progress) => $progress === 'never'
                ? $query->whereDoesntHave('attempts')
                : $query->whereHas('attempts', fn ($attempt) => $attempt->where('status', AttemptStatus::from($progress))));
        if ($activity = $filters['activity'] ?? null) {
            $filteredQuery->whereIntegerInRaw('users.id', app(StudentPresenceSnapshots::class)->matchingIds($filteredQuery, $activity));
        }

        $students = (clone $filteredQuery)
            ->withCount([
                'attempts',
                'attempts as completed_attempts_count' => fn ($query) => $query->where('status', 'submitted'),
            ])
            ->with(['school:id,name,npsn', 'loginSchedule.assessment:id,title,grade_level'])
            ->orderBy('grade_level')
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();
        $presenceByStudent = app(StudentPresenceSnapshots::class)->many($students->getCollection());
        $students->through(function (User $student) use ($presenceByStudent): array {
            return [
                ...$presenceByStudent[$student->id],
                'id' => $student->id,
                'name' => $student->name,
                'nisn' => $student->student_identifier,
                'parent_email' => $student->parent_email,
                'grade_level' => $student->grade_level,
                'is_active' => $student->is_active,
                'approved_at' => $student->approved_at,
                'attempts_count' => $student->attempts_count,
                'completed_attempts_count' => $student->completed_attempts_count,
                'last_login_at' => $student->last_login_at,
                'student_login_restricted' => $student->student_login_restricted,
                'student_login_schedule_id' => $student->student_login_schedule_id,
                'login_schedule_label' => $student->loginSchedule ? $this->loginScheduleLabel($student->loginSchedule) : null,
                'registered_at' => $student->created_at,
                'school' => $student->school?->only(['id', 'name', 'npsn']),
            ];
        });

        return Inertia::render('Schools/Students/Index', [
            'school' => $school ? [...$school->only(['id', 'name', 'npsn']), 'grade_level' => $school->studentGradeLevel()] : null,
            'schools' => $isAdmin ? School::query()->orderBy('name')->get(['id', 'name', 'npsn', 'settings'])
                ->map(fn (School $item): array => [...$item->only(['id', 'name', 'npsn']), 'grade_level' => $item->studentGradeLevel()]) : [],
            'canChooseSchool' => $isAdmin,
            'canManageLoginAccess' => $request->user()->hasRole(UserRole::Admin, UserRole::Operator),
            'loginSchedules' => AssessmentSchedule::query()
                ->whereIn('school_npsn', collect($students->items())->pluck('school.npsn')->filter()->unique())
                ->where('ends_at', '>', now())
                ->whereHas('assessment', fn ($query) => $query->where('status', AssessmentStatus::Published))
                ->with('assessment:id,title,grade_level')->orderBy('starts_at')->get()
                ->map(fn (AssessmentSchedule $schedule): array => [
                    'id' => $schedule->id, 'school_npsn' => $schedule->school_npsn,
                    'grade_level' => $schedule->assessment->grade_level, 'label' => $this->loginScheduleLabel($schedule),
                ]),
            'students' => $students,
            'selectionStudents' => Inertia::optional(fn () => (clone $filteredQuery)
                ->select(['id', 'name', 'student_identifier', 'parent_email'])
                ->withCount('attempts')->orderBy('grade_level')->orderBy('name')->get()
                ->map(fn (User $student): array => [
                    'id' => $student->id, 'name' => $student->name,
                    'nisn' => $student->student_identifier, 'parent_email' => $student->parent_email,
                    'attempts_count' => $student->attempts_count,
                ])),
            'filters' => $filters,
            'summary' => [
                'total' => (clone $baseQuery)->count(),
                'active' => (clone $baseQuery)->where('is_active', true)->count(),
                'pending' => (clone $baseQuery)->where('is_active', false)->whereNull('approved_at')->count(),
                'inactive' => (clone $baseQuery)->where('is_active', false)->whereNotNull('approved_at')->count(),
            ],
            'importResult' => $request->session()->get('student_import_result'),
            'studentTemplateUrl' => route('school.students.template', [
                'v' => substr(hash_file('sha256', resource_path('templates/template-siswa-toa.xlsx')), 0, 12),
            ]),
        ]);
    }

    public function store(Request $request, SchoolStudentProvisioner $provisioner, AuditLogger $auditLogger): RedirectResponse
    {
        $school = $this->targetSchool($request);
        $student = $provisioner->create($school, $request->user(), $request->only(['name', 'nisn', 'password', 'parent_email']));
        $auditLogger->log($request, 'student.created_by_operator', $student, ['school_id' => $school->id]);

        return $this->studentList($request, $school)->with('success', 'Akun siswa berhasil dibuat dan langsung aktif. Siswa dapat login menggunakan NPSN, NISN, dan password dari operator.');
    }

    private function loginScheduleLabel(AssessmentSchedule $schedule): string
    {
        $start = $schedule->starts_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i');
        $end = $schedule->ends_at->copy()->setTimezone('Asia/Jakarta')->format('H:i');

        return "{$schedule->assessment?->title} · Sesi {$schedule->session_number} · {$start}–{$end} WIB";
    }

    public function presence(Request $request, User $student): JsonResponse
    {
        abort_unless($student->role === UserRole::Student
            && ($request->user()->hasRole(UserRole::Admin)
                || ($request->user()->school_id && $student->school_id === $request->user()->school_id)), 404);
        $snapshot = app(StudentPresenceSnapshots::class)->many(new Collection([$student]));

        return response()->json($snapshot[$student->id])->header('Cache-Control', 'private, no-store');
    }

    public function updateLoginAccess(Request $request, User $student, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless($student->role === UserRole::Student
            && ($request->user()->hasRole(UserRole::Admin)
                || ($request->user()->school_id && $student->school_id === $request->user()->school_id)), 404);
        $data = $request->validate([
            'restricted' => ['required', 'boolean'],
            'schedule_id' => ['nullable', 'required_if:restricted,true,1', 'integer'],
        ]);
        DB::transaction(function () use ($request, $student, $data, $auditLogger): void {
            $schedule = null;
            if ($data['restricted']) {
                $schedule = AssessmentSchedule::query()->whereKey($data['schedule_id'])
                    ->where('school_npsn', $student->school?->npsn)->whereNotNull('school_npsn')
                    ->where('ends_at', '>', now())
                    ->whereHas('assessment', fn ($query) => $query->where('status', AssessmentStatus::Published)
                        ->where('grade_level', $student->grade_level))
                    ->lockForUpdate()->first();
                if (! $schedule) {
                    throw ValidationException::withMessages(['schedule_id' => 'Pilih sesi sekolah siswa yang masih tersedia dan sesuai kelasnya.']);
                }
            }
            $before = $student->only(['student_login_restricted', 'student_login_schedule_id']);
            $student->update(['student_login_restricted' => (bool) $data['restricted'], 'student_login_schedule_id' => $schedule?->id]);
            $auditLogger->log($request, 'student.login_access.updated', $student, [
                'before' => $before, 'after' => $student->only(['student_login_restricted', 'student_login_schedule_id']),
            ]);
        });

        return back()->with('success', 'Akses login siswa berhasil diperbarui.');
    }

    public function template(): BinaryFileResponse
    {
        return response()->download(resource_path('templates/template-siswa-toa.xlsx'), 'template-siswa-toa.xlsx', [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function import(Request $request, SchoolStudentImport $importer, AuditLogger $auditLogger): RedirectResponse
    {
        $school = $this->targetSchool($request);
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120']]);
        $result = $importer->import($request->file('file'), $school, $request->user());
        $auditLogger->log($request, 'students.imported', metadata: ['school_id' => $school->id, 'imported' => $result['imported'], 'failed' => count($result['errors'])]);

        return $this->studentList($request, $school)
            ->with('success', "{$result['imported']} akun siswa berhasil dibuat; ".count($result['errors']).' baris tidak diimpor.')
            ->with('student_import_result', $result);
    }

    private function targetSchool(Request $request): School
    {
        if (! $request->user()->hasRole(UserRole::Admin)) {
            return $request->user()->school()->firstOrFail();
        }
        $data = $request->validate(['school_id' => ['required', 'integer', Rule::exists('schools', 'id')]]);

        return School::query()->findOrFail($data['school_id']);
    }

    private function studentList(Request $request, School $school): RedirectResponse
    {
        return to_route('school.students.index', $request->user()->hasRole(UserRole::Admin) ? ['school_id' => $school->id] : []);
    }

    public function approve(Request $request, User $student, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless(
            $student->role === UserRole::Student
            && ($request->user()->hasRole(UserRole::Admin) || $student->school_id === $request->user()->school_id),
            404,
        );

        if ($student->is_active || $student->approved_at !== null) {
            throw ValidationException::withMessages([
                'student' => 'Akun murid ini tidak sedang menunggu persetujuan.',
            ]);
        }

        $student->update([
            'is_active' => true,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'email_verified_at' => $student->email_verified_at ?? now(),
        ]);
        $auditLogger->log($request, 'student.approved', $student, ['role' => $student->role->value]);
        $student->notify(new ActionNotification(
            'Akun siswa disetujui',
            'Akun TOA Anda telah disetujui. Anda sekarang dapat mengikuti try out yang tersedia.',
            route('dashboard', absolute: false),
            'success',
        ));

        return back()->with('success', 'Akun murid disetujui dan sekarang dapat login.');
    }
}
