<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Services\AdminSchoolDirectoryService;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SchoolSubdistrictController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/SchoolSubdistricts/Index', [
            'schools' => School::query()->whereNull('subdistrict')->orderBy('name')
                ->paginate(25, ['id', 'name', 'npsn', 'subdistrict'])->withQueryString(),
            'subdistricts' => School::SUBDISTRICTS,
        ]);
    }

    public function sync(Request $request, School $school, AdminSchoolDirectoryService $directory): RedirectResponse
    {
        $status = $directory->sync($school, $request->user()->id);

        return match ($status) {
            'deferred' => back()->with('error', 'Sinkronisasi sekolah dijeda sampai pukul 12.30 WIB selama sesi ujian ramai.'),
            'updated' => back()->with('success', 'Data sekolah berhasil dilengkapi dari Admin Sudin.'),
            'unchanged' => back()->with('success', 'Data sekolah sudah sesuai atau kecamatan belum tersedia di Admin Sudin.'),
            'not_found' => back()->with('error', 'NPSN ini tidak ditemukan di direktori Admin Sudin. Periksa NPSN pada Data Sekolah.'),
            default => back()->with('error', 'Direktori Admin Sudin belum dapat dihubungi. Silakan coba lagi.'),
        };
    }

    public function update(Request $request, School $school, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate(['subdistrict' => ['required', Rule::in(School::SUBDISTRICTS)]]);
        $oldSubdistrict = $school->subdistrict;
        $school->update(['subdistrict' => $data['subdistrict']]);
        $auditLogger->log($request, 'school.subdistrict_updated', $school, [
            'old_subdistrict' => $oldSubdistrict,
            'new_subdistrict' => $school->subdistrict,
        ]);

        return back()->with('success', "Kecamatan {$school->name} berhasil disimpan.");
    }
}
