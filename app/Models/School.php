<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'npsn', 'subdistrict', 'timezone', 'settings'])]
class School extends Model
{
    use HasFactory;

    public const SUBDISTRICTS = [
        'Kelapa Gading',
        'Cilincing',
        'Koja',
    ];

    public const ADMIN_PROFILE_FIELDS = [
        'Integrasi Admin Sudin' => [
            'source_id' => 'ID sekolah sumber ASKA',
            'active' => 'Status aktif di ASKA',
            'source_updated_at' => 'Pembaruan profil terakhir di ASKA',
        ],
        'Identitas dan lokasi' => [
            'jenjang' => 'Jenjang', 'status' => 'Status sekolah', 'address' => 'Alamat',
            'village' => 'Kelurahan', 'subdistrict' => 'Kecamatan', 'rt' => 'RT', 'rw' => 'RW',
            'postal_code' => 'Kode pos', 'latitude' => 'Lintang', 'longitude' => 'Bujur',
            'gmaps_url' => 'Google Maps', 'logo_url' => 'Logo sekolah',
        ],
        'Kepala sekolah dan kontak' => [
            'headmaster_name' => 'Nama kepala sekolah', 'headmaster_nip' => 'NIP kepala sekolah',
            'school_phone' => 'Telepon sekolah', 'coordinator_phone' => 'Telepon operator',
            'cs_email' => 'Email sekolah', 'fax' => 'Faksimile',
        ],
        'Data sekolah' => [
            'student_count' => 'Jumlah siswa', 'inclusion_student_count' => 'Siswa inklusi',
            'rombel_count' => 'Rombongan belajar', 'teacher_count' => 'Jumlah guru',
            'staff_count' => 'Jumlah tenaga kependidikan', 'empty_seats' => 'Kursi kosong',
            'empty_seats_by_grade' => 'Kursi kosong per kelas',
        ],
        'Kanal informasi' => [
            'website' => 'Website', 'instagram' => 'Instagram', 'tiktok' => 'TikTok',
            'youtube' => 'YouTube', 'wa_channel' => 'Kanal WhatsApp', 'telegram' => 'Telegram',
        ],
    ];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
