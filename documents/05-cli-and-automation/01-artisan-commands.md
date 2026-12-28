# 01. Referensi Perintah Artisan CLI

Paket menyertakan kumpulan perintah Artisan CLI untuk administrasi, otomasi pemindaian, dan pemeliharaan server secara mandiri.

---

## 1. `pasax:install`

Wizard instalasi terpandu bilingual (Indonesia default / English via `--lang=en`): pilihan mode API-only (`--api-only`), tawaran dashboard Blade murni, cek kelengkapan lingkungan, tawaran migrasi langsung, dan saran langkah berikutnya beserta tautan dokumentasi.

Menginisialisasi paket, mempublikasikan konfigurasi, migrasi database, konfigurasi Nginx hardened WAF, serta menerapkan aturan **Apache `.htaccess` Hardened** di folder `public/`.

```bash
php artisan pasax:install [options]
```

### Mekanisme Pembaruan `.htaccess`:

- Jika `public/.htaccess` belum ada: installer membuat berkas baru dengan rewrite standar Laravel + blok proteksi hardening.
- Jika `public/.htaccess` sudah ada: installer membuat berkas backup otomatis (`.htaccess.backup-YYYYMMDD_HHMMSS`) dan menambahkan blok hardening keamanan di bagian bawah berkas tanpa merusak aturan kustom pengguna.
- Jika sudah terpasang: installer mendeteksi signature hardening dan tidak menduplikasi aturan.

### Mekanisme Penyematan Variabel `.env` & `.env.example`:

- Installer secara otomatis memeriksa apakah blok konfigurasi `PASAX_*` sudah ada di `.env` dan `.env.example`.
- Jika belum ada, installer menyematkan blok variabel lingkungan lengkap dengan komentar dokumentasi berbahasa Indonesia di akhir berkas.
- Opsi `--without-env` dapat digunakan untuk melewati langkah ini jika Anda ingin mengonfigurasi variabel lingkungan secara manual.

### Opsi:

- `--migrate`: Menjalankan migrasi database dan menyemai pengaturan bawaan ke `pasax_settings` secara otomatis (cocok untuk alur otomatis/CI).
- `--force`: Menimpa seluruh berkas konfigurasi, migrasi, `nginx.conf`, dan `public/.htaccess` dengan template bawaan.
- `--lang=`: Bahasa wizard (`id` | `en`).
- `--api-only`: Jalan pintas — API ya, Web tidak (inti + keamanan saja, tanpa halaman/dashboard).
- `--without-api`: Melewatkan pemasangan dukungan API.
- `--without-web`: Melewatkan pemasangan dashboard web.
- `--with-dashboard` / `--with-plain` / `--with-blade`: Dashboard Blade murni (semua aplikasi Laravel, tanpa dependensi frontend).
- `--without-nginx`: Melewatkan publikasi berkas `nginx.conf`.
- `--without-htaccess`: Melewatkan publikasi atau penambahan aturan pada `public/.htaccess`.
- `--with-htaccess`: Memaksa pembaruan berkas `public/.htaccess` dengan aturan hardening keamanan.
- `--without-env`: Melewatkan penyematan variabel konfigurasi ke berkas `.env` dan `.env.example`.

---

## 2. `pasax:scan-logs`

Memindai berkas log web server (Apache/Nginx) secara streaming, mendeteksi serangan yang ditolak di level web server, mengimpor ke tabel log keamanan, atau langsung memblokir IP penyerang zero-tolerance.

```bash
php artisan pasax:scan-logs [options]
```

### Opsi:

