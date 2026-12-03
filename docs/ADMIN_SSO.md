# Login operator melalui Admin Sudin

Operator sekolah hanya dapat masuk ke TOA melalui akun yang sudah terdaftar di
`admin.sudindikju2.com`, tanpa registrasi atau password TOA baru. Login siswa,
guru, dan admin TOA yang sudah ada tetap tersedia.

Login password, pendaftaran langsung, reset password, dan penggantian password
TOA ditolak untuk operator, termasuk akun operator lama. Sesi operator harus
memiliki penanda login SSO yang sesuai dengan ID akun. Sesi/password remember-me
lama tanpa penanda tersebut dikeluarkan dan harus masuk ulang melalui Admin Sudin.
Saat SSO nonaktif atau server admin tidak tersedia, tidak ada fallback password
untuk operator. Aktifkan kedua sisi sebelum menerapkan kebijakan ini di produksi.

## Konfigurasi

Integrasi nonaktif secara bawaan. Pada environment server TOA:

```dotenv
ADMIN_SSO_ENABLED=true
ADMIN_SSO_ISSUER=https://admin.sudindikju2.com
ADMIN_SSO_CLIENT_SECRET=<secret-acak-bersama-minimal-32-karakter>
ADMIN_SSO_REDIRECT_URI=https://toa.sudindikju2.com/auth/sso/admin/callback
```

Pada environment server admin ASKA, gunakan secret yang sama:

```dotenv
TOA_SSO_ENABLED=1
TOA_SSO_CLIENT_SECRET=<secret-yang-sama>
TOA_SSO_START_URL=https://toa.sudindikju2.com/auth/sso/admin/redirect
TOA_SSO_REDIRECT_URI=https://toa.sudindikju2.com/auth/sso/admin/callback
```

Secret hanya boleh ada di kedua backend; jangan menggunakan variabel `VITE_*`
atau memasukkannya ke git, browser, atau URL. Kedua aplikasi tetap memakai
database, cookie, dan application key masing-masing. Gunakan cookie host-only
(`SESSION_DOMAIN=null`) dan secure cookie pada HTTPS production.

### Pengujian lokal

Jalankan ASKA pada `http://127.0.0.1:5002` dan TOA pada
`http://127.0.0.1:8000`. Untuk TOA gunakan:

```dotenv
APP_ENV=local
APP_URL=http://127.0.0.1:8000
ADMIN_SSO_ENABLED=true
ADMIN_SSO_ALLOW_LOCAL_HTTP=true
ADMIN_SSO_ISSUER=http://127.0.0.1:5002
ADMIN_SSO_CLIENT_SECRET=<secret-lokal-bersama>
ADMIN_SSO_REDIRECT_URI=http://127.0.0.1:8000/auth/sso/admin/callback
SESSION_COOKIE=toa_session
SESSION_SECURE_COOKIE=false
SESSION_DOMAIN=null
```

Pada ASKA set `TOA_SSO_ENABLED=1`, `TOA_SSO_ALLOW_LOCAL_HTTP=1`,
`TOA_SSO_ISSUER=http://127.0.0.1:5002`, start URL dan callback ke port 8000,
serta secret yang sama. Gunakan host `127.0.0.1` secara konsisten saat membuka
kedua aplikasi. TOA menerima HTTP hanya di environment `local` dengan opt-in
dan kedua URL pada host loopback; production tetap mewajibkan HTTPS.

Untuk pengujian dari perangkat lain dalam satu Wi-Fi, gunakan IP LAN komputer
pada semua URL kedua aplikasi. Isi `ADMIN_SSO_LOCAL_HTTP_HOSTS=<IP-LAN>` di TOA
dan `TOA_SSO_LOCAL_HTTP_HOSTS=<IP-LAN>` di Admin Sudin. Daftar ini dipisahkan koma
dan hanya berlaku bersama opt-in HTTP lokal. TOA tetap mensyaratkan environment
`local`; Admin Sudin mensyaratkan mode debug untuk host tambahan. Jalankan server
Admin Sudin dengan debugger interaktif dan reloader dimatikan, serta bind kedua
server ke `0.0.0.0`. Gunakan nama cookie sesi yang berbeda untuk kedua aplikasi.

