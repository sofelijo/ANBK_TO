<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\School;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AdminSchoolDirectoryService
{
    public function sync(School $school, ?int $actorId = null): string
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            return 'deferred';
        }
        if (! config('admin_sso.enabled') || ! app(AdminSsoService::class)->enabled()) {
            return 'disabled';
        }
        if (! preg_match('/^[0-9]{8}$/', (string) $school->npsn)) {
            return 'not_found';
        }
        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->get(config('admin_sso.issuer').'/portal/api/schools/search', ['q' => $school->npsn]);
        } catch (ConnectionException) {
            return 'unavailable';
        }
        if (! $response->successful() || ! is_array($rows = $response->json()) || ! array_is_list($rows)) {
            return 'unavailable';
        }
        $source = collect($rows)->first(fn ($row) => is_array($row) && ($row['npsn'] ?? null) === $school->npsn);
        if (! $source) {
            return 'not_found';
        }
        if (Validator::make($source, [
            'id' => ['required', 'integer'], 'name' => ['required', 'string', 'max:255'],
            'kecamatan' => ['nullable', 'string', 'max:255'],
        ])->fails()) {
            return 'unavailable';
        }
        $subdistrict = collect(School::SUBDISTRICTS)->first(fn ($name) => Str::lower($name) === Str::lower(trim($source['kecamatan'] ?? '')));

        return DB::transaction(function () use ($school, $source, $subdistrict, $actorId): string {
            $current = School::query()->lockForUpdate()->findOrFail($school->id);
            if ($current->npsn !== $source['npsn']) {
                return 'not_found';
            }
            $changes = [];
            if (trim($current->name) === '' || $current->name === "Sekolah NPSN {$current->npsn}") {
                $changes['name'] = trim($source['name']);
            }
            if (! in_array($current->subdistrict, School::SUBDISTRICTS, true) && $subdistrict !== null) {
                $changes['subdistrict'] = $subdistrict;
            }
            if ($changes === []) {
                return 'unchanged';
            }
            $before = $current->only(array_keys($changes));
            $settings = $current->settings ?? [];
            $settings['admin_directory'] = [
                'source_id' => $source['id'], 'issuer' => config('admin_sso.issuer'),
                'synced_at' => now()->toIso8601String(),
            ];
            $current->update([...$changes, 'settings' => $settings]);
            AuditLog::create([
                'school_id' => $current->id, 'actor_id' => $actorId,
                'action' => 'school.synced_from_admin_directory', 'auditable_type' => $current->getMorphClass(),
                'auditable_id' => $current->id, 'metadata' => ['before' => $before, 'after' => $changes, 'source_id' => $source['id']],
                'created_at' => now(),
            ]);
            $school->refresh();

            return 'updated';
        });
    }
}
