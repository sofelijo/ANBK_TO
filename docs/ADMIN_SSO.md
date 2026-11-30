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
   endpoint yang sama. Pengguna yang sudah login TOA perlu logout untuk berganti akun.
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
   sudah ada dipakai tanpa menimpa nama atau pengaturannya.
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

Uji pada browser setelah deployment: login sekolah di admin → buka TOA → operator
masuk pada sekolah yang sesuai. Logout TOA, lalu ulangi dan pastikan tidak ada
akun duplikat. Pastikan login biasa tetap tersedia. Login yang gagal menampilkan
pesan pada halaman login TOA tanpa membocorkan kode atau detail server.
