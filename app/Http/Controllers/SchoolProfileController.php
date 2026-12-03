<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AssessmentSchedule;
use App\Models\School;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SchoolProfileController extends Controller
{
    private const TIMEZONES = [
        'Asia/Jakarta' => 'WIB — Asia/Jakarta',
        'Asia/Makassar' => 'WITA — Asia/Makassar',
        'Asia/Jayapura' => 'WIT — Asia/Jayapura',
    ];

    public function edit(Request $request): Response
    {
        $isAdmin = $request->user()->hasRole(UserRole::Admin);
        $school = $isAdmin
            ? School::query()->findOrFail($request->integer('school_id') ?: School::query()->value('id'))
            : $request->user()->school()->firstOrFail();

        return Inertia::render('Schools/Edit', [
            'adminProfile' => $this->adminProfile($school),
            'school' => [
                'id' => $school->id,
                'name' => $school->name,
                'npsn' => $school->npsn,
                'subdistrict' => $school->subdistrict,
                'timezone' => $school->timezone,
                'address' => data_get($school->settings, 'address', ''),
                'province' => data_get($school->settings, 'province', ''),
                'city' => data_get($school->settings, 'city', ''),
                'principal_name' => data_get($school->settings, 'principal_name', ''),
                'phone' => data_get($school->settings, 'phone', ''),
                'admin_whatsapp' => data_get($school->settings, 'admin_whatsapp', ''),
            ],
            'timezones' => collect(self::TIMEZONES)
                ->map(fn (string $label, string $value): array => compact('value', 'label'))
                ->values(),
            'subdistricts' => School::SUBDISTRICTS,
            'canChooseSchool' => $isAdmin,
            'schools' => $isAdmin ? School::query()->orderBy('name')->get(['id', 'name', 'npsn']) : [],
        ]);
    }

    public function update(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $school = $request->user()->hasRole(UserRole::Admin)
            ? School::query()->findOrFail($request->integer('school_id'))
            : $request->user()->school()->firstOrFail();
        $data = $request->validate([
            'school_id' => [Rule::requiredIf($request->user()->hasRole(UserRole::Admin)), 'nullable', 'integer', Rule::exists('schools', 'id')],
            'name' => ['required', 'string', 'max:255'],
            'npsn' => ['required', 'digits:8', Rule::unique('schools', 'npsn')->ignore($school->id)],
            'subdistrict' => ['required', Rule::in(School::SUBDISTRICTS)],
            'timezone' => ['required', Rule::in(array_keys(self::TIMEZONES))],
            'address' => ['nullable', 'string', 'max:1000'],
            'province' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'principal_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'admin_whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9]+$/'],
        ]);

        $oldNpsn = $school->npsn;
        $oldSubdistrict = $school->subdistrict;
        $settings = array_replace(
            $school->settings ?? [],
            Arr::only($data, ['address', 'province', 'city', 'principal_name', 'phone', 'admin_whatsapp']),
        );

        DB::transaction(function () use ($school, $data, $settings, $oldNpsn): void {
            $school->update([
                'name' => $data['name'],
                'npsn' => $data['npsn'],
                'subdistrict' => $data['subdistrict'],
                'timezone' => $data['timezone'],
                'settings' => $settings,
            ]);

            if ($oldNpsn !== $data['npsn']) {
                AssessmentSchedule::query()
                    ->where('school_npsn', $oldNpsn)
                    ->update(['school_npsn' => $data['npsn']]);
            }
        });

        $auditLogger->log($request, 'school.updated', $school, [
            'old_npsn' => $oldNpsn,
            'new_npsn' => $school->npsn,
            'old_subdistrict' => $oldSubdistrict,
            'new_subdistrict' => $school->subdistrict,
        ]);

        return back()->with('success', 'Data sekolah berhasil diperbarui.');
    }

    public function updateSubdistrict(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        abort_unless($request->user()->hasRole(UserRole::Operator), 403);
        $data = $request->validate(['subdistrict' => ['required', Rule::in(School::SUBDISTRICTS)]]);
        $school = $request->user()->school()->firstOrFail();
        $oldSubdistrict = $school->subdistrict;
        $school->update(['subdistrict' => $data['subdistrict']]);
        $auditLogger->log($request, 'school.subdistrict_updated', $school, [
            'old_subdistrict' => $oldSubdistrict,
            'new_subdistrict' => $school->subdistrict,
        ]);

        return back()->with('success', 'Kecamatan sekolah berhasil dilengkapi.');
    }

    private function adminProfile(School $school): ?array
    {
        $profile = data_get($school->settings, 'admin_profile');
        if (! is_array($profile)) {
            return null;
        }

        $sections = [];
        foreach (School::ADMIN_PROFILE_FIELDS as $title => $labels) {
            $fields = [];
            foreach ($labels as $key => $label) {
                $value = $profile[$key] ?? null;
                if ($key === 'active' && is_bool($value)) {
                    $value = $value ? 'Aktif' : 'Nonaktif';
                }
                if ($key === 'source_updated_at' && is_string($value) && trim($value) !== '') {
                    $value = Carbon::parse($value)->timezone('Asia/Jakarta')->format('d/m/Y H:i:s').' WIB';
                }
                if (is_array($value)) {
                    $value = collect($value)->map(fn ($count, $grade) => 'Kelas '.$grade.': '.($count ?? '—'))->implode(', ');
                }
                $fields[] = ['label' => $label, 'value' => $value === null || $value === '' ? '—' : (string) $value];
            }
            $sections[] = ['title' => $title, 'fields' => $fields];
        }

        return ['syncedAt' => data_get($school->settings, 'admin_profile_synced_at'), 'sections' => $sections];
    }
}
