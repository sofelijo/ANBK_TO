<?php

namespace App\Console\Commands;

use App\Services\AskaSchoolDirectory;
use App\Services\PeakTrafficAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class SyncAskaSchoolDirectory extends Command
{
    protected $signature = 'schools:sync-aska-directory {--ownership-from= : Ekspor JSON portal ASKA untuk status negeri/swasta}';

    protected $description = 'Ambil daftar lengkap SD aktif dari portal ASKA untuk analisis partisipasi TOA';

    public function handle(AskaSchoolDirectory $directory): int
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            $this->info('Pekerjaan non-ujian dijeda sampai pukul 12.30 WIB.');

            return self::SUCCESS;
        }

        try {
            if ($path = $this->option('ownership-from')) {
                $records = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
                $matched = $directory->importOwnership($records);
                $this->info("Status negeri/swasta {$matched} SD diperbarui dari ekspor ASKA.");

                return self::SUCCESS;
            }
            $snapshot = $directory->sync(function (int $requests): void {
                if ($requests % 20 === 0) {
                    $this->line("Membaca direktori ASKA: {$requests} permintaan.");
                }
            });
            $this->info(count($snapshot['schools']).' SD berhasil disinkronkan dari ASKA.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception instanceof \RuntimeException ? $exception->getMessage() : 'Sinkronisasi ASKA gagal. Data direktori sebelumnya tetap tersimpan.');

            return self::FAILURE;
        }
    }
}
