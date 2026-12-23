# Arsip server dan pemulihan lokal TOA

Panduan ini untuk menyalin data TOA sebelum VPS dihentikan. Jalankan dari setiap komputer yang membutuhkan salinan mandiri. Backup terdiri dari dump PostgreSQL, arsip `storage/app/public` dan `storage/app/private`, serta `.env.docker` yang memuat `APP_KEY` dan rahasia aplikasi. Ketiganya harus disimpan bersama. Redis, cache, dan sertifikat Caddy tidak diperlukan untuk membuka data historis.

## 1. Buat backup di server

Pastikan SSH menuju VPS TOA dan direktori `/opt/toa` tersedia. Gunakan alamat dan kunci SSH milik perangkat masing-masing; jangan simpan kunci dalam repo.

```bash
ssh <user>@<host> '
  set -euo pipefail
  cd /opt/toa
  stamp=$(date -u +%Y%m%dT%H%M%SZ)
  install -d -m 700 /opt/backups/toa
  ./scripts/backup-postgres.sh /opt/backups/toa
  docker compose exec -T app tar -C /var/www/html/storage/app -czf - public private > "/opt/backups/toa/toa-storage-${stamp}.tar.gz"
  chmod 600 "/opt/backups/toa/toa-storage-${stamp}.tar.gz"
  cp .env.docker "/opt/backups/toa/toa-env-${stamp}.docker"
  chmod 600 "/opt/backups/toa/toa-env-${stamp}.docker"
  ls -lh "/opt/backups/toa/toa-storage-${stamp}.tar.gz" "/opt/backups/toa/toa-env-${stamp}.docker"
'
```

Dump terbaru bernama `toa-YYYY-MM-DD-HHMMSS.dump`. Catat **nama persis** ketiga berkas dari perintah tersebut. Jika aplikasi masih digunakan, hindari perubahan unggahan selama pembuatan arsip agar database dan media sesuai.

## 2. Salin dan periksa di setiap komputer

Jalankan di komputer tujuan, dari root repo. Ganti nama berkas dengan hasil langkah 1. Direktori `backups/` diabaikan Git; jangan commit atau kirim ketiga berkas ini ke repo.

```bash
mkdir -p backups/toa
chmod 700 backups backups/toa
scp <user>@<host>:/opt/backups/toa/toa-YYYY-MM-DD-HHMMSS.dump backups/toa/
scp <user>@<host>:/opt/backups/toa/toa-storage-YYYYMMDDTHHMMSSZ.tar.gz backups/toa/
scp <user>@<host>:/opt/backups/toa/toa-env-YYYYMMDDTHHMMSSZ.docker backups/toa/
chmod 600 backups/toa/*
pg_restore --list backups/toa/toa-YYYY-MM-DD-HHMMSS.dump >/dev/null
tar -tzf backups/toa/toa-storage-YYYYMMDDTHHMMSSZ.tar.gz >/dev/null
shasum -a 256 backups/toa/* > backups/toa/SHA256SUMS
```

Gunakan `pg_restore` versi PostgreSQL 17 atau lebih baru. Di server jalankan `sha256sum` atas tiga berkas yang sama, lalu bandingkan setiap hash dengan `SHA256SUMS` lokal. Bandingkan juga checksum pada setiap perangkat agar salinannya sama. Simpan salinan kedua pada media eksternal terenkripsi sebelum VPS berakhir. File environment berisi kata sandi dan kunci enkripsi; batasi aksesnya.

## 3. Pulihkan ke aplikasi lokal

Gunakan PostgreSQL 17 atau lebih baru yang berjalan di komputer lokal. Buat database kosong `toa` dan pengguna lokal yang berhak memilikinya. Sesuaikan perintah berikut dengan pengguna PostgreSQL setempat. Matikan aplikasi dan worker lokal sebelum mengganti database.

```bash
createdb -O <db_user> toa
pg_restore --exit-on-error --no-owner --no-acl -U <db_user> -d toa backups/toa/toa-YYYY-MM-DD-HHMMSS.dump
tar -xzf backups/toa/toa-storage-YYYYMMDDTHHMMSSZ.tar.gz -C storage/app
```

Atur `.env` lokal: `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT` sesuai PostgreSQL lokal, `DB_DATABASE=toa`, `DB_USERNAME` dan `DB_PASSWORD` sesuai pengguna lokal. Salin **hanya nilai `APP_KEY`** dari arsip environment server ke `.env` lokal; jangan menimpa `APP_URL` lokal dengan domain VPS. Jalankan `php artisan optimize:clear` lalu `php artisan migrate:status` dan buka aplikasi lokal untuk memeriksa data. Pengaturan SSO dan layanan luar dapat dinonaktifkan bila server terkait sudah tidak tersedia.

Setelah pemulihan terverifikasi, hapus database lokal lama yang tidak lagi digunakan. Jangan menghapus dump, arsip media, atau environment backup. Ketika memulihkan ulang, buat database kosong baru; `pg_restore --clean` pada database yang masih digunakan dapat menghilangkan data.

### Instalasi pada Mac ini

Salinan PostgreSQL 18 khusus TOA berada di `~/Library/Application Support/TOA/postgres` dan memakai port `55432`, agar terpisah dari PostgreSQL lain. Setelah restart komputer, jalankan:

```bash
/Library/PostgreSQL/18/bin/pg_ctl -D "$HOME/Library/Application Support/TOA/postgres" -l "$HOME/Library/Application Support/TOA/postgres.log" -o '-h 127.0.0.1 -p 55432' start
```

`.env` di Mac ini sudah menunjuk ke database tersebut. Setelah PHP tersedia, jalankan `php artisan serve --host=127.0.0.1` dari root repo, lalu buka URL lokal yang ditampilkan. Database dan berkas hasil restore tetap tersedia tanpa VPS.