- `--file=*`: Berkas log yang diperiksa (dapat ditentukan lebih dari satu kali, misal: `--file=/var/log/nginx/access.log --file=/var/log/nginx/access.log.1`).
- `--ip=`: Memfilter analisis hanya untuk satu alamat IP penyerang tertentu.
- `--since=`: Membatasi baris sejak waktu tertentu (misal: `"2 days ago"` atau `"2026-10-01 00:00"`).
- `--until=`: Membatasi baris hingga waktu tertentu.
- `--min-level=`: Saring level ancaman minimal (`low`, `medium`, `high`, `critical`).
- `--top=20`: Jumlah IP penyerang teratas yang ditampilkan di tabel ringkasan.
- `--samples`: Menampilkan contoh URI request yang mencurigakan untuk setiap IP.
- `--json`: Mengeluarkan hasil analisis dalam format JSON murni (cocok untuk pipeline SIEM / alerting).
- `--import`: Menyimpan temuan ke tabel database `pasax_logs`.
- `--block`: Memblokir otomatis IP yang memicu signature zero-tolerance.
- `--dry-run`: Mode simulasi: menampilkan apa saja yang akan diblokir/diimpor tanpa mengubah data apa pun di database.

### Contoh Skenario:

```bash
# 1. Analisis cepat 24 jam terakhir tanpa ubah database
php artisan pasax:scan-logs --since="24 hours ago" --samples

# 2. Tangkap penyerang dan blokir langsung di database
php artisan pasax:scan-logs --since="6 hours ago" --import --block
```

---

## 3. `pasax:baseline`

Membuat, mengaudit, atau menghapus baseline hash SHA-256 integritas berkas aplikasi.

```bash
php artisan pasax:baseline [options]
```

### Opsi:

- _(tanpa opsi)_: Membuat baseline baru jika belum ada, atau menampilkan ringkasan baseline yang tersimpan.
- `--check`: Membandingkan kondisi berkas saat ini dengan baseline tanpa menulis apa pun ke disk (mode audit).
- `--prune`: Menghapus berkas baseline yang tersimpan di `storage/app/security-baseline.json`.
- `--force`: Membuat baseline baru dan menimpa baseline lama tanpa meminta konfirmasi interaktif.

### Contoh Output Audit:

```text
Baseline SHA-256 dibuat: 2026-10-01 10:00:00 (1.420 berkas)
Status Audit:
  - Berkas dimodifikasi : 0
  - Berkas hilang       : 0
  - Berkas baru         : 1 (public/uploads/backdoor.php) [PERINGATAN!]
```

---

## 4. `pasax:unblock-ip`

Membuka blokir alamat IP yang terkena karantina WAF. Berfungsi sebagai **Escape Hatch** darurat jika administrator tidak sengaja memblokir IP mereka sendiri.

```bash
php artisan pasax:unblock-ip [ip] [options]
```

### Argumen & Opsi:

- `ip`: Alamat IP yang ingin dibuka blokirnya (misal: `198.51.100.50`).
- `--all`: Membuka blokir seluruh IP yang sedang aktif sekaligus.
- `--list`: Menampilkan daftar seluruh IP yang sedang diblokir aktif saat ini.

### Contoh:

```bash
# Buka blokir satu IP
php artisan pasax:unblock-ip 198.51.100.50

# Lihat siapa saja yang sedang diblokir
php artisan pasax:unblock-ip --list

# Buka seluruh blokir saat insiden darurat
php artisan pasax:unblock-ip --all
```

---

## 5. `pasax:prune-logs`

Membersihkan riwayat log keamanan yang telah melewati batas retensi waktu.

```bash
php artisan pasax:prune-logs [options]
```

### Opsi:

- `--days=`: Mengesampingkan konfigurasi retensi hari (default: `PASAX_LOG_RETENTION_DAYS`, biasanya 90 hari).

### Contoh:

```bash
# Bersihkan log yang lebih tua dari 30 hari
php artisan pasax:prune-logs --days=30
```

---

## 6. `pasax:purge-injected-data`

Mendeteksi dan menghapus residu payload pentest atau injeksi yang tersimpan di dalam tabel aplikasi (misal `{{7*7}}`, `.htaccess`, `../../../public/`).

```bash
php artisan pasax:purge-injected-data [options]
```