Siapkan database lokal dengan `php artisan migrate`, lalu jalankan
`php artisan serve --host=127.0.0.1 --port=8000`. Setelah konfigurasi environment
berubah, jalankan `php artisan config:clear` dan restart proses ASKA/TOA.

### Deployment production

Perubahan menambahkan migration `external_identities`. Backup database sebelum
deployment, lalu jalankan alur deployment biasa dari git dengan migration dan
cache konfigurasi yang diperbarui:

```sh
php artisan migrate --force
php artisan optimize
```

Pada Docker gunakan `docker compose exec app` untuk menjalankan perintah artisan.
Deploy perubahan penyedia SSO pada repo admin juga, termasuk tabel kode SSO.
Jangan aktifkan menu produksi sebelum kedua sisi siap. Tidak ada akun lama yang
digabungkan atau diubah oleh migration.

## Alur

1. Menu TOA di portal admin membuka `/auth/sso/admin/redirect` di TOA.
   Tombol **Masuk dengan akun Admin Sudin** di halaman login TOA menggunakan
   endpoint yang sama. Endpoint ini menerima pengguna yang sudah login TOA,
   mengakhiri sesi TOA lama, lalu selalu menjalankan SSO ulang. Setelah berganti
   akun di Admin Sudin, cukup klik menu TOA di portal; tidak perlu logout TOA
   secara manual. Identitas sekolah mengikuti hasil pertukaran SSO baru.
   Jika pertukaran gagal, pengguna tetap keluar dari akun TOA lama dan mendapat
   pesan di halaman login. Membuka tab Dashboard TOA yang sudah ada saja tidak
   menjalankan SSO ulang; masuk kembali melalui menu portal untuk berganti akun.
2. TOA membuat state dan PKCE verifier acak di sesi, berlaku 10 menit. Browser
   diarahkan ke `/auth/sso/toa/authorize` di admin. Verifier dan secret tidak ikut URL.
3. Admin memeriksa akun sekolah yang disetujui dan NPSN, lalu mengarahkan kembali
   ke `/auth/sso/admin/callback` dengan kode sekali pakai (120 detik) dan state.
4. TOA mengonsumsi state, memeriksa kesesuaiannya, lalu menukar kode dari backend
   ke `/api/sso/toa/token` di admin melalui HTTPS, HTTP Basic `toa:secret`, dan PKCE.
   Timeout 10 detik; pertukaran tidak diulang otomatis dan tidak mengikuti redirect HTTP.
5. TOA memvalidasi issuer, audience `toa`, peran `operator`, subjek `dashboard:<id>`,
   email, dan NPSN string 8 digit. Profil operator serta sekolah yang belum ada
   dibuat otomatis dalam transaksi. NPSN dengan nol awal tetap utuh. Sekolah yang
   sudah ada dipakai dengan NPSN yang sama. Kecamatan ASKA dinormalkan, misalnya
   `CILINCING` menjadi `Cilincing`, lalu diperbarui di TOA.
   Nama sekolah mengikuti nama dari ASKA. Profil lengkap tersimpan pada
   `settings.admin_profile` dan ditampilkan di
   **Administrasi → Data Sekolah**, termasuk nama/NIP kepala sekolah, alamat,
   kelurahan/kecamatan, RT/RW/kode pos, koordinat/logo, kontak sekolah/operator,
   email/faksimile, jumlah siswa/inklusi/rombel/guru/staf/kursi kosong, website,
   dan kanal informasi. Hanya field profil yang diizinkan yang disalin; metadata
   lain dari ASKA tidak ikut masuk. NIP dan kode wilayah dipertahankan sebagai
   string agar nol awal tetap utuh. Jumlah siswa dari ASKA adalah data profil;
   tidak otomatis membuat akun siswa TOA atau mengubah statistik peserta ujian.
   Field alamat, nama/NIP kepala sekolah, dan telepon juga mengisi field profil
   TOA yang sudah ada. WhatsApp operator mengisi kontak admin jika masih kosong.
   Pengaturan TOA lain dipertahankan; nilai sumber yang kosong tidak menghapus
   isian alamat/kepala sekolah/telepon lokal. Profil disinkronkan pada setiap
   login SSO, termasuk sekolah yang sudah dibuat sebelum fitur ini tersedia.
   Bagian **Integrasi Admin Sudin** memperlihatkan ID sekolah sumber, status aktif
   yang diverifikasi saat login terakhir, dan waktu pembaruan profil ASKA dalam
   WIB. Timestamp sumber disimpan bersama `admin_profile_issuer`, terpisah dari
   waktu sinkronisasi TOA. Referensi ID/waktu sumber dicatat pada audit login.
   ID sumber tidak digunakan sebagai ID database TOA; pencocokan tetap dengan NPSN.
   `school.active=false` ditolak sebelum pembuatan atau pembaruan akun. ASKA juga
   memeriksa status aktif sebelum penerbitan dan penukaran kode. Field `source_id`,
   `active`, dan `source_updated_at` opsional untuk provider lama; terapkan kedua
   aplikasi untuk kontrol lengkap. Sesi yang sudah aktif mengikuti kebijakan sesi
   TOA dan tidak dicabut langsung ketika status berubah di ASKA.
