<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AssessmentSchedule;
use App\Models\ScheduleQuotaRequest;
use App\Models\School;
use Illuminate\Support\Collection;

class SchoolFollowUpReport
{
    public const STATUSES = [
        'not_registered' => 'Belum daftar',
        'no_students' => 'Belum input siswa',
        'no_sessions' => 'Belum ambil sesi',
        'partial' => 'Kuota belum penuh',
        'complete' => 'Lengkap',
    ];

    public function rows(array $directory, Collection $assessments): Collection
    {
        $npsns = array_column($directory, 'npsn');
        $schools = School::query()->whereIn('npsn', $npsns)
            ->withCount([
                'users as operators_count' => fn ($query) => $query->where('role', UserRole::Operator),
                'users as students_count' => fn ($query) => $query->where('role', UserRole::Student),
                'users as active_students_count' => fn ($query) => $query->where('role', UserRole::Student)
                    ->where('is_active', true)->where('grade_level', 6),
            ])->get()->keyBy('npsn');
        $bookings = AssessmentSchedule::query()->whereIn('assessment_id', $assessments->pluck('id')->all())
            ->whereIn('school_npsn', $npsns)->select(['school_npsn', 'assessment_id'])
            ->selectRaw('SUM(student_count) as reserved, COUNT(*) as session_count')
            ->groupBy('school_npsn', 'assessment_id')->get()->keyBy(fn ($row) => $row->school_npsn.':'.$row->assessment_id);
        $additional = ScheduleQuotaRequest::query()->whereIn('assessment_id', $assessments->pluck('id')->all())
            ->whereIn('school_id', $schools->modelKeys())->where('status', 'approved')
            ->select(['school_id', 'assessment_id'])->selectRaw('SUM(approved_count) as approved')
            ->groupBy('school_id', 'assessment_id')->get()->keyBy(fn ($row) => $row->school_id.':'.$row->assessment_id);

        $statusRanks = array_flip([...array_keys(self::STATUSES), 'no_packages']);

        return collect($directory)->map(function (array $source) use ($schools, $bookings, $additional, $assessments): array {
            $school = $schools->get($source['npsn']);
            $primary = (int) ($school?->active_students_count ?? 0);
            $quotas = $assessments->map(function ($assessment) use ($source, $school, $primary, $bookings, $additional): array {
                $booking = $bookings->get($source['npsn'].':'.$assessment->id);
                $reserved = (int) ($booking?->reserved ?? 0);

                return [
                    'assessment_id' => $assessment->id, 'title' => $assessment->title, 'primary' => $primary,
                    'reserved' => $reserved, 'missing' => max(0, $primary - $reserved),
                    'additional' => (int) ($additional->get($school?->id.':'.$assessment->id)?->approved ?? 0),
                    'sessions' => (int) ($booking?->session_count ?? 0),
                ];
            })->values();
            $missing = (int) $quotas->sum('missing');
            $sessions = (int) $quotas->sum('sessions');
            $operators = (int) ($school?->operators_count ?? 0);
            $students = (int) ($school?->students_count ?? 0);
            $status = match (true) {
                $operators === 0 => 'not_registered',
                $students === 0 => 'no_students',
                $assessments->isEmpty() => 'no_packages',
                $sessions === 0 => 'no_sessions',
                $missing > 0 => 'partial',
                default => 'complete',
            };
            $coverage = $primary > 0 && $assessments->isNotEmpty()
                ? $quotas->sum(fn ($quota) => min($quota['reserved'], $primary)) / ($primary * $assessments->count()) : null;

            return [
                'npsn' => $source['npsn'], 'name' => $source['name'], 'subdistrict' => $source['subdistrict'],
                'ownership' => AskaSchoolDirectory::ownership($source['ownership'] ?? null) ?? AskaSchoolDirectory::ownership(data_get($school?->settings, 'admin_profile.status')),
                'school_id' => $school?->id, 'operators_count' => $operators, 'students_count' => $students,
                'primary_quota' => $primary, 'session_count' => $sessions, 'reserved' => (int) $quotas->sum('reserved'),
                'quotas' => $quotas->all(), 'missing' => $missing, 'missing_packages' => $quotas->where('missing', '>', 0)->count(),
                'status' => $status, 'status_label' => self::STATUSES[$status] ?? 'Belum ada paket',
                'coverage' => $coverage,
                'action' => match ($status) {
                    'not_registered' => 'Masuk TOA melalui akun operator pada ASKA Portal',
                    'no_students' => 'Input siswa kelas 6',
                    'no_sessions' => 'Ambil sesi untuk paket yang dipantau',
                    'partial' => 'Lengkapi kuota sesi yang masih kurang',
                    'complete' => 'Sudah lengkap',
                    default => 'Pilih atau terbitkan paket Try Out Bersama SD',
                },
            ];
        })->sortBy([
            fn ($a, $b) => $statusRanks[$a['status']] <=> $statusRanks[$b['status']],
            fn ($a, $b) => ($a['status'] === 'partial' ? $a['coverage'] <=> $b['coverage'] : 0),
            ['students_count', 'asc'],
            fn ($a, $b) => strnatcasecmp($a['subdistrict'], $b['subdistrict']),
            fn ($a, $b) => strnatcasecmp($a['name'], $b['name']),
        ])->values();
    }
}