### Opsi:

- _(tanpa `--force`)_: Menjalankan mode simulasi (hanya mendeteksi dan menampilkan daftar baris data yang tercemar tanpa menghapusnya).
- `--force`: Menghapus baris data tercemar yang ditemukan.
- `--marker=*`: Marker teks spesifik yang dicari (dapat diulang, default: canary pentest umum).
- `--model=*`: Membatasi pencarian pada model Eloquent tertentu.

---

## 7. `pasax:upgrade` (Alias: `pasax:upgrae`)

Memperbarui paket ke versi terbaru secara menyeluruh. Opsi `--force` menjalankan proses upgrade tanpa prompt, tanpa menimpa rute atau view yang sudah dikustomisasi. Gunakan `--sync-views` atau `--sync-routes` hanya jika Anda memang ingin menimpa berkas terpublish.

```bash
# Upgrade otomatis penuh (disarankan):
php artisan pasax:upgrade --force

# Alias resmi (bila typo):
php artisan pasax:upgrae --force

# Varian opsional:
php artisan pasax:upgrade --check
php artisan pasax:upgrade --force --no-composer --no-migrate
php artisan pasax:upgrade --force --clean-backups
```

### Opsi:

- `--check`: Hanya memeriksa ketersediaan versi terbaru tanpa mengubah berkas apa pun.
- `--force`: Jalankan pembaruan menyeluruh otomatis: cek versi, composer update, deteksi & jalankan migrasi baru, sisipkan konfigurasi baru ke `config/pasax.php`, sinkronkan Blade views & rute, bersihkan berkas usang, dan clear cache.
- `--no-composer`: Lewati `composer update` (sinkronisasi aset lokal saja).
- `--no-migrate`: Lewati eksekusi `php artisan migrate`.
- `--no-backup`: Timpa langsung berkas tampilan/rute tanpa membuat arsip cadangan `*.backup-*`.
- `--clean-backups`: Pangkas dan bersihkan seluruh arsip cadangan lama (`*.backup-*`).
- `--sync-routes` / `--sync-views`: Sinkronkan rute atau tampilan Blade secara spesifik.

---

## 8. `pasax:uninstall`

Mencopot seluruh jejak paket dari aplikasi host tanpa merusaknya: menghapus 8 tabel Pasax (+ record migrasinya), rute publikasi, middleware, trait User, variabel `PASAX_*`, mengembalikan `.htaccess` dari cadangan, menghapus berkas publikasi, dan menjalankan `composer remove`.

```bash
php artisan pasax:uninstall --force
```

### Opsi:

- `--force`: Jalankan tanpa konfirmasi interaktif.
- `--keep-tables`: Pertahankan tabel database.
- `--keep-env`: Pertahankan variabel `.env`.

---

## 9. `pasax:secret`

Membuat atau membuat ulang `PASAX_DASHBOARD_SECRET` pada berkas `.env`. Rahasia ini menandatangani token URL dashboard acak per aplikasi; `.env.example` sengaja dibiarkan kosong agar nilai rahasia tidak ikut ter-commit.

Jalankan sekali setelah deploy atau `git clone` di server baru, lalu bersihkan cache konfigurasi:

```bash
php artisan pasax:secret
php artisan config:clear
```

### Opsi:

- `--force`: Buat ulang (regenerate) meskipun secret sudah terisi. Token dashboard lama otomatis ditandatangani ulang saat pengguna membuka `/pasax` (tidak ada 404).
- `--show`: Tampilkan nilai secret aktif di keluaran terminal.
- `--path=`: Berkas env tujuan selain `.env` (mis. `.env.production`).

---

## 10. `pasax:deploy`

Perintah satu langkah untuk otomasi deployment di server VPS / produksi atau dalam pipeline CI/CD.

