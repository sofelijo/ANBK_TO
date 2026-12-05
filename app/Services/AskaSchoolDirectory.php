<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

class AskaSchoolDirectory
{
    private const PATH = 'school-directory/aska-sd.json';

    public function snapshot(): array
    {
        try {
            $json = Storage::disk('local')->get(self::PATH);
            if (! is_string($json) || trim($json) === '') {
                throw new RuntimeException('Snapshot direktori belum tersedia.');
            }
            $snapshot = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($snapshot) || ($snapshot['source'] ?? null) !== $this->url()
                || empty($snapshot['schools']) || empty($snapshot['synced_at'])) {
                throw new RuntimeException('Snapshot direktori tidak valid.');
            }

            $snapshot['schools'] = $this->sdSchools($snapshot['schools']);

            return ['available' => true, ...$snapshot];
        } catch (Throwable) {
            return ['available' => false, 'schools' => [], 'synced_at' => null, 'source' => $this->url()];
        }
    }

    public function sync(?callable $progress = null): array
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            throw new RuntimeException('Sinkronisasi direktori dijeda sampai pukul 12.30 WIB agar sesi ujian tetap lancar.');
        }
        $url = $this->url();
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('Sumber direktori ASKA harus menggunakan HTTPS.');
        }
        $previous = $this->snapshot();
        $previousSchools = collect($previous['schools'])->keyBy('npsn');
        $pending = array_map('strval', range(0, 9));
        $schools = [];
        $requests = 0;
        while ($pending !== []) {
            $batch = array_splice($pending, 0, 5);
            $requests += count($batch);
            if ($requests > 1500) {
                throw new RuntimeException('Direktori ASKA belum dapat dibaca lengkap. Data sebelumnya tetap dipakai.');
            }
            // The public autocomplete returns ten rows. Read independent NPSN
            // prefix branches with at most five concurrent requests, then split
            // only full branches. Underscores satisfy its three-character minimum.
            $responses = Http::pool(fn (Pool $pool) => array_map(fn ($prefix) => $pool->as($prefix)
                ->acceptJson()->connectTimeout(5)->timeout(15)->retry(3, 500, throw: false)->withoutRedirecting()
                ->get($url, ['q' => str_pad($prefix, 3, '_')]), $batch), concurrency: 5);
            foreach ($batch as $prefix) {
                $response = $responses[$prefix] ?? null;
                if (! $response instanceof Response || ! $response->successful()
                    || ! is_array($rows = $response->json()) || ! array_is_list($rows)) {
                    Log::warning('ASKA school directory request failed.', [
                        'prefix' => $prefix,
                        'status' => $response instanceof Response ? $response->status() : null,
                        'error' => $response instanceof Throwable ? $response::class : null,
                    ]);
                    throw new RuntimeException('Direktori ASKA sedang tidak tersedia. Data sebelumnya tetap dipakai.');
                }
                $matching = 0;
                foreach ($rows as $row) {
                    if (! is_array($row) || ! is_string($row['npsn'] ?? null)) {
                        throw new RuntimeException('Format data ASKA belum dapat dibaca.');
                    }
                    // Name matches outside this branch are not part of its prefix partition.
                    if (! str_starts_with($row['npsn'], $prefix)) {
                        continue;
                    }
                    if (Validator::make($row, [
                        'id' => ['required', 'integer'], 'npsn' => ['required', 'string', 'regex:/^[0-9]{8}$/'],
                        'name' => ['required', 'string', 'max:255'], 'jenjang' => ['required', 'string', 'max:50'],
                        'kecamatan' => ['nullable', 'string', 'max:255'],
                    ])->fails()) {
                        throw new RuntimeException('Format data ASKA belum dapat dibaca. Data sebelumnya tetap dipakai.');
                    }
                    $matching++;
                    $schools[$row['npsn']] = [
                        'source_id' => (int) $row['id'], 'npsn' => $row['npsn'], 'name' => trim($row['name']),
                        'jenjang' => strtoupper(trim($row['jenjang'])), 'subdistrict' => trim($row['kecamatan'] ?? ''),
                        'ownership' => self::ownership($row['status'] ?? null) ?? ($previousSchools->get($row['npsn'])['ownership'] ?? null),
                    ];
                }
                // ASKA orders NPSN matches first, so fewer than ten proves this branch complete.
                if ($matching >= 10 && strlen($prefix) < 8) {
                    foreach (range(0, 9) as $digit) {
                        $pending[] = $prefix.$digit;
                    }
                }
            }
            if ($progress) {
                $progress($requests);
            }
        }
        $sd = $this->sdSchools(array_values($schools));
        if ($sd === []) {
            throw new RuntimeException('Daftar SD lengkap belum ditemukan di ASKA. Data sebelumnya tetap dipakai.');
        }
        $snapshot = [
            'source' => $url, 'synced_at' => now()->toIso8601String(), 'schools' => $sd,
            'portal_school_count' => count($schools), 'request_count' => $requests,
            'ownership_synced_at' => $previous['ownership_synced_at'] ?? null,
        ];
        $this->store($snapshot);

        return $snapshot;
    }

    public static function ownership(mixed $value): ?string
    {
        $value = is_string($value) ? strtolower(trim($value)) : null;

        return in_array($value, ['negeri', 'swasta'], true) ? $value : null;
    }

    public function importOwnership(array $records): int
    {
        $snapshot = $this->snapshot();
        if (! $snapshot['available'] || ! array_is_list($records)) {
            throw new RuntimeException('Sinkronkan direktori terlebih dahulu dan gunakan ekspor sekolah ASKA berbentuk daftar JSON.');
        }
        $statuses = [];
        foreach ($records as $row) {
            if (! is_array($row) || ! is_string($row['npsn'] ?? null) || ! ($value = self::ownership($row['status'] ?? null))) {
                continue;
            }
            if (isset($statuses[$row['npsn']]) && $statuses[$row['npsn']] !== $value) {
                throw new RuntimeException('Status sekolah ASKA bertentangan untuk NPSN yang sama.');
            }
            $statuses[$row['npsn']] = $value;
        }
        $matched = 0;
        foreach ($snapshot['schools'] as &$school) {
            if (isset($statuses[$school['npsn']])) {
                $school['ownership'] = $statuses[$school['npsn']];
                $matched++;
            }
        }
        unset($school);
        if ($matched === 0) {
            throw new RuntimeException('Tidak ada status SD ASKA yang cocok dengan NPSN pada direktori.');
        }
        unset($snapshot['available']);
        $snapshot['ownership_synced_at'] = now()->toIso8601String();
        $this->store($snapshot);

        return $matched;
    }

    private function sdSchools(array $schools): array
    {
        $corrections = config('aska.education_level_corrections', []);

        return collect($schools)->filter(function (array $school) use ($corrections): bool {
            $level = $corrections[$school['npsn']]['level'] ?? $school['jenjang'] ?? null;

            return $level === 'SD' && ! in_array($school['npsn'], config('aska.excluded_school_npsns', []), true);
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    private function store(array $snapshot): void
    {
        $path = Storage::disk('local')->path(self::PATH);
        File::ensureDirectoryExists(dirname($path), 0700);
        File::replace($path, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        chmod($path, 0600);
    }

    private function url(): string
    {
        return config('aska.school_directory_url');
    }
}