6. Hubungan akun disimpan berdasarkan issuer + subject, bukan email. Login berikutnya
   memakai akun yang sama, memperbarui nama/email, dan memeriksa status aktif,
   persetujuan, peran operator, serta sekolah lokal. Sesi diregenerasi sebelum
   masuk dashboard, tanpa kode/state pada URL tujuan. Login dicatat pada audit log.

Jika email sudah dipakai akun TOA lain, proses dihentikan tanpa menggabungkan atau
menaikkan hak akses akun itu. Pengelola perlu memverifikasi kepemilikan sebelum
mengaitkan akun melalui proses administratif tersendiri. Fitur pengaitan akun lama
belum disediakan. Pergantian sekolah dan perubahan peran pada akun terhubung juga
memerlukan pemeriksaan pengelola; SSO tidak mengaktifkan kembali akun lokal yang
dinonaktifkan. Persetujuan dari admin mengizinkan profil operator baru dibuat
aktif, tetapi tidak dianggap verifikasi kepemilikan alamat email.

Ini pertukaran identitas satu kali sesuai kontrak admin, bukan implementasi
OAuth/OIDC lengkap. Tidak ada refresh token atau logout bersama. Sesi TOA yang
sudah terbit mengikuti masa berlaku sesi TOA; penonaktifan di admin diperiksa
saat login SSO berikutnya. Jangan merekam query callback, Authorization, verifier,
atau respons identitas pada access log, APM, maupun debug log. Jika memakai proxy
atau Apache, atur log callback untuk mencatat path tanpa query string dan hindari
merekam header Referer. Callback mengirim `Referrer-Policy: no-referrer` dan
`Cache-Control: no-store`; pertahankan header tersebut pada proxy.

## Verifikasi

```sh
php artisan test --compact --filter=AdminSsoTest
php artisan test --compact
npm run build
```

Uji pada browser setelah deployment: login sekolah A di admin → buka TOA → operator
masuk pada sekolah A. Tanpa logout TOA, ganti akun di Admin Sudin ke sekolah B,
lalu klik menu TOA di portal dan pastikan Dashboard menampilkan sekolah B.
Ulangi untuk akun yang sama dan pastikan tidak ada akun duplikat. Pastikan login
biasa tetap tersedia. Login yang gagal menampilkan
pesan pada halaman login TOA tanpa membocorkan kode atau detail server.

## Kelengkapan sekolah dari direktori Admin Sudin

TOA memakai endpoint publik `GET /portal/api/schools/search?q=<NPSN>` pada issuer Admin Sudin untuk melengkapi sekolah lama yang masih bernama `Sekolah NPSN ...` atau belum memiliki kecamatan. Hasil wajib memiliki NPSN yang sama persis. Nama yang sudah diisi serta kecamatan yang valid dipertahankan. API tidak memerlukan kode login atau kata sandi sekolah. Sinkronisasi hanya aktif bila integrasi Admin Sudin sudah dikonfigurasi.

Sinkronisasi berjalan saat sekolah dibuat melalui pendaftaran, setiap jam melalui scheduler, dan melalui tombol **Sinkronkan dari Admin Sudin** pada halaman admin Kecamatan Sekolah. Untuk perbaikan data lama jalankan `php artisan schools:sync-admin-directory`. Perubahan dicatat sebagai `school.synced_from_admin_directory`; gangguan API dan NPSN yang tidak ditemukan tidak mengubah data. Popup wajib melengkapi kecamatan tetap berlaku jika kecamatan belum tersedia dari sumber.
