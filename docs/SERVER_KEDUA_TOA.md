# Menyiapkan PC sebagai server aplikasi kedua TOA

Tujuannya membagi pekerjaan aplikasi pada satu domain TOA. VPS tetap menjadi pintu masuk HTTPS dan menyimpan PostgreSQL, Redis, dan file unggahan. PC menjalankan salinan aplikasi yang memakai layanan data yang sama melalui jaringan privat. Siswa tetap bisa melanjutkan ujian jika permintaan berikutnya berpindah server. Jika VPS mati, database dan domain ikut tidak tersedia. Cadangan data tetap mengikuti [panduan backup](../README.md#backup-dan-restore).

## Titik awal

- PC yang disiapkan adalah Core i5 generasi ke-11 dengan RAM 32 GB. Sistem operasi, IP privat, dan kualitas koneksinya perlu diperiksa saat mengakses PC. Linux dengan Docker direkomendasikan. Jika PC memakai Windows, verifikasi jaringan dari container Docker Desktop atau WSL, bukan hanya dari Windows.
- VPS TOA memakai Docker Compose di `/opt/toa` dengan Caddy, aplikasi, PostgreSQL, Redis, worker penilaian, dan scheduler. Instalasi saat ini menyimpan media di disk `public` pada VPS.
- Pada uji sebelumnya, antrean berhasil membawa 1.200 siswa masuk bersamaan. Uji berhenti saat submit dengan 202 dari 19.699 permintaan HTTP gagal. Angka itu adalah patokan untuk uji dua server, bukan kapasitas yang sudah disetujui. Lihat [laporan](../tests/load/results/2026-12-03-1200-with-queue.json).
- Panduan ini menyiapkan langkah kerja. PC dan VPS belum dihubungkan dalam konfigurasi dua server.

## 1. Siapkan jaringan privat dan lingkungan uji

1. Catat OS PC, ruang SSD, versi Docker, dan koneksi internet. Pakai kabel jaringan jika tersedia, nonaktifkan mode tidur saat pengujian, lalu periksa bahwa waktu kedua mesin tersinkronisasi.
2. Hubungkan VPS dan PC lewat satu jaringan privat terenkripsi, misalnya WireGuard atau Tailscale. Jika memakai Tailscale, jalankan `tailscale status` dan `tailscale ping NAMA-PEER` dari kedua sisi. Catat apakah koneksinya langsung atau lewat relay, serta latensi dan kestabilannya. [Panduan konektivitas Tailscale](https://tailscale.com/docs/reference/connection-types)
3. Buat jalur akses privat yang hanya mengizinkan VPS menuju port HTTP aplikasi PC, dan PC menuju PostgreSQL serta Redis uji di VPS. Bind port Docker secara eksplisit pada IP privat host, lalu uji dari perangkat yang diizinkan dan yang tidak diizinkan. Jangan membuka port database, Redis, atau aplikasi PC ke internet. Gunakan port dan network yang berbeda dari instalasi produksi. [Dokumentasi port Docker Compose](https://docs.docker.com/reference/compose-file/workload-spec/#ports)
4. Jalankan instance TOA uji di VPS dengan database, Redis, penyimpanan, kredensial, dan akun sintetis tersendiri. Caddy uji bisa diakses melalui tunnel dari mesin penguji. Untuk jalur antar mesin, uji akses dari dalam container. Akses dari host saja belum membuktikan container dapat menjangkau layanan.

## 2. Jalankan aplikasi saja di PC

Ambil commit yang sama di kedua mesin melalui Git. Gunakan image aplikasi yang sama jika arsitektur mendukung. Jika build dilakukan terpisah, pastikan konfigurasi build, versi aset Vite, dan manifest publik cocok. Perbedaan versi aset bisa membuat Inertia memuat ulang atau meminta file yang hanya tersedia pada satu mesin.

Buat file environment lokal khusus PC dengan permission terbatas. Isi `APP_KEY`, URL publik, pengaturan cookie, enkripsi sesi, prefix cache, serta pengaturan Redis database dan queue sesuai instance VPS yang dipakai. Arahkan host PostgreSQL dan Redis ke alamat privat VPS. Jangan commit file environment atau memindahkan kunci produksi ke lingkungan uji.

Contoh Compose mandiri PC. Simpan sebagai file lokal, bukan sebagai perubahan pada Compose utama:

```yaml
name: toa-web-pc
services:
  app:
    image: toa-app:pc-test
    build:
      context: .
    env_file: .env.pc
    command: ["apache2-foreground"]
    ports:
      - "${TOA_PC_VPN_IP}:8080:80"
    restart: unless-stopped
```

Ekspor `TOA_PC_VPN_IP` sebelum menjalankan `docker compose -f compose.pc.yaml config --quiet` dan `docker compose -f compose.pc.yaml up -d --build`. Jalankan migrasi terkoordinasi dari VPS saja. Pertahankan worker, scheduler, dan proses penilaian di VPS untuk uji pertama agar hasil dapat dibandingkan. Jangan jalankan seluruh `compose.yaml` produksi di PC karena akan membuat database terpisah.

Dari container PC, periksa `GET /up` dan koneksi baca ke PostgreSQL serta Redis. Dari container Caddy VPS, periksa bahwa endpoint privat PC bisa dijangkau. Setelah itu uji login melalui satu backend dan buka ujian melalui backend lain. Sesi, token CSRF, tiket Mulai, dan versi jawaban harus tetap dikenali.

## 3. Bagi hanya trafik ujian

Pertahankan satu DNS dan satu Caddy di VPS. Pada tahap awal, alihkan hanya halaman persiapan, permintaan Mulai, dan rute utama ujian. Login, pengelolaan soal, unggahan, aset build, serta `/storage/*` tetap dilayani VPS sehingga kedua aplikasi menampilkan file yang sama tanpa menyalin volume. Tempatkan konfigurasi berikut sebagai bagian dari blok situs Caddy uji, menggantikan baris `reverse_proxy app:80`. Ganti IP contoh dengan IP privat PC.

```caddyfile
@exam path_regexp exam ^/(assessments/[0-9]+/(prepare|start)|attempts/[0-9a-fA-F-]+(/(answers(/[0-9]+)?|events|submit|grading-status|result))?)$
route {
    reverse_proxy @exam app:80 100.64.0.20:8080 {
        lb_policy weighted_round_robin 4 1
        health_uri /up
        health_interval 5s
        health_timeout 2s
        fail_duration 15s
        max_fails 1
    }
    reverse_proxy app:80
}
```

Bobot awal 4:1 berarti sekitar satu dari lima permintaan ujian menuju PC saat kedua backend sehat. Gunakan log privat untuk memverifikasi pembagian dan memisahkan latensi tiap backend. Jangan mengaktifkan pengulangan otomatis untuk `POST` atau `PUT` di proxy. Respons yang terputus bisa terjadi sesudah transaksi tersimpan. [Panduan reverse proxy Caddy](https://caddyserver.com/docs/caddyfile/directives/reverse_proxy)

`/up` secara default memeriksa apakah aplikasi menjawab. Aktifkan `TOA_HEALTHCHECK_DATA_STORES=true` pada environment PC agar endpoint ini juga menjalankan `SELECT 1` ke PostgreSQL dan `PING` ke Redis. Kegagalan salah satu layanan menghasilkan HTTP 500 dengan pesan umum tanpa detail koneksi. Aktifkan sebelum menjadikan PC backend produksi. Batasi akses ke endpoint tersebut. Uji kondisi PC masih hidup tetapi akses databasenya putus. Caddy harus bisa mengeluarkan PC dari pembagian trafik. VPS sendiri bisa kembali melayani, tetapi hasil uji satu VPS menentukan berapa beban yang mampu ditanggung sewaktu PC gagal.

Batasi juga timeout koneksi PostgreSQL PC agar probe yang gagal tidak menahan worker terlalu lama. Pada konfigurasi Laravel yang memakai `DB_URL`, query `options%5B2%5D=2` menetapkan opsi PDO `ATTR_TIMEOUT` menjadi 2 detik. URL harus menggunakan host/port dan kredensial instance uji yang sama; encode username serta password sebagai komponen URL. Simpan URL hanya dalam environment privat. Uji batas waktu yang efektif dari container, bukan hanya nilai environment.

## 4. Uji sebelum dipakai di produksi

1. Bandingkan VPS saja dengan VPS + PC menggunakan data sintetis, commit, durasi, dan pola beban yang sama. Naikkan beban bertahap sampai 1.200 siswa dan pertahankan fase yang benar-benar tumpang tindih.
2. Ukur login, waktu antre, autosave, jumlah percobaan ulang, submit, dan penilaian otomatis saat timer habis. Gunakan alur browser atau model percobaan ulang yang sama. Cocokkan jawaban terakhir setiap siswa dengan database. Targetnya seluruh 1.200 ujian akhirnya dinilai dengan jawaban terakhir yang berhasil dikirim sebelum batas waktu.
3. Putus koneksi PC saat ujian sintetis berlangsung. Pastikan login tetap berlaku dan percobaan ulang penyimpanan dapat diterima VPS. Pantau HTTP 502, waktu simpan p95, CPU aplikasi dan PostgreSQL, latensi VPN, dan penggunaan upload PC.
4. Jika hasil dua server lebih baik dan simulasi gangguan lulus, rencanakan pemasangan di luar jam ujian. Rekonsiliasi perubahan yang belum di-commit di server. Ikuti [alur deploy](../README.md#deploy-pembaruan), termasuk backup, `git pull --ff-only`, dan verifikasi kesehatan. Batasi porsi PC terlebih dahulu dan naikkan setelah pengujian.

## 5. Kembalikan trafik ke VPS

Siapkan Caddyfile satu backend sebelum aktivasi. Bila PC bermasalah, hapus blok pembagian trafik atau kembalikan ke `reverse_proxy app:80`, validasi konfigurasi dan reload Caddy. Contoh untuk Compose VPS setelah mengembalikan file konfigurasi host:

```bash
docker compose exec -T caddy caddy validate --config - --adapter caddyfile < docker/Caddyfile
docker compose exec -T caddy caddy reload --config - --adapter caddyfile < docker/Caddyfile
```

Uji login dan autosave sintetis lewat domain publik, lalu hentikan aplikasi PC. PostgreSQL, Redis, dan volume produksi tetap digunakan sehingga perubahan trafik tidak memerlukan restore database.

Saat melanjutkan pekerjaan dari PC, buka halaman ini dan mulai dari langkah 1. Catat OS, hasil ping, versi commit, dan lingkungan yang dipakai. Simpan kata sandi, token VPN, dan kunci aplikasi di luar repo.