Perintah ini dirancang agar **aman dijalankan berulang kali (idempotent)** dan **hanya berfokus pada tabel khusus paket Pasax** (`pasax_*`), sehingga tidak akan menduplikasi data (_no double data_) dan sama sekali tidak menyentuh tabel pengguna (`users`) atau data aplikasi utama Anda.

```bash
php artisan pasax:deploy [options]
```

### Alur Eksekusi Otomatis:

1. **Memastikan `PASAX_DASHBOARD_SECRET`**:
   - Membaca berkas `.env` dan memastikan baris `PASAX_DASHBOARD_SECRET` terisi string rahasia 48 karakter acak kriptografis.
   - Jika sudah terisi, nilai dipertahankan agar token sesi aktif tidak terputus (kecuali diberikan `--force-secret`).
   - Memastikan berkas `.env.example` memiliki baris kosong `PASAX_DASHBOARD_SECRET=` agar aman saat di-clone ke server lain.
2. **Sinkronisasi Migrasi Khusus Pasax**:
   - Mempublikasikan berkas migrasi paket dan mengeksekusi `migrate --force`.
3. **Seeder Pengaturan Bawaan (`PasaxDefaultSettingsSeeder`)**:
   - Menanam pengaturan keamanan bawaan ke tabel `pasax_settings` secara aman tanpa menduplikasi data.
4. **Pembersihan Cache Framework**:
   - Menjalankan penyegaran cache framework (`config:clear`, `route:clear`, `view:clear`) dan membersihkan cache versi paket.

### Opsi:

- _(tanpa opsi)_: Deployment standar aman (cek secret, migrasi pasax, seeder bawaan tanpa duplikasi data, dan bersihkan cache).
- `--reset-settings`: Menyetel ulang seluruh pengaturan di tabel `pasax_settings` kembali ke nilai bawaan pabrik tanpa menghapus riwayat log atau blokir.
- `--reset-tables`: Mengosongkan (_truncate/delete_) seluruh tabel khusus paket Pasax untuk memulai status bersih di VPS, **tetap membiarkan tabel host seperti `users` 100% aman**.
- `--force-secret`: Memaksa membuat ulang nilai `PASAX_DASHBOARD_SECRET` di berkas `.env`.
- `--no-migrate`: Melewati eksekusi migrasi database (misalnya jika migrasi dijalankan terpisah di alur CI/CD).
- `--no-cache-clear`: Melewati pembersihan cache framework.
- `--force`: Menjalankan proses tanpa meminta konfirmasi interaktif (wajib untuk script otomatis / CI/CD).
- `--env-path=`: Menentukan lokasi berkas `.env` khusus (default: `.env`).

---

## 11. `pasax:sentinel`

Perintah utilitas diagnostik untuk menguji dan memantau konektivitas socket Unix domain ke daemon host Linux **Pasax Sentinel** (`pasax-sentinel`), serta menguji instruksi delegasi pemblokiran IP ke kernel firewall (`nftables` / `iptables`).

```bash
php artisan pasax:sentinel [options]
```

### Opsi:

- `--ping`: Mengirim probe ping ke socket daemon (`/run/pasax/agent.sock` atau `/tmp/pasax/agent.sock`) untuk memastikan koneksi IPC aktif (< 0.2ms).
- `--status`: Menampilkan ringkasan status daemon Sentinel, waktu aktif (uptime), versi daemon, dan jumlah aturan firewall kernel yang sedang aktif.
- `--block=IP`: Menguji instruksi pemblokiran alamat IP langsung ke kernel firewall host melalui daemon Sentinel.
- `--unblock=IP`: Menguji pencabutan blokir alamat IP dari kernel firewall host melalui daemon Sentinel.

### Contoh:

```bash
# Uji koneksi IPC ke daemon Sentinel
php artisan pasax:sentinel --ping

# Cek status runtime Sentinel & firewall kernel
php artisan pasax:sentinel --status

# Uji blokir langsung ke nftables/iptables
php artisan pasax:sentinel --block=198.51.100.99
```
