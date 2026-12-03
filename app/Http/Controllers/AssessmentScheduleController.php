<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\ApplicationSetting;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\School;
use App\Models\User;
use App\Notifications\ActionNotification;
use App\Services\AssessmentScheduleCapacityService;
use App\Services\AssessmentSpecialDayService;
use App\Services\AuditLogger;
use App\Services\NotificationAudience;
use App\Services\SchoolAssessmentQuotaService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssessmentScheduleController extends Controller
{
    public function index(Request $request, AssessmentScheduleCapacityService $capacityService, SchoolAssessmentQuotaService $quotaService): Response
    {
        $isAdmin = $request->user()->hasRole(UserRole::Admin);
        $schoolNpsn = $isAdmin ? '' : (string) $request->user()->school()->value('npsn');
        $schedules = AssessmentSchedule::query()
            ->when(! $isAdmin, fn ($query) => $query->where('school_npsn', $schoolNpsn))
            ->with([
                'assessment:id,title,grade_level',
                'creator:id,name',
                'participants:id,name,student_identifier',
            ])
            ->orderBy('starts_at')
            ->get();
        $slotSchedules = $schedules->isEmpty()
            ? collect()
            : AssessmentSchedule::query()
                ->where(function ($query) use ($schedules): void {
                    foreach ($schedules as $schedule) {
                        $query->orWhere(fn ($slotQuery) => $slotQuery
                            ->whereDate('scheduled_date', $schedule->scheduled_date)
                            ->where('session_number', $schedule->session_number));
                    }
                })
                ->get(['school_npsn', 'scheduled_date', 'session_number', 'student_count']);
        $slotUsage = $slotSchedules
            ->groupBy(fn (AssessmentSchedule $schedule): string => $schedule->scheduled_date->format('Y-m-d').'-'.$schedule->session_number)
            ->map(fn ($group): int => (int) $group->sum('student_count'));
        $studentCapacity = $capacityService->capacity();
        $sessionDurationMinutes = $capacityService->durationMinutes();
        $break = $capacityService->breakConfiguration();
        $availabilityThresholds = $capacityService->availabilityThresholds();
        $slots = $capacityService->slots($sessionDurationMinutes);
        $sessionUsage = AssessmentSchedule::query()
            ->whereDate('scheduled_date', '>=', today())
            ->selectRaw('scheduled_date, session_number, SUM(student_count) as reserved_students')
            ->groupBy('scheduled_date', 'session_number')
            ->orderBy('scheduled_date')
            ->orderBy('session_number')
            ->get()
            ->groupBy(fn (AssessmentSchedule $schedule): string => $schedule->scheduled_date->format('Y-m-d'))
            ->map(fn ($group) => $group->mapWithKeys(fn (AssessmentSchedule $schedule): array => [
                $schedule->session_number => (int) $schedule->reserved_students,
            ]));
        $defaultStudentCount = (int) $request->session()->get(
            'schedule_student_count',
            AssessmentSchedule::query()
                ->where('created_by', $request->user()->id)
                ->latest('id')
                ->value('student_count') ?? 1,
        );

        $schedules->each(function (AssessmentSchedule $schedule) use ($slotUsage, $studentCapacity): void {
            $key = $schedule->scheduled_date->format('Y-m-d').'-'.$schedule->session_number;
            $schedule->setAttribute('session_student_count', (int) $slotUsage->get($key, 0));
            $schedule->setAttribute('session_student_remaining', max(0, $studentCapacity - (int) $slotUsage->get($key, 0)));
        });
        $scheduleSummaries = $schedules
            ->groupBy(fn (AssessmentSchedule $schedule): string => $schedule->assessment_id.'-'.$schedule->school_npsn)
            ->map(fn ($group): array => [
                'assessment_id' => $group->first()->assessment_id,
                'assessment_title' => $group->first()->assessment->title,
                'school_npsn' => $group->first()->school_npsn,
                'session_count' => $group->count(),
                'student_count' => (int) $group->sum('student_count'),
            ])
            ->values();

        $school = $isAdmin ? null : $request->user()->school;
        $quotaAssessments = Assessment::query()->where('status', AssessmentStatus::Published)
            ->where('settings->type', Assessment::TYPE_TOGETHER)->get();

        return Inertia::render('Schedules/Index', [
            'schoolQuotas' => $school ? $quotaAssessments->map(fn (Assessment $assessment): array => $quotaService->summary($school, $assessment)) : [],
            'assessments' => Assessment::query()
                ->where('status', AssessmentStatus::Published)
                ->where('settings->type', Assessment::TYPE_TOGETHER)
                ->orderBy('title')
                ->get(['id', 'title', 'grade_level', 'starts_at', 'ends_at', 'settings'])
                ->map(fn (Assessment $assessment): array => [
                    'id' => $assessment->id,
                    'title' => $assessment->title,
                    'grade_level' => $assessment->grade_level,
                    'starts_at' => $assessment->starts_at?->toISOString(),
                    'ends_at' => $assessment->ends_at?->toISOString(),
                    'allowed_schedule_dates' => data_get($assessment->settings, 'allowed_schedule_dates', []),
                ]),
            'schedules' => $schedules,
            'specialDays' => app(AssessmentSpecialDayService::class)->days(),
            'scheduleSummaries' => $scheduleSummaries,
            'sessionUsage' => $sessionUsage,
            'defaultStudentCount' => max(1, $defaultStudentCount),
            'schoolNpsn' => $schoolNpsn,
            'canChooseNpsn' => $isAdmin,
            'schools' => $isAdmin
                ? School::query()
                    ->whereNotNull('npsn')
                    ->orderBy('name')
                    ->get(['name', 'npsn'])
                : [],
            'slots' => collect($slots)->map(fn (array $slot, int $number): array => [
                'number' => $number,
                'label' => "{$slot['start']}–{$slot['end']}",
            ])->values(),
            'holidays' => config('assessment_calendar.holidays', []),
            'calendarYears' => config('assessment_calendar.years', []),
            'fridayExcludedSessions' => AssessmentScheduleCapacityService::FRIDAY_EXCLUDED_SESSIONS,
            'capacity' => [
                'studentsPerSession' => $studentCapacity,
                'sessionDurationMinutes' => $sessionDurationMinutes,
                'sessionCount' => count($slots),
                'breakMinutes' => $break['minutes'],
                'breakAfterSession' => $break['after'],
                'daily' => $studentCapacity * count($slots),
                'weekly' => $studentCapacity * (count($slots) * 5 - count(array_intersect(array_keys($slots), AssessmentScheduleCapacityService::FRIDAY_EXCLUDED_SESSIONS))),
                'greenThreshold' => $availabilityThresholds['green'],
                'yellowThreshold' => $availabilityThresholds['yellow'],
            ],
        ]);
    }

    public function store(Request $request, AssessmentScheduleCapacityService $capacityService, SchoolAssessmentQuotaService $quotaService): RedirectResponse
    {
        $slots = $capacityService->slots();

        if (! $request->user()->hasRole(UserRole::Admin)) {
            $request->merge([
                'school_npsn' => (string) $request->user()->school()->value('npsn'),
            ]);
        }

        $data = $request->validate([
            'assessment_id' => [
                'required',
                'integer',
                Rule::exists('assessments', 'id')->where(fn ($query) => $query->where('status', AssessmentStatus::Published->value)),
            ],
            'school_npsn' => ['required', 'regex:/^\d{8}$/'],
            'scheduled_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'session_number' => ['required', 'integer', Rule::in(array_keys($slots))],
            'student_count' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'school_npsn.regex' => 'NPSN harus terdiri dari tepat 8 angka.',
            'student_count.min' => 'Jumlah peserta minimal 1 siswa.',
            'student_count.max' => 'Jumlah peserta maksimal 100.000 siswa.',
        ]);

        $date = CarbonImmutable::createFromFormat('Y-m-d', $data['scheduled_date'])->startOfDay();
        $assessment = Assessment::query()->findOrFail($data['assessment_id']);
        if (! $assessment->requiresSchoolSchedule()) {
            throw ValidationException::withMessages([
                'assessment_id' => 'Jadwal sekolah hanya dapat diambil untuk Try Out Bersama.',
            ]);
        }

        if (($reason = $capacityService->unavailableDateReason($data['scheduled_date'])) !== null) {
            throw ValidationException::withMessages([
                'scheduled_date' => $reason,
            ]);
        }

        $slots = $capacityService->slotsForDate($data['scheduled_date']);
        if (! isset($slots[$data['session_number']])) {
            throw ValidationException::withMessages([
                'session_number' => 'Sesi 3 tidak tersedia pada hari Jumat karena digunakan untuk salat Jumat.',
            ]);
        }

        $slot = $slots[$data['session_number']];
        $startsAt = $date->setTimeFromTimeString($slot['start']);
        $endsAt = $date->setTimeFromTimeString($slot['end']);

        if (($reason = $assessment->scheduleUnavailableReason($startsAt, $endsAt)) !== null) {
            throw ValidationException::withMessages(['scheduled_date' => $reason]);
        }

        if ($endsAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'session_number' => 'Sesi yang dipilih sudah berakhir.',
            ]);
        }

        $schedule = DB::transaction(function () use ($capacityService, $quotaService, $assessment, $data, $date, $startsAt, $endsAt, $request): AssessmentSchedule {
            $capacityService->lockCapacitySetting();
            if (($reason = app(AssessmentSpecialDayService::class)->unavailableReason($data['scheduled_date'], $assessment->id)) !== null) {
                throw ValidationException::withMessages(['scheduled_date' => $reason]);
            }
            if (AssessmentSchedule::query()
                ->where('assessment_id', $data['assessment_id'])
                ->whereDate('scheduled_date', $date)
                ->where('session_number', $data['session_number'])
                ->where('school_npsn', $data['school_npsn'])
                ->exists()) {
                throw ValidationException::withMessages([
                    'session_number' => 'Sekolah ini sudah mengambil sesi tersebut untuk paket yang dipilih.',
                ]);
            }
            if ($endsAt->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages(['session_number' => 'Sesi yang dipilih sudah berakhir.']);
            }
            $used = (int) AssessmentSchedule::query()
                ->whereDate('scheduled_date', $date)
                ->where('session_number', $data['session_number'])
                ->lockForUpdate()
                ->get(['student_count'])
                ->sum('student_count');
            $requested = (int) $data['student_count'];
            $capacity = $capacityService->capacity();

            if ($used + $requested > $capacity) {
                throw ValidationException::withMessages([
                    'student_count' => "Kapasitas sesi tidak cukup. Terpakai {$used} siswa dan tersisa ".max(0, $capacity - $used)." dari batas {$capacity} siswa.",
                ]);
            }

            if ($request->user()->hasRole(UserRole::Operator)) {
                $school = School::query()->where('npsn', $data['school_npsn'])->firstOrFail();
                $quota = $quotaService->summary($school, $assessment);
                if ($requested > $quota['remaining']) {
                    throw ValidationException::withMessages([
                        'student_count' => $quota['active_students'] === 0 && $quota['additional'] === 0
                            ? 'Belum ada murid aktif sesuai kelas paket. Tambahkan murid terlebih dahulu melalui halaman Siswa Sekolah.'
                            : "Kuota sekolah untuk paket ini tersisa {$quota['remaining']} peserta (batas {$quota['limit']}, sudah diambil {$quota['reserved']}). Ajukan tambahan kuota kepada admin untuk menambah sesi.",
                    ]);
                }
            }

            return AssessmentSchedule::create([
                ...$data,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'created_by' => $request->user()->id,
            ]);
        });
        $request->session()->put('schedule_student_count', (int) $data['student_count']);

        User::query()
            ->where('role', UserRole::Student)
            ->where('grade_level', $assessment->grade_level)
            ->where('is_active', true)
            ->whereHas('school', fn ($school) => $school->where('npsn', $data['school_npsn']))
            ->chunkById(200, function ($students) use ($assessment, $schedule): void {
                foreach ($students as $student) {
                    $student->notify(new ActionNotification(
                        'Jadwal try out tersedia',
                        "{$assessment->title} dijadwalkan pada {$schedule->starts_at->format('d/m/Y H:i')}.",
                        route('assessments.show', $assessment, absolute: false),
                        'info',
                    ));
                }
            });

        return back()->with('success', "Jadwal NPSN {$data['school_npsn']} untuk {$data['student_count']} siswa berhasil dibuat.");
    }

    public function updateSpecialDays(Request $request, AssessmentScheduleCapacityService $capacityService, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'special_days' => ['present', 'array', 'max:366'],
            'special_days.*' => ['required', 'array:date,assessment_ids'],
            'special_days.*.date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'special_days.*.assessment_ids' => ['required', 'array', 'min:1'],
            'special_days.*.assessment_ids.*' => [
                'required', 'integer',
                Rule::exists('assessments', 'id')->where(fn ($query) => $query->where('settings->type', Assessment::TYPE_TOGETHER)),
            ],
        ]);
        $days = collect($data['special_days'])->map(fn (array $day): array => [
            'date' => $day['date'],
            'assessment_ids' => array_values(array_unique(array_map('intval', $day['assessment_ids']))),
        ])->sortBy('date')->values()->all();

        DB::transaction(function () use ($request, $capacityService, $auditLogger, $days): void {
            $capacityService->lockCapacitySetting();
            foreach ($days as $day) {
                $conflict = AssessmentSchedule::query()
                    ->whereDate('scheduled_date', $day['date'])
                    ->where('ends_at', '>', now())
                    ->whereNotIn('assessment_id', $day['assessment_ids'])
                    ->with('assessment:id,title')->first();
                if ($conflict) {
                    throw ValidationException::withMessages([
                        'special_days' => "Tanggal {$day['date']} masih memiliki booking paket {$conflict->assessment->title}. Sesuaikan booking atau izinkan paket tersebut terlebih dahulu.",
                    ]);
                }
            }
            $setting = ApplicationSetting::query()->updateOrCreate(
                ['key' => AssessmentSpecialDayService::SETTINGS_KEY],
                ['value' => json_encode($days, JSON_THROW_ON_ERROR)],
            );
            $auditLogger->log($request, 'assessment_special_days.updated', $setting, ['special_days' => $days]);
        });

        return back()->with('success', 'Konfigurasi hari khusus berhasil diperbarui.');
    }

    public function updateCapacity(
        Request $request,
        AuditLogger $auditLogger,
        AssessmentScheduleCapacityService $capacityService,
    ): RedirectResponse {
        $data = $request->validate([
            'student_capacity' => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'student_capacity.min' => 'Kapasitas minimal adalah 1 siswa per sesi.',
            'student_capacity.max' => 'Kapasitas maksimal adalah 100.000 siswa per sesi.',
        ]);

        $capacity = (int) $data['student_capacity'];
        $changes = DB::transaction(function () use ($request, $auditLogger, $capacityService, $capacity): array {
            $setting = $capacityService->lockCapacitySetting();
            $previousCapacity = $capacityService->capacity();
            $changes = [];

            if ($capacity < $previousCapacity) {
                $sessions = AssessmentSchedule::query()
                    ->where('ends_at', '>', now())
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->get()
                    ->loadCount('attempts')
                    ->groupBy(fn (AssessmentSchedule $schedule): string => $schedule->scheduled_date->format('Y-m-d').'-'.$schedule->session_number);

                foreach ($sessions as $schedules) {
                    $excess = max(0, (int) $schedules->sum('student_count') - $capacity);
                    if ($excess === 0) {
                        continue;
                    }
                    if ($schedules->sum('attempts_count') > $capacity) {
                        $schedule = $schedules->first();
                        throw ValidationException::withMessages([
                            'student_capacity' => "Kapasitas tidak dapat diturunkan: sesi {$schedule->session_number} tanggal {$schedule->scheduled_date->format('d/m/Y')} sudah memiliki {$schedules->sum('attempts_count')} peserta yang mulai ujian.",
                        ]);
                    }

                    foreach ($schedules as $schedule) {
                        $reduction = min($excess, max(0, $schedule->student_count - $schedule->attempts_count));
                        if ($reduction === 0) {
                            continue;
                        }
                        $before = $schedule->student_count;
                        $remaining = $before - $reduction;
                        $changes[] = [
                            'schedule_id' => $schedule->id,
                            'school_npsn' => $schedule->school_npsn,
                            'scheduled_date' => $schedule->scheduled_date->format('Y-m-d'),
                            'session_number' => $schedule->session_number,
                            'previous_student_count' => $before,
                            'student_count' => $remaining,
                        ];

                        if ($remaining === 0) {
                            $schedule->delete();
                        } else {
                            $schedule->update(['student_count' => $remaining]);
                        }
                        $excess -= $reduction;
                        if ($excess === 0) {
                            break;
                        }
                    }
                }
            }

            $setting->update(['value' => (string) $capacity]);
            $auditLogger->log($request, 'assessment_schedule_capacity.updated', $setting, [
                'previous_student_capacity' => $previousCapacity,
                'student_capacity' => $capacity,
                'adjusted_schedules' => $changes,
            ]);

            return $changes;
        });

        $message = "Kapasitas diperbarui menjadi {$capacity} siswa per sesi.";
        if ($changes !== []) {
            $message .= ' Kuota '.count($changes).' booking dikurangi mulai dari pendaftar terakhir; booking dengan sisa kuota 0 dibatalkan.';
        }

        return back()->with('success', $message);
    }

    public function updateSessionDuration(
        Request $request,
        AssessmentScheduleCapacityService $capacityService,
        AuditLogger $auditLogger,
        NotificationAudience $audience,
    ): RedirectResponse {
        $data = $request->validate([
            'session_duration_minutes' => ['required', 'integer', 'min:30', 'max:600'],
            'session_count' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'break_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:570'],
            'break_after_session' => ['sometimes', 'required', 'integer', 'min:1', 'max:19'],
        ], [
            'session_duration_minutes.min' => 'Durasi minimal adalah 30 menit per sesi.',
            'session_duration_minutes.max' => 'Durasi maksimal adalah 600 menit per sesi.',
        ]);
        $duration = (int) $data['session_duration_minutes'];
        $count = (int) ($data['session_count'] ?? $capacityService->sessionCount($duration));
        $break = $capacityService->breakConfiguration();
        $breakMinutes = (int) ($data['break_minutes'] ?? $break['minutes']);
        $breakAfter = (int) ($data['break_after_session'] ?? $break['after']);
        if ($breakMinutes > 0 && $breakAfter >= $count) {
            throw ValidationException::withMessages([
                'break_after_session' => 'Istirahat harus ditempatkan di antara dua sesi, sebelum sesi terakhir.',
            ]);
        }
        if ($count * $duration + $breakMinutes > 600) {
            throw ValidationException::withMessages([
                'session_count' => 'Jumlah sesi, durasi, dan istirahat melebihi jam operasional 06:30–16:30.',
            ]);
        }
        $slots = $capacityService->slots($duration, $count, $breakMinutes, $breakAfter);
        $highestFutureSession = (int) AssessmentSchedule::query()
            ->where('starts_at', '>', now())
            ->max('session_number');

        if ($highestFutureSession > count($slots)) {
            throw ValidationException::withMessages([
                'session_count' => "Masih ada jadwal mendatang pada sesi {$highestFutureSession}. Pindahkan atau hapus jadwal tersebut sebelum mengurangi jumlah sesi.",
            ]);
        }

        $affectedSchedules = AssessmentSchedule::query()
            ->where('starts_at', '>', now())
            ->with('assessment:id,title,grade_level,starts_at,ends_at,settings')
            ->get();
        $previousStartsAt = $affectedSchedules->mapWithKeys(fn (AssessmentSchedule $schedule): array => [
            $schedule->id => $schedule->starts_at?->toISOString(),
        ]);

        foreach ($affectedSchedules as $schedule) {
            $start = CarbonImmutable::parse($schedule->scheduled_date)->startOfDay()
                ->setTimeFromTimeString($slots[$schedule->session_number]['start']);
            if (($reason = $schedule->assessment->scheduleUnavailableReason($start, $start->addMinutes($duration))) !== null) {
                throw ValidationException::withMessages([
                    'session_count' => "Konfigurasi sesi tidak sesuai dengan paket {$schedule->assessment->title}: {$reason}",
                ]);
            }
            if ($start->lessThanOrEqualTo(now())) {
                throw ValidationException::withMessages([
                    'session_count' => 'Konfigurasi ini memindahkan jadwal mendatang ke waktu yang sudah lewat. Ubah jadwal tersebut terlebih dahulu.',
                ]);
            }
        }

        $setting = DB::transaction(function () use ($duration, $count, $breakMinutes, $breakAfter, $slots, $affectedSchedules): ApplicationSetting {
            $setting = ApplicationSetting::query()->updateOrCreate(
                ['key' => AssessmentScheduleCapacityService::DURATION_SETTINGS_KEY],
                ['value' => (string) $duration],
            );

            foreach ([
                AssessmentScheduleCapacityService::SESSION_COUNT_SETTINGS_KEY => $count,
                AssessmentScheduleCapacityService::BREAK_DURATION_SETTINGS_KEY => $breakMinutes,
                AssessmentScheduleCapacityService::BREAK_AFTER_SETTINGS_KEY => $breakAfter,
            ] as $key => $value) {
                ApplicationSetting::query()->updateOrCreate(['key' => $key], ['value' => (string) $value]);
            }

            $affectedSchedules
                ->each(function (AssessmentSchedule $schedule) use ($slots): void {
                    $slot = $slots[$schedule->session_number];
                    $date = CarbonImmutable::parse($schedule->scheduled_date)->startOfDay();
                    $schedule->update([
                        'starts_at' => $date->setTimeFromTimeString($slot['start']),
                        'ends_at' => $date->setTimeFromTimeString($slot['end']),
                    ]);
                });

            return $setting;
        });

        $auditLogger->log($request, 'assessment_schedule_duration.updated', $setting, [
            'session_duration_minutes' => $duration,
            'session_count' => $count,
            'break_minutes' => $breakMinutes,
            'break_after_session' => $breakAfter,
        ]);

        foreach ($affectedSchedules as $schedule) {
            if ($previousStartsAt->get($schedule->id) === $schedule->starts_at?->toISOString()) {
                continue;
            }

            $audience->send(
                $audience->studentsForSchedule($schedule),
                new ActionNotification(
                    'Jadwal try out berubah',
                    "Jadwal {$schedule->assessment->title} diperbarui menjadi {$schedule->starts_at->format('d/m/Y H:i')}.",
                    route('assessments.show', $schedule->assessment_id, absolute: false),
                    'warning',
                    "schedule-updated:{$schedule->id}:{$schedule->updated_at?->timestamp}",
                ),
            );
        }

        return back()->with('success', 'Konfigurasi sesi dan istirahat berhasil diperbarui.');
    }

    public function updateAvailabilityThresholds(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'green_threshold' => ['required', 'integer', 'min:1', 'max:98'],
            'yellow_threshold' => ['required', 'integer', 'gt:green_threshold', 'max:99'],
        ], [
            'green_threshold.min' => 'Batas hijau minimal 1%.',
            'green_threshold.max' => 'Batas hijau maksimal 98%.',
            'yellow_threshold.gt' => 'Batas kuning harus lebih besar daripada batas hijau.',
            'yellow_threshold.max' => 'Batas kuning maksimal 99%.',
        ]);

        $settings = DB::transaction(function () use ($data): array {
            $green = ApplicationSetting::query()->updateOrCreate(
                ['key' => AssessmentScheduleCapacityService::GREEN_THRESHOLD_SETTINGS_KEY],
                ['value' => (string) $data['green_threshold']],
            );
            $yellow = ApplicationSetting::query()->updateOrCreate(
                ['key' => AssessmentScheduleCapacityService::YELLOW_THRESHOLD_SETTINGS_KEY],
                ['value' => (string) $data['yellow_threshold']],
            );

            return [$green, $yellow];
        });

        $auditLogger->log($request, 'assessment_schedule_availability_thresholds.updated', $settings[0], [
            'green_threshold' => (int) $data['green_threshold'],
            'yellow_threshold' => (int) $data['yellow_threshold'],
        ]);

        return back()->with('success', 'Ambang warna kapasitas tanggal berhasil diperbarui.');
    }

    public function destroy(Request $request, AssessmentSchedule $schedule, NotificationAudience $audience, AssessmentScheduleCapacityService $capacityService, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless(
            $request->user()->hasRole(UserRole::Admin)
            || $schedule->school_npsn === $request->user()->school()->value('npsn'),
            404,
        );
        if ($request->has('student_count')) {
            abort_unless($request->user()->hasRole(UserRole::Admin), 403);
        }
        $data = $request->validate(['student_count' => ['sometimes', 'required', 'integer', 'min:1']]);
        $schedule->loadMissing('assessment:id,title,grade_level');
        $students = $audience->studentsForSchedule($schedule);
        $assessmentTitle = $schedule->assessment->title;
        $scheduleId = $schedule->id;
        $remaining = DB::transaction(function () use ($request, $schedule, $capacityService, $auditLogger, $data): int {
            $capacityService->lockCapacitySetting();
            $locked = AssessmentSchedule::lockForUpdate()->findOrFail($schedule->id);
            if ($request->user()->hasRole(UserRole::Operator)
                && ($locked->starts_at->lessThanOrEqualTo(now()) || $locked->attempts()->exists())) {
                throw ValidationException::withMessages([
                    'schedule' => 'Sesi yang sudah dimulai atau memiliki peserta tidak dapat dihapus. Ajukan tambahan kuota kepada admin jika membutuhkan sesi pengganti.',
                ]);
            }
            $removed = (int) ($data['student_count'] ?? $locked->student_count);
            if ($removed > $locked->student_count) {
                throw ValidationException::withMessages(['student_count' => 'Jumlah yang dihapus melebihi kuota booking saat ini. Muat ulang detail sesi.']);
            }
            $remaining = $locked->student_count - $removed;
            if ($remaining > 0 && $remaining < $locked->attempts()->count()) {
                throw ValidationException::withMessages(['student_count' => 'Sisa kuota tidak boleh kurang dari jumlah peserta yang sudah masuk.']);
            }
            $auditLogger->log($request, 'assessment_schedule.quota_removed', $locked, [
                'previous_student_count' => $locked->student_count,
                'removed_student_count' => $removed,
                'student_count' => $remaining,
            ]);
            if ($remaining === 0) {
                $locked->delete();
            } else {
                $locked->update(['student_count' => $remaining]);
            }

            return $remaining;
        });

        $audience->send(
            $students,
            new ActionNotification(
                $remaining === 0 ? 'Jadwal try out dibatalkan' : 'Kuota jadwal try out diperbarui',
                $remaining === 0
                    ? "Jadwal {$assessmentTitle} telah dibatalkan oleh pengelola sekolah."
                    : "Kuota jadwal {$assessmentTitle} diperbarui menjadi {$remaining} siswa.",
                route('assessments.index', absolute: false),
                'warning',
                $remaining === 0 ? "schedule-cancelled:{$scheduleId}" : null,
            ),
        );

        return back()->with('success', $remaining === 0 ? 'Jadwal berhasil dihapus.' : "Kuota booking berhasil dikurangi. Sisa {$remaining} siswa.");
    }
}
