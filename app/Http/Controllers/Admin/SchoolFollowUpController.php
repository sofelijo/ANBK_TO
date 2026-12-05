<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Services\AskaSchoolDirectory;
use App\Services\AuditLogger;
use App\Services\PeakTrafficAccess;
use App\Services\SchoolFollowUpReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class SchoolFollowUpController extends Controller
{
    public function index(Request $request, AskaSchoolDirectory $directory, SchoolFollowUpReport $report): Response
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'subdistrict' => ['nullable', 'string', 'max:255'],
            'school_type' => ['nullable', Rule::in(['all', 'negeri', 'swasta'])],
            'status' => ['nullable', Rule::in(array_keys(SchoolFollowUpReport::STATUSES))],
            'assessment_ids' => ['nullable', 'array', 'max:20'], 'assessment_ids.*' => ['integer', 'distinct'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100])],
        ]);
        $assessments = Assessment::query()->where('status', AssessmentStatus::Published)->where('grade_level', 6)
            ->where('settings->type', Assessment::TYPE_TOGETHER)->orderBy('id')->get(['id', 'title', 'grade_level', 'starts_at', 'ends_at']);
        $selectedIds = $data['assessment_ids'] ?? $assessments->modelKeys();
        abort_if(array_diff($selectedIds, $assessments->modelKeys()) !== [], 422, 'Pilih paket Try Out Bersama SD yang tersedia.');
        // An empty selection means all published SD packages, as in the reference report.
        if ($selectedIds === []) {
            $selectedIds = $assessments->modelKeys();
        }
        $selected = $assessments->whereIn('id', $selectedIds)->values();
        $snapshot = $directory->snapshot();
        $rows = $report->rows($snapshot['schools'], $selected);
        $subdistricts = $rows->pluck('subdistrict')->filter()->unique()->sort()->values();
        $search = mb_strtolower(trim($data['search'] ?? ''));
        $filtered = $rows->filter(fn ($row) => (! $search || str_contains(mb_strtolower($row['name'].' '.$row['npsn']), $search))
            && (empty($data['subdistrict']) || $row['subdistrict'] === $data['subdistrict'])
            && (empty($data['school_type']) || $data['school_type'] === 'all' || $row['ownership'] === $data['school_type']))->values();
        $stats = ['total' => $filtered->count(), 'follow_up' => $filtered->where('status', '!=', 'complete')->count(),
            'missing' => (int) $filtered->sum('missing'), 'students' => (int) $filtered->sum('primary_quota')];
        foreach (SchoolFollowUpReport::STATUSES as $status => $label) {
            $stats[$status] = $filtered->where('status', $status)->count();
        }
        if (! empty($data['status'])) {
            $filtered = $filtered->where('status', $data['status'])->values();
        }
        $page = $request->integer('page', 1);
        $perPage = (int) ($data['per_page'] ?? 25);

        return Inertia::render('Admin/SchoolFollowUp/Index', [
            'schools' => new LengthAwarePaginator($filtered->forPage($page, $perPage)->values(), $filtered->count(), $perPage, $page,
                ['path' => $request->url(), 'query' => $request->query()]),
            'stats' => $stats, 'statuses' => SchoolFollowUpReport::STATUSES,
            'assessments' => $assessments, 'selectedAssessments' => $selected, 'subdistricts' => $subdistricts,
            'filters' => ['per_page' => $perPage, 'school_type' => $data['school_type'] ?? 'all', 'search' => $data['search'] ?? '', 'subdistrict' => $data['subdistrict'] ?? '', 'status' => $data['status'] ?? '', 'assessment_ids' => $selected->modelKeys()],
            'directory' => [
                'available' => $snapshot['available'], 'synced_at' => $snapshot['synced_at'],
                'stale' => $snapshot['synced_at'] ? CarbonImmutable::parse($snapshot['synced_at'])->lt(now()->subDay()) : false,
                'school_count' => count($snapshot['schools']),
                'education_level_corrections' => collect(config('aska.education_level_corrections', []))
                    ->map(fn ($row, $npsn) => ['npsn' => (string) $npsn, ...$row])->values(),
            ],
            'askaPortalUrl' => config('aska.portal_url'),
            'canSync' => $request->user()->hasRole(UserRole::Admin),
        ]);
    }

    public function sync(Request $request, AskaSchoolDirectory $directory, AuditLogger $auditLogger): RedirectResponse
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            return back()->with('error', 'Sinkronisasi direktori dijeda sampai pukul 12.30 WIB selama sesi ujian ramai.');
        }
        try {
            $snapshot = $directory->sync();
        } catch (Throwable) {
            return back()->with('error', 'Direktori ASKA belum dapat dibaca lengkap. Data sebelumnya tetap dipakai; coba lagi nanti.');
        }
        $auditLogger->log($request, 'school_directory.synced_from_aska', metadata: ['sd_count' => count($snapshot['schools'])]);

        return back()->with('success', count($snapshot['schools']).' SD berhasil diperbarui dari ASKA.');
    }
}
