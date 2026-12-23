# TOA — Try Out Adaptif

Operator hanya dapat login menggunakan akun Admin Sudin melalui integrasi SSO.
Lihat [konfigurasi dan alur SSO Admin Sudin](docs/ADMIN_SSO.md).

Platform try out adaptif berbasis Laravel 13 dan React/Inertia. Guru dapat mengelola kompetensi dan bank soal, membuat soal dengan bantuan AI, menyusun paket ujian fleksibel, serta melihat laporan hasil dan analisis butir.

> **Konteks proyek:** Produk aktif bernama **TOA**, singkatan dari **Try Out Adaptif**. Ikon corong pengeras suara menjadi identitas visual produk. Identifier merek lama yang masih ada pada migration, alias perintah, dan nama volume Docker dipertahankan hanya untuk kompatibilitas instalasi serta data production yang sudah ada.

AI hanya digunakan untuk pembuatan konten, review, chatbot belajar, dan ringkasan hasil. Alur ujian, autosave, timer, pemilihan soal, scoring, serta analisis kompetensi tetap berjalan deterministik tanpa menunggu provider AI.

## Daftar Isi

- [Fitur utama](#fitur-utama)
- [Arsitektur](#arsitektur)
- [Perilaku paket ujian](#perilaku-paket-ujian)
- [Menjalankan secara lokal](#menjalankan-secara-lokal)
- [Deploy production dengan Docker](#deploy-production-dengan-docker)
- [Konfigurasi environment](#konfigurasi-environment)
- [Operasional production](#operasional-production)
- [PC sebagai server aplikasi kedua](docs/SERVER_KEDUA_TOA.md)
- [Backup dan restore](#backup-dan-restore)
- [Deploy tanpa Docker](#deploy-tanpa-docker)
- [Keamanan](#keamanan)
- [Load test](#load-test)
- [Validasi](#validasi)

## Fitur Utama

- Multi-sekolah berdasarkan NPSN. Nama sementara dan kecamatan yang belum terisi dilengkapi dari direktori Admin Sudin saat pendaftaran dan setiap jam. Admin dapat mencoba ulang dari halaman Kecamatan Sekolah. Pencocokan memakai NPSN persis; data yang sudah diisi tidak ditimpa, dan gangguan sumber tidak menghapus data. Jalankan `php artisan schools:sync-admin-directory` untuk melengkapi data lama tanpa menunggu operator login SSO.
- Login siswa menggunakan NISN; akun baru dari operator memakai password yang ditentukan saat pembuatan akun. Akun siswa lama tetap kompatibel.
- Kolom **Akses login** pada Data Siswa memungkinkan operator memilih **Bebas login** atau satu sesi sekolah tertentu per siswa (paket, kelas, tanggal, dan jam WIB). Bawaan akun lama dan baru tetap bebas login. Pembatasan berlaku pada login NISN/email serta sesi yang sudah aktif; akses berakhir saat sesi pilihan selesai. Sesi lain tidak membuka akses. Jika sesi dibatalkan/dihapus, siswa tetap dibatasi sampai operator memilih sesi baru atau mengembalikan akses bebas.
- Data Siswa (`/school/students`) menyediakan filter nama/NISN, kelas, status akun, aktivitas perangkat (Online termasuk mengerjakan, Offline, atau Sedang mengerjakan), akses login, tanggal dan nomor sesi akses, riwayat login, serta progres try out. Filter sesi membaca sesi pembatasan login yang ditetapkan kepada siswa. Progres mencakup semua paket dan hanya pengerjaan yang tidak diarsipkan; satu siswa bisa memiliki beberapa status pada paket berbeda. Filter diterapkan manual melalui tombol, dapat di-reset, serta berlaku sebelum paginasi dan pada Pilih semua. Filter aktivitas menggunakan snapshot status yang sama dengan tabel, dengan pembacaan cache per batch tanpa mengambil soal/jawaban. Operator tetap hanya melihat siswa sekolahnya.
- Registrasi guru dengan persetujuan admin sekolah.
- Lima peran terpisah: admin, sub admin, operator sekolah, guru, dan siswa. Sub Admin dapat membaca data admin lintas sekolah tanpa akses ke soal draft maupun terbit, kunci jawaban, dan pembahasan; perubahan data ditolak secara bawaan. Operator mengelola data sekolah, melihat data siswa sesuai NPSN, serta mengklaim jadwal try out.
- Admin dan Sub Admin dapat membuka **Analisis Sekolah SD** (`/admin/school-follow-up`), mengikuti laporan Follow Up SD. Direktori SD aktif dari ASKA dicocokkan dengan NPSN persis, dengan sekolah demo dikeluarkan. Koreksi jenjang per NPSN yang sudah diperiksa pada referensi resmi berada di `config/aska.php`; koreksi juga diterapkan saat membaca snapshot lama, sehingga PAUD yang keliru diberi label SD di ASKA tidak masuk kembali setelah refresh. Terdaftar berarti memiliki operator TOA yang belum dihapus. Kekurangan kuota utama dihitung per paket dari siswa aktif kelas 6 dan seluruh booking tersimpan; kelebihan satu paket tidak menutup paket lain. Filter paket, kecamatan, nama/NPSN, progres, serta Negeri/Swasta (bawaan Semua) tersedia. Download PDF mengikuti filter yang sudah diterapkan dan halaman tabel aktif, dengan popup checklist progres; seluruh progres selain Lengkap dipilih secara bawaan. Teks ASKA Portal pada tindak lanjut PDF dapat diklik. Status sekolah memakai field ASKA, bukan perkiraan dari nama; untuk melengkapi status dari ekspor portal gunakan `php artisan schools:sync-aska-directory --ownership-from=/path/portal.json`. Pembaruan pencarian mempertahankan status terakhir bila API tidak mengirimkannya. Hanya Admin dapat memperbarui direktori melalui tombol halaman atau `php artisan schools:sync-aska-directory`; konfigurasi `ASKA_SCHOOL_DIRECTORY_URL` terpisah dari issuer SSO lokal. Pembaruan direktori tidak membuat akun sekolah TOA; jika sumber gagal, daftar lengkap sebelumnya tetap dipakai.
- CRUD mata pelajaran dengan alur klasifikasi `Mata Pelajaran → Kompetensi → Soal`.
- CRUD kompetensi sekolah dengan kompetensi global read-only.
- Bank soal pilihan tunggal, pilihan kompleks, isian singkat, menjodohkan, dan tabel kategori.
- Stimulus opsional dan bundle satu cerita untuk 2–4 soal.
- Versioning soal, approval, duplikasi, arsip, audit log, serta snapshot soal yang sudah digunakan.
- Impor soal melalui CSV/XLSX.
- Operator dapat membuat akun siswa manual atau mengimpor template Excel berisi nama, NISN, dan password. Jenjang kelas mengikuti sekolah secara otomatis.
- Halaman Siswa Sekolah menyediakan cetak kartu login untuk siswa terpilih atau satu halaman. Operator memasukkan password lama; sistem memeriksa kecocokannya tanpa mengubah akun. Kartu sekitar 9 × 5 cm memuat nama, NISN, password, sekolah, dan alamat login, dengan sekitar 10 kartu per lembar A4.
- Centang **Pilih semua siswa** untuk memilih seluruh siswa yang sesuai filter, termasuk halaman berikutnya. Pilihan tetap tersimpan saat berpindah halaman dan dikosongkan ketika filter berubah. Cetak kartu menggabungkan seluruh pilihan dalam satu pratinjau, dengan pemeriksaan password per 100 siswa.
- Admin melihat ketersediaan tanggal, jam sesi, dan sisa kuota langsung di **Jadwal Sekolah**. Tombol **Detail** pada setiap sesi membuka popup daftar sekolah, total kuota per sekolah, rincian paket, dan peserta yang sudah masuk.
- Pengambilan jadwal melalui popup; halaman Sesi Sekolah menampilkan paket, tanggal, kuota, dan peserta. Sesi yang masih berjalan dapat dipesan sampai sebelum jam berakhir.
- Siswa hanya dapat memulai Try Out Bersama saat sisa sesi minimal 30 menit. Jika kurang, daftar paket dan halaman persiapan menampilkan countdown ke jadwal berikutnya yang valid untuk sekolah dan paket yang sama; tanpa jadwal berikutnya, siswa diarahkan menghubungi operator. Countdown memakai waktu server dan memuat ulang halaman sekali saat sesi berikutnya dimulai. Pengerjaan yang sudah dimulai tetap mengikuti deadline semula.
- Operator mengambil sesi per paket dengan total kuota maksimal jumlah murid aktif pada kelas yang sesuai. Kuota seluruh sesi, termasuk yang sudah selesai, dihitung per sekolah dan paket. Jika belum ada murid aktif, tombol **Tambah murid** mengarah ke halaman Siswa Sekolah.
- Tambahan kuota peserta diajukan operator melalui halaman **Pengajuan Kuota** (`/schedules/quota-requests`), dengan alasan wajib dan bukti JPG/PNG/WebP/PDF opsional (maksimal 10 MB). Admin menyetujui jumlah yang sama, lebih kecil, atau lebih besar dari pengajuan, atau menolak dengan catatan. Kuota bertambah setelah disetujui dan tidak memesan sesi secara otomatis; kapasitas sesi global tetap berlaku. Bukti hanya dapat diunduh sekolah pengaju dan admin. Operator tidak dapat menghapus sesi yang sudah dimulai untuk mengembalikan kuota.
- Admin dan guru dapat mencoba paket dengan autosave, timer yang berlanjut saat refresh, nilai, dan pembahasan. Hasil coba terpisah dari riwayat siswa.
- Pembahasan siswa pada Try Out Bersama dikunci sampai jadwal rilis khusus (WIB) yang ditentukan, meskipun periode paket, sesi sekolah, atau batas waktu peserta belum selesai. Jika jadwal rilis dikosongkan, pembahasan menunggu akhir periode paket, sesi terakhir, dan batas waktu peserta. Jadwal dapat diatur saat membuat atau mengedit paket. Tombol **Rilis pembahasan sekarang** pada edit paket langsung menyimpan waktu server saat ini tanpa mengubah isi atau status publikasi paket. Jika akhir paket dan jadwal rilis belum ditentukan, pembahasan tetap terkunci. Sebelum rilis, server tidak mengirim stimulus, pilihan/kunci jawaban, pembahasan, atau rekomendasi terkait pada halaman hasil. Nilai total tetap tersedia; Try Out Reguler dan pratinjau staf tetap dapat ditinjau langsung.
- Paket terbit dapat dikembalikan ke draft dan diterbitkan ulang. Jadwal dan riwayat dipertahankan; pengerjaan yang sudah dimulai tetap dapat dilanjutkan.
- AI untuk variasi soal, soal cerita, review, chatbot privat siswa, dan ringkasan hasil.
- Paket manual, acak, komposisi per kompetensi, dan blueprint berdasarkan kompetensi, bentuk soal, serta kesulitan.
- Try Out Bersama memakai isi soal yang tercantum dalam paket terbit untuk semua siswa, termasuk snapshot soal dan bobot nilainya. Mode otomatis/komposisi hanya menyusun paket; urutan soal dan opsi tetap dapat diacak. Try Out Reguler dalam mode otomatis memilih soal personal saat siswa memulai, dengan prioritas soal yang paling jarang dikerjakan siswa tersebut.
- Pada Try Out Bersama, siswa dapat mulai selama sesi dan periode paket masih aktif. Waktu pengerjaan dihitung sejak siswa menekan Mulai dan berhenti saat durasi paket habis atau sesi berakhir, mana yang lebih dulu. Jika total kuota slot mencapai 1.200 peserta, siswa menekan Mulai sekali untuk masuk antrean. Ujian terbuka otomatis, dengan dua giliran mulai dijadwalkan per detik untuk slot yang sama. Minta sekolah masuk bergiliran sebelum sesi untuk menyebarkan beban login. Try Out Reguler tetap memakai durasi paket.
- Timer, autosave server, cadangan jawaban di `localStorage`, sinkronisasi ulang, navigasi nomor, dan opsi wajib menjawab semua soal.
- Scoring deterministik, peta kompetensi, rekomendasi latihan, event integritas, laporan, dan ekspor CSV.
- Analisis tingkat kesukaran, daya pembeda kelompok atas–bawah 27%, efektivitas pengecoh, dan reliabilitas KR-20.

Analisis butir otomatis ditandai valid setelah jumlah respons mencapai `ITEM_ANALYSIS_MIN_RESPONSES`, dengan nilai default 30 peserta.

## Arsitektur

Stack production yang disediakan repository:

| Komponen | Implementasi |
|---|---|
| Backend | PHP 8.3+ / Laravel 13 |
| Frontend | React 18, TypeScript, Inertia, Vite, Tailwind CSS |
| Database | PostgreSQL 17 |
| Cache/session/queue | Redis 7 melalui Predis |
| Web/HTTPS | Apache di container aplikasi, Caddy sebagai reverse proxy |
| AI | Driver `fake` atau Gemini |
| File publik | S3-compatible storage seperti Cloudflare R2, atau disk `public` |
| Background process | Laravel queue worker dan scheduler |

File deployment utama:

- `compose.yaml`: app, queue, scheduler, PostgreSQL, Redis, dan Caddy.
- `Dockerfile`: multi-stage Composer, Node/Vite, dan PHP Apache.
- `.env.docker.example`: template environment production.
- `docker/Caddyfile`: HTTPS dan security headers.
- `scripts/backup-postgres.sh`: backup PostgreSQL format custom.

Endpoint health check tersedia di `/up`.

## Perilaku Paket Ujian

Mode pemilihan soal:

| Mode | Perilaku |
|---|---|
| Dipilih guru | Semua siswa menerima soal yang dipilih guru. Urutan dapat diacak. |
| Acak sederhana | Try Out Bersama memakai set soal paket; Try Out Reguler memilih set personal saat siswa mulai. |
| Komposisi per kompetensi | Kuota kompetensi tetap. Try Out Bersama memakai set paket; set personal berlaku untuk Try Out Reguler. |
| Blueprint | Kompetensi, bentuk, kesulitan, dan kuota tetap. Try Out Bersama memakai set paket; set personal berlaku untuk Try Out Reguler. |

Untuk mode otomatis Try Out Reguler, setiap siswa memiliki set soal permanen di tabel `attempt_question`. Reload, logout, atau melanjutkan ujian tidak akan mengganti soal yang sudah diterima. Jika beberapa soal memiliki frekuensi pengerjaan sama, pemilihannya dilakukan secara acak.

## Menjalankan Secara Lokal

Prasyarat:

- PHP 8.3 atau lebih baru.
- Composer 2.
- Node.js 22 dan npm.
- Ekstensi PHP: `bcmath`, `curl`, `gd`, `intl`, `mbstring`, `pdo`, `sqlite3`, dan `zip`.

Instalasi:

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan storage:link
composer dev
```

Buka `http://127.0.0.1:8000`.

`composer dev` menjalankan web server, queue worker, log viewer, dan Vite. Untuk pengembangan tanpa biaya AI gunakan:

```dotenv
AI_DRIVER=fake
```

Akun staff hasil seeder:

- Admin: `admin@example.com` / `password`
- Operator: `operator@example.com` / `password`
- Guru: `guru@example.com` / `password`

Login siswa dilakukan dari pilihan **Siswa** menggunakan NISN 10 digit dan password yang diberikan operator. Sekolah dikenali dari akun siswa. Operator dapat membuat akun secara manual atau melalui template Excel pada halaman Siswa Sekolah; siswa juga dapat mendaftar lalu menunggu persetujuan operator. NISN tidak boleh didaftarkan pada lebih dari satu akun. Login admin dan Sub Admin TOA memakai pilihan **Guru**; operator memakai pilihan **Operator** melalui SSO Admin Sudin.

> Jangan menjalankan `php artisan migrate:fresh --seed` pada production karena seluruh data akan dihapus dan akun demo berpassword lemah akan dibuat ulang.

## Deploy Production dengan Docker

Docker Compose adalah jalur deployment yang direkomendasikan karena seluruh service dan ekstensi PHP sudah disiapkan.

### 1. Kebutuhan server

Minimum untuk pilot kecil:

- 2 vCPU.
- RAM 4 GB.
- SSD 30 GB.
- Ubuntu 22.04/24.04 atau distro Linux yang mendukung Docker.
- Docker Engine dengan plugin Docker Compose v2.
- Domain aktif yang mengarah ke IP server.
- Port TCP `80` dan `443`, serta UDP `443`, terbuka.

Untuk ujian serentak, kapasitas akhir harus ditentukan melalui load test. PostgreSQL dan Redis sebaiknya dipindahkan ke managed service atau server terpisah ketika beban meningkat.

### 2. Siapkan DNS dan firewall

Buat record `A`/`AAAA` domain, misalnya `toa.sekolah.id`, menuju server. Caddy baru dapat menerbitkan sertifikat TLS setelah DNS benar dan port 80/443 dapat diakses publik.

Contoh UFW:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw allow 443/udp
sudo ufw enable
```

PostgreSQL dan Redis tidak dipublikasikan oleh `compose.yaml`; jangan membuka port 5432 atau 6379 ke internet.

### 3. Ambil source code

```bash
sudo mkdir -p /opt/toa
sudo chown "$USER":"$USER" /opt/toa
git clone <URL_REPOSITORY> /opt/toa
cd /opt/toa
cp .env.docker.example .env.docker
chmod 600 .env.docker
```

Jika source dikirim sebagai arsip, ekstrak ke `/opt/toa` dan pastikan `compose.yaml`, `Dockerfile`, serta folder `docker/` tersedia.

### 4. Buat APP_KEY

```bash
printf 'base64:%s\n' "$(openssl rand -base64 32)"
```

Salin seluruh hasil, termasuk awalan `base64:`, ke `APP_KEY` pada `.env.docker`. Jangan mengubah `APP_KEY` setelah aplikasi memiliki data karena session dan data terenkripsi lama tidak dapat dibaca.

### 5. Isi environment production

Minimal ubah nilai berikut di `.env.docker`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://toa.sekolah.id
APP_DOMAIN=toa.sekolah.id
APP_KEY=base64:HASIL_GENERATE

DB_PASSWORD=PASSWORD_DATABASE_PANJANG_DAN_ACAK
POSTGRES_PASSWORD=PASSWORD_DATABASE_PANJANG_DAN_ACAK

AI_DRIVER=gemini
GEMINI_API_KEY=API_KEY_ANDA
```

`DB_PASSWORD` dan `POSTGRES_PASSWORD` harus sama untuk stack Compose bawaan. Gunakan secret berbeda untuk setiap environment.

Jika AI belum ingin diaktifkan:

```dotenv
AI_DRIVER=fake
```

Driver `fake` membuat data simulasi dan tidak mengirim request ke Gemini.

### 6. Validasi konfigurasi dan build

```bash
docker compose --env-file .env.docker config --quiet
docker compose build --pull
```

Jika build berhasil, mulai semua service:

```bash
docker compose up -d
docker compose ps
```

Container `app` otomatis menjalankan `php artisan migrate --force` sebelum Apache dimulai. Container `queue` dan `scheduler` baru berjalan setelah health check aplikasi berhasil.

### 7. Optimasi Laravel

```bash
docker compose exec app php artisan optimize
docker compose exec app php artisan storage:link
docker compose exec app php artisan about
```

`storage:link` diperlukan jika memakai `AI_IMAGE_DISK=public`. Untuk container production, object storage lebih aman karena file pada filesystem container tidak dirancang sebagai penyimpanan permanen.

### 8. Buat admin pertama

Jangan menggunakan seeder demo pada production. Buat sekolah dan admin melalui Tinker:

```bash
docker compose exec app php artisan tinker
```

Jalankan di dalam Tinker dan ganti seluruh nilai contoh:

```php
$school = App\Models\School::firstOrCreate(
    ['npsn' => '12345678'],
    ['name' => 'Nama Sekolah']
);

App\Models\User::updateOrCreate(
    ['email' => 'admin@sekolah.id'],
    [
        'school_id' => $school->id,
        'name' => 'Admin Sekolah',
        'password' => bcrypt('PASSWORD_ADMIN_YANG_KUAT'),
        'role' => App\Enums\UserRole::Admin,
        'is_active' => true,
        'approved_at' => now(),
        'email_verified_at' => now(),
    ]
);
```

Ketik `exit` untuk keluar. Admin kemudian dapat menyetujui akun guru melalui menu **Pengguna**.

Role **Sub Admin** (`sub_admin`) dapat dibuat atau ditetapkan oleh Admin melalui menu **Pengguna**, dengan sekolah opsional. Sub Admin melihat data lintas sekolah dan dapat menyetujui atau menolak pengajuan tambahan kuota peserta melalui menu Pengajuan Kuota. Catatan admin wajib diisi pada persetujuan maupun penolakan, dan identitas pemeriksa dicatat. Sub Admin aktif juga menerima notifikasi pengajuan baru. Perubahan data lainnya dan proses AI tetap dibatasi. Akun tetap dapat memperbarui profil/password sendiri, membaca notifikasi, dan keluar. Sub Admin tidak dapat mengakses Bank Soal, pembuatan/import soal, hasil generasi AI, detail/edit/pratinjau paket, maupun halaman pengerjaan dan hasil ujian yang memuat soal. Pembatasan berlaku untuk semua status soal dan tetap berlaku setelah jadwal rilis pembahasan. Rekap nilai tetap tersedia di Laporan; rincian butir soal dan analisis monitoring disembunyikan. Halaman baca tidak membuat ruang chat siswa atau memperbarui status proses AI untuk Sub Admin.

Izin perubahan tambahan dapat diberikan di `config/permissions.php` melalui `sub_admin_write_routes`, menggunakan nama route persis; izin bawaan hanya `schedules.quota.review`. Tinjau otorisasi controller dan cakupan data sebelum membuka suatu route. Middleware membatasi semua request perubahan, termasuk endpoint tanpa middleware role; pengecekan role asli tetap terpisah dari akses baca admin (`canReadAdminData()`). Sesuaikan kontrol halaman jika suatu fitur mendapat izin baru.

Tombol **Edit** pada menu **Pengguna** dapat mengubah nama, email, sekolah, dan peran; untuk murid tersedia NIS, kelas, dan email orang tua. Peran akun admin tetap dilindungi. Edit tidak mengubah password atau status persetujuan. Perubahan peran/sekolah memutus kaitan SSO lama; nama dan email operator dapat tersinkron ulang saat login Admin Sudin.

Menu **Pengguna** juga menyediakan **Tolak** untuk pendaftaran guru/operator yang menunggu dan **Hapus** untuk akun selain admin. Setelah konfirmasi, akun dikeluarkan dari daftar pengguna dan aksesnya dicabut; email/NIS dapat digunakan untuk mendaftar ulang dengan peran yang sesuai. Riwayat ujian, soal, dan aktivitas tetap tersimpan melalui arsip akun. Akun sendiri dan akun admin tidak dapat dihapus melalui menu ini.

### 9. Smoke test

```bash
curl -fsS https://toa.sekolah.id/up
docker compose exec app php artisan migrate:status
docker compose exec scheduler php artisan schedule:list
docker compose exec queue php artisan queue:failed
docker compose logs --tail=100 app grading queue scheduler caddy
```

Lanjutkan pemeriksaan browser:

1. Login admin.
2. Buat atau setujui satu guru.
3. Buat kompetensi dan satu soal draft.
4. Terbitkan soal dan buat paket ujian.
5. Login siswa dengan NPSN/NISN test.
6. Mulai ujian, simpan jawaban, submit, dan buka hasil.
7. Kirim satu chat AI jika Gemini aktif.

## Konfigurasi Environment

### Aplikasi

| Variable | Rekomendasi production |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | URL HTTPS tanpa slash di akhir |
| `APP_DOMAIN` | Host yang digunakan Caddy |
| `APP_TIMEZONE` | `Asia/Jakarta` |
| `LOG_CHANNEL` | `stderr` pada Docker |
| `LOG_LEVEL` | `info`, gunakan `warning` jika log terlalu ramai |

Jangan mengaktifkan `APP_DEBUG=true` pada server publik karena detail exception dan konfigurasi dapat terekspos.

### Database, Redis, session, dan queue

```dotenv
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=toa
DB_USERNAME=toa
DB_PASSWORD=secret

SESSION_DRIVER=redis
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_HOST=redis
REDIS_PORT=6379
REDIS_QUEUE_RETRY_AFTER=180
```

`REDIS_QUEUE_RETRY_AFTER` harus lebih besar daripada timeout worker (`120` detik pada `compose.yaml`) untuk mencegah job yang masih berjalan diambil ulang.

### Beban statistik saat sesi ramai

- Dashboard admin dan subadmin membuka akses cepat terlebih dahulu. Rekap wilayah dan ranking baru dimuat setelah **Tampilkan data** diklik.
- Rekap wilayah, ranking, ringkasan laporan, dan capaian kompetensi memakai cache bersama selama 120 detik. Analisis butir memakai cache 300 detik dan baru dihitung setelah **Tampilkan analisis butir** diklik. Waktu perhitungan rekap ditampilkan pada halaman.
- `AnalyticsCache` memakai atomic lock agar permintaan bersamaan tidak mengulang perhitungan yang sama. Selama penyegaran, pembaca lain dapat memakai salinan lama hingga satu periode cache tambahan. Jika salinan belum tersedia dan perhitungan lain masih berjalan setelah tiga detik, permintaan mendapat HTTP 503 dengan `Retry-After: 3`.
- Gunakan `CACHE_STORE=redis` yang sama untuk semua instance aplikasi. Snapshot menyimpan array dan nilai sederhana; cache tidak memerlukan izin deserialisasi model PHP. Jangan menghapus seluruh cache saat sesi berjalan karena itu juga menghapus data operasional lain dan membuat semua rekap perlu dihitung ulang.
- Laporan menunggu pemilihan paket, menampilkan maksimal 50 hasil peserta per halaman, dan menghitung ringkasan melalui agregasi SQL. **Cetak halaman / PDF** mencetak halaman aktif; **Ekspor CSV** tetap menyertakan seluruh peserta yang diizinkan dengan pembacaan bertahap 200 hasil.
- Cache ringkasan dan kompetensi laporan dipisahkan berdasarkan cakupan sekolah. Pembatasan konten Sub Admin diperiksa sebelum mengambil analisis butir dari cache.
- Ringkasan notifikasi disimpan per pengguna selama 30 detik. Pengiriman notifikasi database dan aksi baca melalui aplikasi menghapus cache pengguna tersebut. Tandai semua dibaca memakai satu pembaruan SQL.

### Pembatasan akses pada sesi padat 7–10 Desember 2026

`config/peak_traffic.php` membatasi role `sub_admin` dan `teacher` pada **7, 8, 9, dan 10 Desember 2026, pukul 06.30 sampai sebelum 12.30 WIB** (sesi 1–3). Admin utama, operator, dan siswa tetap diizinkan. Pembatasan berakhir setiap pukul 12.30, tidak mencakup sesi 4, dan tidak berulang pada bulan atau tahun lain.

Middleware memeriksa pembatasan setelah sesi dikenali, sebelum route model binding, controller, dan shared props Inertia. HTML yang ditolak memakai halaman statis tanpa aset eksternal atau polling; request JSON mendapat HTTP 423. Request Inertia diarahkan ke halaman statis. Login guru/subadmin ditolak sebelum pemeriksaan hash password dan penulisan sesi login. Logout juga ditutup selama periode pembatasan.

Aplikasi yang sudah memuat versi ini memakai waktu server untuk menghentikan halaman, navigasi Inertia, Axios, dan fetch pada awal periode. Pengguna membuka kembali TOA secara manual sesudah pembatasan berakhir. Pemeriksaan waktu browser berlangsung lokal tanpa request berkala. Request yang sudah terlanjur dikirim, tab dengan versi aplikasi lama, refresh manual, dan akses langsung tetap mencapai server untuk dikenali, lalu ditolak sebelum query halaman. Pembatasan berdasarkan role di aplikasi tidak dapat menjamin nol koneksi HTTP masuk.

### Prioritas ujian dan aset statis

Pada periode padat yang sama, ASKA siswa (halaman, kirim pesan, polling, dan latihan dari hasil ujian) dijeda; akses paket ujian, autosave, submit, hasil, serta pekerjaan penilaian tetap berjalan. Tab ASKA versi baru berhenti polling saat periode dimulai; tab tersembunyi tidak melakukan polling, dan request tidak ditumpuk jika respons sebelumnya belum selesai.

Semua enam jenis job AI memakai penundaan sampai 12.30 ditambah jeda acak 1–300 detik jika dibuat saat padat. Worker **default** juga berhenti sebelum mengambil job selama periode tersebut, sehingga job lama dan jumlah percobaan ulang tetap utuh. Worker **grading** berjalan terpisah tanpa penundaan ini. Gunakan dua worker terpisah sebagaimana `compose.yaml`; jangan menggabungkan `grading,default` dalam satu worker. Driver produksi tetap Redis; `PEAK_BACKGROUND_CONNECTION=redis` menjadi koneksi tahan lama untuk job AI tertunda jika driver default memakai `sync`. Balasan ASKA menggunakan dispatch antrean setelah commit, bukan proses AI di akhir respons HTTP.

Sinkronisasi direktori dan polling batch gambar dilewati saat padat. Sinkronisasi sekolah diulang pukul 12.35 WIB; polling gambar dilanjutkan pada jadwal lima menit berikutnya setelah periode berakhir. Pengambilan status gambar melalui halaman juga dijeda. Job atau request yang sudah berjalan sebelum periode dimulai tidak dibatalkan paksa.

Autosave mempertahankan batch lima soal dan cadangan browser. Jeda kecil acak menyebarkan pengiriman batch dan sinkronisasi akhir; **submit tetap langsung menunggu seluruh jawaban tersinkron** tanpa menunggu jeda autosave. Interval maksimum penyimpanan yang sudah ada tidak diperpanjang.

Image `toa-web` (target Docker `web`) membawa hasil frontend yang sama dengan image aplikasi. JavaScript, CSS, dan SVG hasil build diprakompresi sekali saat image dibangun. Caddy melayani `/build/assets/*` langsung dengan cache immutable satu tahun dan memakai gzip yang sudah tersedia, serta favicon dan robots dengan cache satu jam. `/storage/*` dibaca langsung dari `app_storage` yang dipasang read-only, hanya pada direktori publik `storage/app/public`; volume data lama dipertahankan. Konfigurasi mengikuti [file server Caddy](https://caddyserver.com/docs/caddyfile/directives/file_server). Aset yang tidak ditemukan mendapat 404 tanpa masuk Laravel. Route dinamis dan prioritas koneksi submit tetap diteruskan ke aplikasi.

Saat deploy, bangun **kedua image** dengan `docker compose build --pull`, lalu jalankan layanan sesuai prosedur backup dan Git di atas. Jangan hanya membangun image aplikasi karena Caddy juga membutuhkan aset frontend versi baru. Dockerfile tetap memakai target `app` sebagai hasil default untuk kompatibilitas perintah `docker build` yang sudah ada. Jumlah worker belum dinaikkan; pengujian beban dan penyesuaian kapasitas dilakukan terpisah setelah diminta.

### Cache paket soal antar-siswa pada komputer yang sama

Paket tetap (`selection_mode=manual`) disiapkan menjadi berkas terenkripsi sekali per versi. Startup aplikasi memperbarui cache konfigurasi, lalu menjalankan `php artisan exams:cache-packets` setelah migrasi dan sebelum menerima trafik. Jika persiapan gagal, aplikasi tetap berjalan memakai pemuatan biasa. Untuk menyiapkan ulang paket tertentu sebelum sesi, jalankan `php artisan exams:cache-packets --assessment=ID` (opsi dapat diulang). Revisi paket juga dapat dibuat sesuai kebutuhan dengan pengunci agar permintaan bersamaan tidak membangun versi yang sama berulang kali.

Login tidak mengunduh isi paket. Pada halaman persiapan, setelah pemeriksaan kelas, status terbit, periode, dan sesi sekolah, browser HTTPS memeriksa Cache Storage. Cache yang sesuai langsung dipakai; cache yang belum ada diisi dengan jeda acak 1,5–8 detik dan giliran unduhan dari server. `config/exam_packets.php` menyediakan delapan lease unduhan bersamaan yang kedaluwarsa setelah 45 detik. Browser membatalkan transfer setelah 20 detik dan mencoba giliran paling lama sekitar satu menit; pengguna dapat melanjutkan dengan pemuatan biasa bila persiapan gagal. Pembatasan lease mengatur klien aplikasi, bukan pengganti pengujian kapasitas atau pembatas koneksi jaringan.

Berkas `/storage/exam-packets/v1/<hash>.bin` dilayani Caddy langsung dari volume publik, tanpa PHP. Isinya hanya hasil presenter siswa (tanpa kunci jawaban, pembahasan, nilai, atau jawaban siswa) yang dienkripsi AES-256-GCM. Identitas konten, tag autentikasi, dan hash berkas diperiksa browser. Materi pembuka paket hanya dikirim melalui halaman persiapan/pengerjaan yang berizin dan memakai `private, no-store`; Cache Storage hanya menyimpan ciphertext. Browser menyimpan maksimal delapan versi selama sekitar 14 hari, termasuk setelah pergantian akun; Web Locks mencegah dua tab mengisi versi yang sama bersamaan.

Saat Mulai ditekan, server tetap memeriksa jadwal/kuota, memilih soal, membuat snapshot pengerjaan, dan memulai timer seperti sebelumnya. Klien yang mendukung cache menerima susunan ID soal/pilihan dan jawaban miliknya, lalu membuka berkas lokal. Urutan soal (termasuk kelompok cerita), pilihan, pasangan menjodohkan, dan kolom matriks tetap memakai ID pengerjaan sebagai seed. Label tampilan dapat berubah, tetapi ID untuk penyimpanan dan penilaian tetap sama. Waktu membuka cache dikurangi dari sisa waktu; cache tidak memperpanjang deadline.

Identitas versi berasal dari snapshot yang benar-benar digunakan. Perubahan isi atau tampilan yang dikirim ke siswa menghasilkan artefak baru; pengerjaan yang sudah dimulai tetap memakai snapshot lamanya. Pemilihan adaptif/acak yang memilih kumpulan soal berbeda tetap memakai alur sebelumnya. Browser tanpa Cache Storage/Web Crypto, protokol HTTP biasa, versi klien lama, atau permintaan fallback tetap menerima soal secara inline. `EXAM_PACKET_CACHE=false` menonaktifkan optimasi tanpa migrasi data. Berkas versi lama di server tidak dihapus otomatis agar pengerjaan yang belum selesai tetap bisa dilanjutkan.

### Gemini

```dotenv
AI_DRIVER=gemini
GEMINI_API_KEY=your-key
GEMINI_MODEL=gemini-3.1-flash-lite
GEMINI_IMAGE_MODEL=gemini-3.1-flash-lite-image
CLOUDFLARE_ACCOUNT_ID=your-cloudflare-account-id
CLOUDFLARE_AI_API_TOKEN=your-workers-ai-token
CLOUDFLARE_IMAGE_MODEL=@cf/black-forest-labs/flux-1-schnell
CLOUDFLARE_IMAGE_STEPS=4
AI_DAILY_QUESTION_LIMIT=50
AI_DAILY_STORY_LIMIT=10
AI_DAILY_IMAGE_LIMIT=20
AI_DAILY_CHAT_LIMIT=20
AI_CHAT_CONTEXT_MESSAGES=12
```

Untuk ilustrasi soal, aplikasi mencoba Cloudflare Workers AI terlebih dahulu agar memakai alokasi gratis harian. Jika kredensial belum tersedia, kuota habis, rate-limit, atau respons Cloudflare tidak valid, aplikasi otomatis memakai Gemini Image Batch sebagai fallback berbayar. Provider aktual dan estimasi biaya dicatat pada `ai_generations`.

Semua request AI dicatat di tabel `ai_generations`, termasuk model, status, token, estimasi biaya, dan error. Harga pada environment hanya dipakai untuk estimasi internal; sesuaikan ketika harga provider berubah.

Jalur ujian tidak memanggil Gemini. Gangguan provider AI tidak menghentikan timer, autosave, scoring, atau submit siswa.

### Object storage / Cloudflare R2

```dotenv
FILESYSTEM_DISK=s3
AI_IMAGE_DISK=s3
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=auto
AWS_BUCKET=toa-assets
AWS_ENDPOINT=https://ACCOUNT_ID.r2.cloudflarestorage.com
AWS_URL=https://assets.toa.sekolah.id
AWS_USE_PATH_STYLE_ENDPOINT=false
```

Gunakan bucket khusus, kredensial dengan izin minimum, custom domain HTTPS, versioning, dan lifecycle policy. Jangan memasukkan secret object storage ke source control.

### Email

Template production masih memakai `MAIL_MAILER=log`. Dengan konfigurasi tersebut, email reset password hanya masuk ke log dan tidak dikirim ke pengguna. Konfigurasikan SMTP sebelum fitur lupa password dipakai secara operasional.

## Operasional Production

### Deploy pembaruan

Untuk deployment lama yang masih berada di `/opt/tka-cerdas`, jangan ubah nama database atau volume secara manual. Sebelum deployment TOA pertama, buat backup dari instalasi lama:

```bash
cd /opt/tka-cerdas
./scripts/backup-postgres.sh /opt/backups/tka
docker compose down
git pull --ff-only
docker compose build --pull
docker compose run --rm app php artisan migrate --force
docker compose up -d --remove-orphans
docker compose exec app php artisan optimize
docker compose ps
curl -fsS https://toa.sekolah.id/up
```

Jangan menambahkan opsi `--volumes` pada perintah `down`. Source boleh tetap di direktori lama atau dipindahkan terencana ke `/opt/toa`. `compose.yaml` memakai nama project baru, tetapi secara eksplisit tetap menghubungkan volume lama agar data PostgreSQL, Redis, Caddy, dan storage tidak terputus.

Untuk deployment yang sudah memakai identitas TOA, jalankan backup terlebih dahulu, lalu:

```bash
cd /opt/toa
./scripts/backup-postgres.sh /opt/backups/toa
git pull --ff-only
docker compose build --pull
docker compose run --rm app php artisan migrate --force
docker compose up -d --remove-orphans
docker compose exec app php artisan optimize
docker compose ps
curl -fsS https://toa.sekolah.id/up
```

`queue` dan `scheduler` ikut dibuat ulang menggunakan image terbaru. Jangan menjalankan `migrate:fresh`, `db:wipe`, atau `--seed` pada production.

### Direktori analisis SD dari ASKA

Setelah instalasi pertama, isi snapshot direktori agar halaman Analisis Sekolah SD dapat menampilkan daftar sekolah:

```bash
docker compose exec --user www-data app php artisan schools:sync-aska-directory
```

Jalankan sebagai `www-data` agar snapshot dapat dibaca aplikasi web. Snapshot disimpan di volume storage dan dipertahankan pada deployment berikutnya. Sinkronisasi membaca seluruh cabang NPSN; kegagalan sementara dicoba ulang dan snapshot sebelumnya tetap dipakai jika pembaruan tidak selesai.

### Queue

Pembuatan variasi soal, soal cerita, chatbot, ringkasan hasil, dan proses AI lain membutuhkan container `queue`.

```bash
docker compose logs -f queue
docker compose exec queue php artisan queue:failed
docker compose exec queue php artisan queue:retry all
```

Periksa akar error sebelum menjalankan `queue:retry all`, terutama untuk kegagalan API key, kuota Gemini, atau payload invalid.

### Scheduler

Container `scheduler` menjalankan Laravel scheduler. Saat ini scheduler memeriksa batch ilustrasi AI setiap lima menit.

```bash
docker compose exec scheduler php artisan schedule:list
docker compose logs -f scheduler
```

Jangan menjalankan scheduler kedua dari cron host jika container `scheduler` aktif.

### Log dan status service

```bash
docker compose ps
docker compose stats
docker compose logs --since=30m app
docker compose logs --since=30m queue
docker compose logs --since=30m postgres redis caddy
```

Pantau minimal:

- HTTP 5xx dan waktu respons.
- CPU, RAM, disk, dan inode.
- koneksi serta ukuran database.
- panjang queue dan jumlah failed jobs.
- error rate Gemini dan pemakaian token.
- kapasitas Redis.
- keberhasilan backup dan restore test.

### Maintenance mode

Untuk perubahan yang tidak backward-compatible:

```bash
docker compose exec app php artisan down --retry=60
# deploy dan migrasi
docker compose exec app php artisan up
```

Pastikan perintah `up` tetap dijalankan jika proses deploy gagal.

## Backup dan Restore

Untuk mengarsipkan VPS yang akan dihentikan dan menyalin data ke beberapa komputer, ikuti [panduan backup server TOA](docs/BACKUP_SERVER_TOA.md). Panduan tersebut juga mencakup media unggahan dan kunci aplikasi.

### Backup PostgreSQL

```bash
mkdir -p /opt/backups/toa
./scripts/backup-postgres.sh /opt/backups/toa
```

Script menghasilkan PostgreSQL custom dump dengan permission `600`. Kirim hasil backup ke storage di luar VPS dan gunakan retensi, misalnya harian 7 hari, mingguan 4 minggu, dan bulanan 6 bulan.

Contoh cron host pukul 02.15:

```cron
15 2 * * * cd /opt/toa && ./scripts/backup-postgres.sh /opt/backups/toa >> /var/log/toa-backup.log 2>&1
```

### Uji restore

Restore bersifat destruktif. Lakukan pada database staging atau saat maintenance:

```bash
docker compose exec -T postgres pg_restore \
  --clean --if-exists \
  -U toa -d toa < /opt/backups/toa/toa-YYYY-MM-DD-HHMMSS.dump
```

Setelah restore:

```bash
docker compose exec app php artisan migrate --force
docker compose exec app php artisan optimize
```

Backup database tidak mencakup object storage. Aktifkan versioning/lifecycle pada R2 atau buat mekanisme backup terpisah.

### Rollback aplikasi

Rollback image/source tidak otomatis membatalkan migration. Prosedur aman:

1. Aktifkan maintenance mode.
2. Backup database saat ini.
3. Checkout tag/commit aplikasi sebelumnya.
4. Rebuild dan restart container.
5. Jika migration tidak backward-compatible, restore backup database yang sesuai.
6. Jalankan smoke test sebelum menonaktifkan maintenance mode.

## Deploy Tanpa Docker

Deployment native tetap memungkinkan dengan Nginx/Apache, PHP-FPM, PostgreSQL, Redis, Node.js hanya saat build, serta systemd/Supervisor.

### Dependensi PHP

Pasang PHP 8.3+ beserta ekstensi:

```text
bcmath curl gd intl mbstring opcache pcntl pdo_pgsql zip
```

Document root web server harus menunjuk ke `public/`, bukan root repository.

### Build release

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
chown -R www-data:www-data storage bootstrap/cache
```

Jangan menjalankan Vite development server pada production.

### Queue worker systemd

Contoh `/etc/systemd/system/toa-queue.service`:

```ini
[Unit]
Description=TOA Queue Worker
After=network.target postgresql.service redis-server.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/toa
ExecStart=/usr/bin/php artisan queue:work redis --sleep=1 --tries=2 --timeout=120 --max-time=3600
Restart=always
RestartSec=5
TimeoutStopSec=130

[Install]
WantedBy=multi-user.target
```

Aktifkan:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now toa-queue
```

Setelah setiap deploy jalankan `php artisan queue:restart`.

### Scheduler cron

```cron
* * * * * cd /var/www/toa && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Gunakan hanya satu scheduler aktif.

## Keamanan

Checklist minimum sebelum go-live:

- Gunakan HTTPS dan `APP_DEBUG=false`.
- Jangan commit `.env`, `.env.docker`, backup, API key, atau credential.
- Gunakan password kuat dan unik untuk database, admin, SMTP, object storage, dan provider AI.
- Batasi SSH menggunakan key, nonaktifkan password login, dan lakukan patch OS rutin.
- Jangan membuka PostgreSQL atau Redis ke internet.
- Simpan backup terenkripsi di lokasi berbeda dan uji restore berkala.
- Batasi akses bucket dan aktifkan versioning.
- Pantau audit log, failed jobs, dan aktivitas login.
- Jangan mengirim nama, NISN, NPSN, email, atau identitas siswa ke prompt AI.
- Gunakan akun dan data sintetis untuk staging/load test.

Akun siswa yang dibuat operator menggunakan NISN dan password, dengan password tersimpan sebagai hash. Akun lama yang belum memiliki kewajiban password tetap didukung; operator perlu mengelola akun dan memastikan data NISN benar. Login dibatasi percobaan berulang. NISN ganda pada data lama memerlukan perbaikan data sebelum akun dapat masuk.

Pendaftaran siswa mandiri masih meminta NPSN untuk menentukan sekolah dan memerlukan persetujuan operator. Admin perlu memeriksa sekolah placeholder yang dibuat melalui pendaftaran ini.

## Load Test

Install k6 pada mesin penguji terpisah. Buat akun sintetis:

```bash
docker compose exec app php artisan toa:load-users 69999999 --count=100 --grade=6 --force
```

Jalankan dari luar VPS:

```bash
k6 run \
  -e BASE_URL=https://toa.sekolah.id \
  -e TARGET_VUS=100 \
  tests/load/toa.js
```

Tambahkan `-e ASSESSMENT_ID=1` untuk menguji start/resume paket. Uji minimal login, daftar paket, start, pengambilan set soal personal, autosave, event integritas, submit, dan halaman hasil.

Jangan load test ke production saat ujian berlangsung.

Untuk menguji alur ujian lengkap, gunakan `tests/load/exam-session.js` pada aplikasi dan database pengujian terpisah. Skenario ini memeriksa login siswa, pemilihan soal, autosave berkala, pencatatan event, resume, submit, dan halaman hasil. `RAMP_SECONDS` mengatur penyebaran waktu masuk, sedangkan `HOLD_SECONDS` mempertahankan sesi hingga semua peserta menyelesaikan fase pengerjaan; submit dikirim pada akhir fase tersebut.

```bash
k6 run -e BASE_URL=http://127.0.0.1:18081 -e ASSESSMENT_ID=5 \
  -e TARGET_VUS=100 -e RAMP_SECONDS=30 -e HOLD_SECONDS=60 \
  -e ANSWER_INTERVAL=15 tests/load/exam-session.js
```

Siapkan akun sintetis aktif dan jadwal ujian yang sesuai di database pengujian terlebih dahulu. Login siswa menggunakan NPSN `SCHOOL_BASE_NPSN + ((VU - 1) % SCHOOL_COUNT)` dan NISN `NISN_BASE + VU`; default masing-masing `69999990`, `10`, dan `9000000000`. Gunakan `LOGIN_MODE=email` untuk akun `loadtest+0001@toa.invalid` dan seterusnya dari perintah `toa:load-users`. Skenario menggunakan endpoint batch dan versi jawaban; set `BATCH_AUTOSAVE=0` hanya untuk membandingkan endpoint lama. Untuk pola mengerjakan yang menyebar, gunakan `THINK_MIN_SECONDS=20 THINK_MAX_SECONDS=60`; navigasi memakai protokol Inertia seperti aplikasi. Uji lonjakan login/submit secara terpisah. Bukti penerimaan submit belum membuktikan penilaian selesai: periksa antrean sampai kosong dan status database setelah uji. Setiap putaran memerlukan attempt baru; hapus hanya attempt sintetis pada database pengujian, tanpa `TRUNCATE ... CASCADE`. Catat hasil per endpoint dan jangan menganggap keberhasilan HTTP saja sebagai bukti kapasitas aman.

Skenario gabungan `tests/load/school-session.js` memakai fixture sintetis dari `seed-school-session.php` pada database uji terpisah. Gunakan satu profil per putaran dan siapkan attempt sintetis baru sebelum profil berikutnya:

```bash
# Pola normal: batch terakhir tersebar 60–120 detik sebelum target submit masing-masing siswa.
k6 run -e WORKLOAD=/path/private/toa-workload.json -e BASE_URL=http://127.0.0.1:18085 \
  -e STUDENTS=1200 -e OPERATORS=57 -e RAMP_SECONDS=600 -e SUBMIT_AFTER_SECONDS=1400 \
  -e FINISH_MODE=normal -e SUBMIT_SPREAD_SECONDS=120 tests/load/school-session.js

# Stress fase akhir: batch terakhir memakai target waktu yang sama; submit tersebar 30 detik.
k6 run -e WORKLOAD=/path/private/toa-workload.json -e BASE_URL=http://127.0.0.1:18085 \
  -e STUDENTS=1200 -e OPERATORS=57 -e RAMP_SECONDS=600 -e SUBMIT_AFTER_SECONDS=1400 \
  -e FINISH_MODE=burst -e SUBMIT_SPREAD_SECONDS=30 tests/load/school-session.js
```

`SUBMIT_SPREAD_SECONDS=0` pada profil burst menguji submit serentak. Profil normal adalah simulasi protokol dengan variasi waktu selesai, bukan pengganti browser nyata selama 90 menit. Kelompok bawaan 12 siswa tetap memeriksa autosave timer 10 menit; hanya untuk smoke test singkat, gunakan `TIMER_GROUP_CANDIDATES=0`. `MONITOR_AFTER_SUBMIT_SECONDS` bawaan 180 mengatur berapa lama operator terus memantau setelah akhir target submit. `RESULT_WAIT_SECONDS` bawaan 600 membatasi waktu menunggu penilaian dan giliran hasil setelah tanda terima; alias lama `GRADING_WAIT_SECONDS` tetap didukung. Durasi maksimum skenario gabungan dihitung dari target submit, rentang submit, anggaran tunggu hasil, dan waktu pemantauan. Jika memakai `MAX_DURATION`, pastikan cukup untuk seluruh fase. Jalankan `npm run test:load` untuk memeriksa aturan profil dan kesesuaiannya dengan polling browser, tanpa mengirim trafik.

Kedua skrip alur ujian sekarang menunggu `status=submitted` **dan** `result_ready=true` sebelum membuka hasil. Ketika giliran sudah diketahui, jeda mengikuti `result_after_seconds`, dengan jitter seperti browser. `grading_success` hanya merekam penilaian yang teramati selesai; `result_admission_success` mencatat konfirmasi giliran, dan `result_page_success` mencatat halaman nilai ringan yang benar-benar termuat. Pada skenario gabungan, `students_graded`, `students_result_admitted`, dan `result_pages_loaded` adalah penghitung terpisah; masing-masing wajib sama dengan target siswa agar uji lulus. Metrik `grading_wait_ms` dan `result_admission_wait_ms` adalah waktu yang teramati klien, bukan pengganti timestamp audit database. Raw result menyimpan parameter profil dalam `workload`. Laporan lama 6 Desember tetap memakai definisi penghitung lama yang dijelaskan pada laporan tersebut.

Apache membatasi proses HTTP menjadi 32 worker (`TOA_HTTP_WORKERS`), agar lonjakan permintaan tidak membuka lebih banyak koneksi daripada kapasitas PostgreSQL. Caddy membatasi koneksi backend menjadi dua pool: 8 untuk penerimaan submit (`TOA_SUBMIT_HTTP_CONNECTIONS`) dan 24 untuk permintaan lain (`TOA_WEB_HTTP_CONNECTIONS`). Jumlah keduanya tidak boleh melebihi worker Apache. Halaman soal dan pengecekan hasil dengan demikian tidak menghabiskan seluruh jalur penerimaan submit. Backlog Apache 2.048 menjadi penyangga tambahan; koneksi backend ditutup setelah respons supaya worker PHP tidak menunggu koneksi idle. Worker penilaian dibatasi 0,5 CPU pada Compose untuk menyisakan CPU bagi penyimpanan jawaban. Batas ini bukan jaminan kapasitas peserta dan tetap memerlukan load test.

### Analisis monitoring sementara dinonaktifkan

`TOA_MONITORING_ANALYSIS_ENABLED=false` merupakan default. Panel analisis menampilkan Coming soon; statistik kompetensi, soal sulit, pratinjau analisis, serta hasil rekomendasi tidak dihitung atau dimuat saat monitoring dibuka atau di-refresh. Endpoint pembuatan analisis juga menolak permintaan selama fitur nonaktif. Data analisis yang sudah ada tetap disimpan.

Untuk memulihkan statistik ketika dibutuhkan, set `TOA_MONITORING_ANALYSIS_ENABLED=true` pada environment aplikasi, lalu recreate service aplikasi/worker dengan prosedur deployment dan jalankan `php artisan optimize`. Tombol pembuatan AI tetap mengikuti status Coming soon yang sudah ada. Perubahan environment ini tidak menghapus hasil ujian atau analisis lama.

### Beban monitoring dan status online

Tombol **Unduh Excel** pada halaman Monitoring mengekspor peserta, progres, nilai, serta status jawaban per soal untuk paket yang dipilih dalam format `.xlsx`. Operator hanya mendapat data sekolahnya; nilai sementara dan benar/salah tetap mengikuti aturan akses dan jadwal rilis monitoring. NISN disimpan sebagai teks agar angka nol di depan tetap utuh.

Monitoring diperbarui manual melalui tombol Refresh. Server menyimpan daftar paket beserta hitungan pengerjaan per sekolah serta snapshot matriks dan analisis per sekolah/paket selama 2 menit, sehingga muat ulang halaman, beberapa tab, dan operator lain pada sekolah yang sama memakai snapshot yang sama sampai masa berlakunya habis. Countdown tombol mengikuti sisa waktu dari server; hitungan habis tidak mengirim request. Snapshot yang kedaluwarsa hanya dibuat ulang ketika ada permintaan berikutnya, tanpa pekerjaan refresh terjadwal. Mengganti sekolah/paket memakai cache terpisah, dengan pemeriksaan akses sebelum membaca cache. Penghapusan riwayat dan permintaan analisis eksplisit membatalkan snapshot terkait. Akses halaman Monitoring dan Data Siswa juga dibatasi server 30 permintaan per menit per pengguna, terpisah untuk masing-masing halaman.

Halaman Data Siswa dan ikon refresh berbagi snapshot status per siswa selama 30 detik; muat ulang halaman tidak memaksa pembacaan ulang relasi pengerjaan selama snapshot masih berlaku. Tombol menampilkan sisa jeda dan tetap memerlukan klik manual setelah jeda berakhir. Snapshot dapat tertinggal sampai 30 detik untuk perubahan pengerjaan. Heartbeat baru, logout, pencabutan sesi, dan perubahan keaktifan akun menggantikan snapshot lama saat status berikutnya dibaca. Heartbeat siswa tetap sekitar 120–135 detik dengan jeda acak; tab tersembunyi tidak mengirim heartbeat dan pergantian visibilitas tidak melewati batas interval. Status online kedaluwarsa setelah 5 menit tanpa heartbeat. Pemeriksaan status tetap dibatasi akses sekolah dan 30 permintaan per menit; hasil menampilkan aktivitas perangkat terakhir, login terakhir, serta waktu pengecekan. Refresh membaca data yang diterima server, bukan memaksa perangkat siswa mengirim heartbeat baru.

Daftar paket memilih sesi yang sedang aktif berdasarkan waktu request, meski data jadwal berasal dari cache. Penghapusan riwayat membatalkan pula cache daftar paket sekolah terkait. Estimasi waktu penilaian berbagi cache 30 detik dengan lock agar hanya satu agregasi dijalankan ketika cache kedaluwarsa. Cache memakai lock untuk mencegah beberapa permintaan membangun snapshot yang sama secara bersamaan; permintaan yang tidak mendapat lock mengembalikan HTTP 429 dengan jeda percobaan ulang. Cache hanya berisi nilai JSON, tanpa model PHP yang diserialisasi. Tidak ada refresh otomatis ketika halaman tidak dibuka, ditutup, maupun ketika countdown habis. Selama ujian serentak, tunda generasi soal/gambar AI, impor massal, dan sinkronisasi besar secara operasional; worker penilaian tetap berjalan.

### Pemeriksaan ujian kedaluwarsa

Scheduler `attempts:submit-expired` tetap berjalan setiap menit. Database menyaring pengerjaan aktif yang `deadline_at`-nya sudah tercapai, dibantu indeks gabungan `status, deadline_at`. Data lama tanpa `deadline_at` tetap menggunakan waktu mulai ditambah durasi paket; PostgreSQL, SQLite, MySQL/MariaDB, dan SQL Server menyaringnya di database. Driver lain mempertahankan pemeriksaan PHP untuk data lama saja. Pengerjaan yang masih memiliki waktu tidak dimuat untuk diproses pada driver yang didukung, dan relasi jadwal yang tidak digunakan tidak ikut diambil. Pemrosesan per batch, antrean penilaian, dan pengecekan ulang kedaluwarsa sebelum pengiriman tetap dipertahankan. Migration indeks hanya menambah indeks tanpa mengubah jawaban atau data ujian.

### Keandalan autosave

Jawaban dicadangkan ke browser pada setiap perubahan. Autosave mengirim ketika 5 soal berbeda memiliki perubahan yang belum tersimpan atau 10 menit sejak perubahan pertama, mana yang lebih dulu. Mengubah soal yang sama tidak menambah hitungan dan tidak mengulang timer; usia perubahan disimpan dalam cadangan browser agar muat ulang tidak memulai ulang batas 10 menit. Tidak ada request autosave saat tidak ada perubahan. Menjelang waktu habis, sisa perubahan dikirim pada ambang acak 60–120 detik per halaman peserta agar tidak serentak; perubahan berikutnya menggunakan jeda singkat. Submit tetap menyinkronkan semua sisa jawaban. Autosave menggabungkan perubahan terbaru dan hanya menjalankan satu batch per peserta dalam satu waktu. Kegagalan sementara dicoba ulang dengan jeda meningkat dan variasi waktu; kiriman yang belum terkonfirmasi diulang sebelum perubahan berikutnya. Versi jawaban di server mencegah kiriman lama menimpa perubahan yang lebih baru. Tab ujian kedua dibuat hanya-baca pada browser yang mendukung Web Locks.

Submit menunggu perubahan yang belum tersimpan, lalu memeriksa versi jawaban dan mengunci jawaban dalam satu transaksi. Status `processing` serta waktu penerimaan disimpan sebelum memberi bukti penerimaan. Penilaian dijalankan worker `grading`; status berubah menjadi `submitted` setelah nilai selesai dihitung. Nilai yang masih diproses belum masuk rata-rata atau peringkat. Jawaban yang sudah terkonfirmasi tidak dikirim ulang satu per satu. Batas waktu server tetap berlaku: jawaban yang baru sampai setelah batas waktu tidak otomatis diterima. Jika ada cadangan yang belum terkonfirmasi saat ujian ditutup, cadangan dipertahankan dan dapat diunduh untuk pemeriksaan operator; cadangan browser bukan bukti jawaban sudah masuk dalam penilaian.

Jalankan migration penambahan `attempt_answers.version` dan bukti penerimaan penilaian sebelum memakai frontend baru. Compose menyediakan worker `grading` terpisah dari antrean AI. Untuk instalasi tanpa Docker, jalankan `php artisan queue:work --queue=grading --sleep=1 --tries=3 --timeout=60` di bawah process supervisor. Scheduler memulihkan pengiriman antrean yang terputus; setelah penyebab kegagalan diperbaiki, operator dapat menjalankan `php artisan attempts:retry-grading --failed`. Endpoint autosave lama tetap didukung. Setelah deploy, muat ulang halaman ujian agar memakai antrean baru. Perubahan ini meningkatkan keandalan penyimpanan; kapasitas peserta serentak tetap perlu diuji ulang.

### Bukti penerimaan, giliran hasil, dan rincian

Setelah submit JSON diterima, siswa langsung melihat bukti penerimaan dan boleh menutup halaman. Antrean `grading` tetap menghitung nilai secara terpisah. Ketika status penilaian sudah `submitted`, server menjadwalkan giliran awal membuka hasil, bawaan 4 giliran/detik secara global melalui `TOA_RESULT_RELEASES_PER_SECOND` (1–20). Angka ini merupakan pengaturan awal untuk diuji, bukan sertifikasi kapasitas. Waktu giliran disimpan di `attempts.result_available_at`; allocator memakai satu baris terkunci di `result_access_queues` dalam transaksi database. Refresh, tab lain, dan cache Redis yang dikosongkan tidak mengganti giliran. Pengaturan baru hanya memengaruhi interval reservasi berikutnya, tanpa memajukan tiket yang sudah diberikan.

Endpoint status mengembalikan status nilai dan `result_ready` secara terpisah. Browser baru membuka hasil setelah penilaian selesai dan giliran server siap; selama menunggu giliran yang sudah diketahui, pemeriksaan berikutnya dijadwalkan mengikuti waktu tersebut dengan sedikit jitter. Tab tersembunyi tidak mengirim pemeriksaan status, dan menutup halaman membatalkan timer/permintaan. URL hasil maupun rincian memeriksa giliran di server sehingga membuka URL langsung tidak melewati antrean.

`/attempts/{public_id}/result` menampilkan nilai dan status melalui allowlist tanpa memuat soal, jawaban, kompetensi, rekomendasi, atau menghitung jadwal rilis pembahasan. Rincian hanya dimuat melalui tombol **Lihat rincian hasil**, pada `/attempts/{public_id}/result/details`; seluruh pemeriksaan kepemilikan, role, snapshot soal, dan jadwal rilis pembahasan tetap berlaku. Klien submit lama tetap menerima redirect ke URL hasil yang sama. Batas akses server untuk status dan ringkasan adalah 30 permintaan/menit per pengguna; rincian 10/menit. Batas giliran mengatur pembukaan awal, bukan jumlah seluruh request per detik setelah giliran lewat.

Migration `2026_12_06_010000_add_result_access_queue` wajib dijalankan sebelum memakai image baru. Migration hanya menambah kolom nullable serta tabel allocator; jawaban, nilai, dan bukti penerimaan lama tetap disimpan. Hasil lama yang belum memiliki giliran mendapat jadwal pada akses berikutnya. Setelah deployment, ulangi load test alur akhir 1.200 siswa + 57 operator dengan pola browser nyata; hasil pengujian lama tidak membuktikan kapasitas setelah perubahan ini.

## Validasi

Klien ujian baru meminta bukti penerimaan JSON (`202` saat diproses atau `200` jika sudah dinilai), tanpa redirect untuk memuat halaman hasil setelah submit. Permintaan submit lama tetap didukung. Bukti mencakup ID ujian dan waktu penerimaan yang sudah tersimpan. Kegagalan jaringan, HTTP 408/429/5xx dicoba ulang maksimal enam kali dengan payload versi jawaban yang sama dan jeda acak meningkat. Cadangan browser baru dihapus setelah bukti valid diterima. Cek status nilai dimulai setelah 10–15 detik dan melambat hingga sekitar satu menit; refresh tidak mengulang penilaian.

Sebelum merge atau deploy:

```bash
composer test
npm run test:autosave
npm run test:submit
npm run build
./vendor/bin/pint --test
```

Pemeriksaan production setelah deploy:

```bash
curl -fsS https://toa.sekolah.id/up
docker compose exec app php artisan migrate:status
docker compose exec queue php artisan queue:failed
docker compose exec scheduler php artisan schedule:list
```

Deployment dianggap siap setelah migration selesai, health check sukses, queue dan scheduler aktif, login admin/siswa berhasil, autosave bekerja, serta backup telah diuji restore.

### Pengajuan try out ulang

Menu **Pelaksanaan → Try Out Ulang** tersedia untuk operator, admin, dan sub admin. Operator memilih paket yang sudah dikerjakan siswa sekolahnya, memilih satu atau banyak siswa (maksimal 500 per pengajuan), lalu mengisi alasan wajib. Bukti JPG/PNG/WebP/PDF maksimal 10 MB bersifat opsional dan disimpan privat.

Admin atau sub admin menyetujui seluruh siswa dalam pengajuan, atau menolak dengan catatan wajib. Pengajuan ganda untuk pengerjaan yang sama diblokir selama menunggu keputusan. Notifikasi dikirim kepada admin/sub admin saat pengajuan masuk dan kepada operator sekolah setelah keputusan.

Persetujuan mengarsipkan pengerjaan sebelumnya beserta jawaban, nilai, dan data terkait tanpa menghapusnya. Pengerjaan yang diarsipkan tidak masuk laporan aktif dan tidak dapat dilanjutkan melalui tautan lama. Siswa dapat memulai pengerjaan baru dengan tetap mengikuti periode paket, jadwal sekolah, dan kuota sesi yang berlaku; operator perlu memastikan jadwal tersedia. Arsip tersedia melalui model `Attempt::withoutGlobalScope('current')` dan terhubung ke pengajuan melalui `retake_request_students.attempt_id`. Migrasi `2026_12_06_000100_create_retake_requests.php` mempertahankan pengerjaan yang sudah ada; rollback ditolak jika arsip sudah terbentuk agar data tidak terhapus.

### Penyelarasan kandidat Try Out Bersama

Untuk instalasi lama, jalankan `php artisan assessments:sync-together-question-pools` untuk memeriksa, lalu tambahkan `--apply` setelah backup database untuk menyelaraskan daftar kandidat dengan soal paket saat ini. Perintah hanya memperbarui pengaturan kandidat Try Out Bersama, tanpa mengubah relasi soal paket, snapshot pengerjaan, jawaban, nilai, atau Try Out Reguler. Pengerjaan baru mengikuti soal paket yang diterbitkan; pengerjaan lama tetap memakai soal dan snapshot yang sudah diterimanya. Karena itu jumlah penerima tiap soal dalam analisis historis masih bisa berbeda.

### Download soal dan pembahasan PDF

Pada monitoring, **Download soal paket (PDF)** mengambil seluruh soal dari paket saat ini, berurutan sesuai paket, memakai snapshot terbit tanpa kunci jawaban atau pembahasan. Admin dapat mengunduh langsung; operator hanya dapat mengunduh paket terbit yang terkait sekolahnya setelah jadwal rilis pembahasan. Daftar kandidat dan soal historis dari siswa lain tidak menjadi sumber unduhan.

Pada rincian hasil siswa, **Download pembahasan (PDF)** memakai soal, jawaban, kunci, dan pembahasan dari pengerjaan siswa yang sudah diizinkan tampil, dengan urutan soal serta opsi yang sama seperti di halaman hasil. Ringkasan nilai dan pembahasan yang masih terkunci tidak menyediakan tombol unduh. PDF dibuat di browser, termasuk gambar stimulus dan semua jenis soal; soal panjang dilanjutkan ke halaman berikutnya. Gambar yang gagal dimuat menghentikan ekspor agar PDF tidak tersimpan dengan gambar hilang.

Dalam PDF soal maupun pembahasan, soal berurutan dengan stimulus identik dikelompokkan: stimulus ditampilkan sekali, diikuti seluruh soalnya sesuai urutan. Stimulus berbeda (termasuk gambar atau tata letaknya) tetap ditampilkan masing-masing. Paket Bahasa Indonesia 30 soal saat ini menjadi 10 kelompok bacaan, masing-masing 3 soal.

PDF pembahasan siswa diawali ringkasan nama, sekolah, skor/poin maksimal, capaian, dan ranking paket lintas sekolah. Ranking memakai peserta selesai yang aktif (arsip ujian ulang tidak dihitung), mengikuti nilai, durasi, dan nama seperti halaman ranking. Waktu pembaruan dicantumkan karena ranking dapat berubah; snapshot bersama diperbarui setiap dua menit, dengan hitung langsung untuk siswa yang baru selesai dan belum masuk snapshot.
