<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\AdminSchoolDirectoryService;
use App\Services\PeakTrafficAccess;
use Illuminate\Console\Command;

class SyncAdminSchoolDirectory extends Command
{
    protected $signature = 'schools:sync-admin-directory';

    protected $description = 'Lengkapi nama dan kecamatan sekolah dari direktori Admin Sudin berdasarkan NPSN';

    public function handle(AdminSchoolDirectoryService $directory): int
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            $this->info('Pekerjaan non-ujian dijeda sampai pukul 12.30 WIB.');

            return self::SUCCESS;
        }

        $counts = [];
        School::query()->where(fn ($query) => $query->whereNull('subdistrict')
            ->orWhereNotIn('subdistrict', School::SUBDISTRICTS)->orWhere('name', 'like', 'Sekolah NPSN %')->orWhere('name', ''))
            ->orderBy('id')->chunkById(100, function ($schools) use ($directory, &$counts): void {
                foreach ($schools as $school) {
                    $status = $directory->sync($school);
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                }
            });
        foreach ($counts as $status => $count) {
            $this->line("{$status}: {$count}");
        }

        return isset($counts['unavailable']) ? self::FAILURE : self::SUCCESS;
    }
}
