<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\School;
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
