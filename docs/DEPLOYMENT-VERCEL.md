# Deployment DelLearn LMS ke Vercel (Container FrankenPHP)

Panduan ini menjelaskan cara menjalankan DelLearn secara online di Vercel **tanpa XAMPP**.
Bahasa dibuat sederhana. Ikuti urutannya dari atas ke bawah.

> **Status saat dokumen ini ditulis:** konfigurasi sudah disiapkan dan diuji di komputer lokal
> (lihat bagian 9). **Belum ada deployment baru ke Vercel**, belum ada database online, dan belum ada
> Blob store. Aplikasi baru dianggap online setelah langkah di bagian 6–8 berhasil diuji.

---

## 1. Arsitektur akhir

```
Browser ──HTTPS──► Vercel (domain *.vercel.app, sertifikat HTTPS otomatis)
                     │
                     ▼
            Satu container FrankenPHP (Dockerfile.vercel + Caddyfile)
              ├─ /, /index.html, /layout.html, /assets/*, /pages/*  → file frontend statis
              ├─ /backend/public/...                                 → PHP: backend/public/index.php
              └─ path lain (kode PHP, SQL, .env, docs, .git, ...)    → 404
                     │                         │
                     ▼                         ▼
          MySQL online (data,         Vercel Blob PRIVAT (isi file upload:
          session login, metadata     modul, gambar, dokumen & jawaban tugas)
          file)
```

- **Satu container, satu domain, satu origin.** URL API yang dipakai frontend tetap
  `.../backend/public/...`, cookie session dan token CSRF tetap *same-origin*, tidak ada CORS.
  Konfigurasi multi-service tidak diperlukan.
- **PHP benar-benar dijalankan** oleh FrankenPHP (sebelumnya Vercel hanya menyajikan file statis,
  sehingga `/backend/public/auth/me` 404 dan kode PHP dapat diunduh).
- **Semua yang harus permanen berada di luar container**, karena container Vercel dapat berhenti,
  dimulai ulang, atau berpindah instance kapan saja:

| Kebutuhan | XAMPP (lokal) | Vercel |
|---|---|---|
| Data aplikasi | MySQL lokal | MySQL online |
| Session login | file `backend/storage/sessions` | tabel `sesi_php` di MySQL |
| Isi file upload | `backend/storage/uploads` | Vercel Blob privat |
| Kunci token pengerjaan | file `backend/storage/rahasia/...key` | env `KUNCI_PENGERJAAN` |
| Metadata file | tabel `berkas` | tabel `berkas` (sama) |

Mode dipilih lewat environment variable. Nilai bawaannya = perilaku XAMPP lama, jadi XAMPP tetap
berjalan seperti biasa tanpa perubahan apa pun.

---

## 2. File yang ditambahkan dan diubah

**File baru**

| File | Fungsi |
|---|---|
| `Dockerfile.vercel` | Image container: FrankenPHP PHP 8.4 + ekstensi `pdo_mysql`, `zip`. Hanya menyalin frontend, `backend/public/index.php`, `backend/src`, `backend/config`. |
| `Caddyfile` | Pengganti `.htaccess`: routing API ke `index.php`, daftar putih file frontend, 404 untuk sisanya, batas upload PHP. |
| `vercel.json` | Memilih preset **Container** (`"framework": "container"`). |
| `.dockerignore` | Lapisan pengaman: `.env`, `storage`, `database`, `docs`, `.git`, dll. tidak ikut ke builder. |
| `backend/src/Core/SesiDatabase.php` | Penyimpanan session PHP di MySQL (ID session disimpan sebagai hash SHA-256, dengan penguncian per session). |
| `backend/src/Core/PenyimpananBlob.php` | Klien Vercel Blob privat (unggah, baca-alir, hapus) tanpa SDK. |
| `database/perubahan/004_vercel_sesi_php.sql` (+ `_rollback`) | Tabel baru `sesi_php`. **Hanya untuk database online**, belum dijalankan di mana pun. |
| `deploy/unggah-berkas-ke-blob.php` | Menyalin file upload lokal ke Blob (dry-run bawaan, aman diulang, tidak menghapus apa pun). |
| `deploy/siapkan-dump-online.php` | Membuat salinan dump database yang dapat di-import ke database online (buang `DEFINER`). |
| `deploy/contoh-env-docker.txt` | Contoh environment untuk menguji image Docker di komputer sendiri. |
| `deploy/.htaccess` | Folder `deploy/` tidak dapat dibuka lewat browser XAMPP. |

**File yang diubah (perilaku XAMPP tetap sama)**

| File | Perubahan |
|---|---|
| `backend/config/database.php` | Kunci konfigurasi baru (lihat bagian 5); koneksi TLS ke database online (`DB_SSL_CA`); konstanta PDO yang aman untuk PHP 8.4/8.5. |
| `backend/src/Core/Session.php` | Memakai `SesiDatabase` bila `SESSION_DRIVER=database`; deteksi HTTPS di belakang proxy Vercel; pengaturan panjang ID session hanya untuk PHP < 8.4 (usang di PHP 8.4+). |
| `backend/src/Core/Request.php` | `TRUST_PROXY=1`: IP klien dari `X-Real-IP`/`X-Forwarded-For` dan HTTPS dari `X-Forwarded-Proto` (hanya bila diaktifkan). |
| `backend/src/Core/Response.php` | Unduhan berkas dapat dialirkan dari stream (Blob) tanpa dimuat utuh ke memori. |
| `backend/src/Services/BerkasService.php` | Unggah/unduh ke Blob bila `STORAGE_DRIVER=blob`. Validasi MIME/ukuran/ekstensi dan pemeriksaan hak akses **tidak berubah**. |
| `backend/src/Services/PengerjaanService.php` | Kunci token pengerjaan dari env `KUNCI_PENGERJAAN` (file lama tetap dipakai di XAMPP). |
| `backend/src/Controllers/SistemController.php` | `/health` memeriksa kelengkapan konfigurasi Vercel; `/sistem/status` (Admin) menampilkan mode deployment tanpa nilai rahasia. |
| `assets/js/api.js` | Pesan jelas bila file ditolak karena melebihi batas ukuran request platform (HTTP 413). |
| `backend/.env.example`, `.gitignore` | Kunci baru (dikomentari) dan pengecualian `backend/config/db-ca.pem`, `deploy/env.*`. |

---

## 3. Batasan Vercel yang perlu diketahui

1. **Container Runtime Vercel masih beta** (tersedia di semua paket). Perilaku dapat berubah.
2. **Batas ukuran request ±4,5 MB.** Dokumentasi Vercel menyebut body request Functions maksimal 4,5 MB,
   dan container mengikuti batas Functions. Aplikasi mengizinkan PDF/file tugas sampai 10 MB, jadi
   **file di atas ±4,5 MB kemungkinan ditolak Vercel** sebelum sampai ke PHP. Frontend kini menampilkan
   pesan "Ukuran file melebihi batas unggah server online…". Batas pastinya harus diuji di deployment
   preview (bagian 8). Jika file besar wajib didukung, perlu tahap lanjutan "client upload" langsung ke
   Blob (mengubah alur upload — perlu persetujuan terpisah).
3. **REST API Vercel Blob tidak didokumentasikan untuk PHP.** `PenyimpananBlob.php` mengikuti kode resmi
   SDK `@vercel/blob`; diuji dengan server tiruan lokal, tetapi **harus dibuktikan pada deployment preview**.
4. **Container berhenti bila sepi** (scale to zero). Request pertama setelah sepi bisa lebih lambat.
5. Database online yang jauh dari region Vercel membuat setiap halaman lebih lambat. Pilih region
   database dan region Vercel yang berdekatan (mis. Singapura).

---

## 4. Database MySQL online

### 4.1 Kebutuhan

- MySQL 8 / MariaDB yang menerima **trigger, view, generated column (STORED), CHECK constraint**.
- Dapat diakses dari internet (Vercel tidak punya IP tetap) dengan **TLS**.
- Backup otomatis.
- User aplikasi cukup hak `SELECT, INSERT, UPDATE, DELETE`; user admin penyedia dipakai sekali untuk import.

### 4.2 Hasil uji kompatibilitas (dilakukan di komputer lokal)

Database DelLearn dibuat di **MariaDB 10.4** (XAMPP). Salinannya diuji di **MySQL 8.4.13** sungguhan
(instance sementara, user tanpa hak SUPER seperti di layanan online):

| Temuan | Akibat | Penanganan |
|---|---|---|
| Dump MariaDB menulis nilai generated column di INSERT | MySQL 8 menolak (ERROR 3105) | Otomatis oleh `deploy/siapkan-dump-online.php` (diganti `DEFAULT`, nilainya dihitung ulang) — **tidak mengubah struktur** |
| `DEFINER=root@localhost` pada 10 trigger + 2 view | Ditolak layanan online | Otomatis dibuang oleh skrip yang sama |
| Membuat trigger tanpa hak SUPER saat binary log aktif | MySQL 8 menolak (ERROR 1419) | Penyedia harus mengizinkan `log_bin_trust_function_creators=1` (atau memberi hak setara) |
| 4 foreign key: `fk_evaluasi_pertemuan`, `fk_pt_berkas`, `fk_jp_kiri`, `fk_kp_peserta` | MySQL 8 menolak kombinasi FK beraksi CASCADE/SET NULL dengan CHECK/generated column (ERROR 3823, 1215) | Opsi `--mysql8`: aksi FK keempatnya dijadikan RESTRICT. Aplikasi tidak pernah menghapus permanen pertemuan/berkas/peserta/opsi dan tidak pernah mengubah kolom `id`, jadi **perilaku aplikasi sama**. Ini **perubahan struktur database online → hanya dengan persetujuan pemilik** |

Setelah penyesuaian itu: import berhasil penuh (29 tabel, 2 view, 10 trigger, 24 CHECK), jumlah baris semua
tabel sama dengan sumber, dan seluruh suite uji backend lulus di MySQL 8 (bagian 9).
**Di MariaDB online tidak satu pun penyesuaian struktur diperlukan.**

### 4.3 Rekomendasi penyedia

> Data paket di bawah diambil dari halaman penyedia/ulasan per Desember 2026 dan **belum diverifikasi lewat
> pendaftaran**. Periksa kembali saat mendaftar. Tidak ada akun yang dibuat dan tidak ada biaya yang dikeluarkan.

**Rekomendasi utama: alwaysdata — paket Free (MariaDB)**
- Mesin **MariaDB**, sama dengan XAMPP → import tanpa perubahan struktur (tanpa opsi `--mysql8`).
- Paket gratis; kuota disk dibagi untuk file + database (database DelLearn saat ini ±1 MB).
- Database dapat diakses dari luar di `mysql-<akun>.alwaysdata.net:3306`.
- Server di Eropa (Paris) → set region Vercel Functions ke **Paris (cdg1)** agar dekat dengan database.
- Yang harus dicek saat mendaftar: user database boleh membuat **TRIGGER** dan **VIEW**, tersedia koneksi
  **TLS/SSL**, dan kebijakan backup. Bila salah satu tidak tersedia → pakai alternatif di bawah.

**Alternatif berbayar: Aiven for MySQL — paket Developer (±US$5/bulan)**
- Paket gratis Aiven for MySQL **sudah dihentikan** (tidak dapat dibuat sejak 6 November 2026).
- MySQL 8 terkelola, TLS wajib (sertifikat CA dari dashboard → simpan sebagai `backend/config/db-ca.pem`),
  backup harian, pilihan region Singapura.
- Membutuhkan opsi `--mysql8` (4 FK, perlu persetujuan) dan `log_bin_trust_function_creators=1`
  (cek di *Advanced configuration*; belum terverifikasi tersedia).
- **Berbayar → hanya setelah Anda menyetujui biayanya.**

Tidak disarankan: TiDB Cloud (tidak mendukung trigger), PostgreSQL/Supabase/Neon (bukan MySQL).

### 4.4 Cara memindahkan database (dilakukan pemilik, setelah setuju)

> Jangan jalankan perintah ini sebelum database online siap dan Anda yakin. Database lokal **tidak**
> diubah oleh langkah-langkah ini (mysqldump hanya membaca).

1. Ekspor database lokal ke file di Desktop (bukan di folder proyek):
   ```powershell
   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --default-character-set=utf8mb4 dellearn_db --result-file="$HOME\Desktop\dellearn_lokal.sql"
   ```
2. Siapkan salinan untuk database online (membuang `DEFINER=root@localhost`, mengganti nilai generated
   column dengan `DEFAULT`, melewati data sementara). Tambahkan `--mysql8` **hanya** bila databasenya MySQL 8
   dan Anda sudah menyetujui penyesuaian 4 foreign key (bagian 4.2):
   ```powershell
   C:\xampp\php\php.exe deploy\siapkan-dump-online.php "$HOME\Desktop\dellearn_lokal.sql" "$HOME\Desktop\dellearn_online.sql"
   # MySQL 8: ... "$HOME\Desktop\dellearn_online.sql" --mysql8
   ```
3. Import ke database online (host, port, user, nama database dari dashboard penyedia; password diminta
   saat perintah berjalan, tidak ditulis di perintah). Bila penyedia memberi file CA, tambahkan
   `--ssl-ca=backend\config\db-ca.pem --ssl-verify-server-cert`:
   ```powershell
   cmd /c "C:\xampp\mysql\bin\mysql.exe --ssl --default-character-set=utf8mb4 -h HOST -P PORT -u USER_ADMIN -p NAMA_DATABASE < %USERPROFILE%\Desktop\dellearn_online.sql"
   cmd /c "C:\xampp\mysql\bin\mysql.exe --ssl --default-character-set=utf8mb4 -h HOST -P PORT -u USER_ADMIN -p NAMA_DATABASE < database\perubahan\004_vercel_sesi_php.sql"
   ```
4. Buat user aplikasi khusus (bukan user admin) di database online, hak `SELECT, INSERT, UPDATE, DELETE`
   pada database DelLearn saja.
5. Periksa jumlah tabel: harus 29 tabel (28 tabel aplikasi + `sesi_php`), 2 view, 10 trigger.
6. **Hapus** file `dellearn_lokal.sql` dan `dellearn_online.sql` dari Desktop (berisi data pengguna).

---

## 5. Environment variables Vercel

Isi di **Vercel → Project → Settings → Environment Variables** (centang *Production* dan *Preview*).
Nilai rahasia **tidak pernah** ditulis di file proyek atau di GitHub.

| Nama | Contoh / isi | Rahasia? |
|---|---|---|
| `DB_HOST` | host dari penyedia database | tidak |
| `DB_PORT` | port dari penyedia (mis. 3306 / angka lain) | tidak |
| `DB_NAME` | nama database online | tidak |
| `DB_USER` | user aplikasi (bukan admin) | ya |
| `DB_PASS` | password user aplikasi | **ya** |
| `DB_SSL_CA` | `config/db-ca.pem` bila penyedia memberi sertifikat CA sendiri, atau `/etc/ssl/certs/ca-certificates.crt` bila sertifikatnya dari CA publik | tidak |
| `BLOB_READ_WRITE_TOKEN` | otomatis terisi saat Blob store dihubungkan ke project | **ya** |
| `KUNCI_PENGERJAAN` | 64 karakter heksadesimal (lihat di bawah) | **ya** |
| `APP_TIMEZONE` | `Asia/Jakarta` (bawaan) | tidak |
| `SESSION_IDLE_MINUTES` | `120` (bawaan) | tidak |

Sudah diisi otomatis oleh `Dockerfile.vercel` (tidak perlu diisi):
`DEPLOY_SERVERLESS=1`, `SESSION_DRIVER=database`, `STORAGE_DRIVER=blob`, `TRUST_PROXY=1`, `APP_ENV=production`, `PORT=80`.

**KUNCI_PENGERJAAN** — agar urutan soal dan token pengerjaan yang sudah berjalan tetap sama dengan di
XAMPP, pakai isi file lokal `backend/storage/rahasia/kunci_pengerjaan.key` (buka dengan Notepad, salin
isinya, tempel ke Vercel, jangan dibagikan ke siapa pun). Bila ingin kunci baru:
```powershell
-join ((1..32) | ForEach-Object { '{0:x2}' -f (Get-Random -Maximum 256) })
```

**Sertifikat CA database** (bila penyedia memberikannya, mis. file `ca.pem`): simpan sebagai
`backend/config/db-ca.pem`. File ini **publik** (bukan kunci rahasia) dan sudah dikecualikan dari
`.gitignore`, sehingga ikut ke GitHub dan ke image.

---

## 6. Vercel Blob (penyimpanan file)

1. Vercel → Project → **Storage** → **Create** → **Blob**.
2. Pilih akses **Private** (tidak dapat diubah setelah store dibuat). Pilih region yang sama/dekat.
3. Hubungkan store ke project → env `BLOB_READ_WRITE_TOKEN` otomatis dibuat.
4. Salin file upload lama dari komputer ke Blob (database dibaca saja, file lokal tidak dihapus):
   ```powershell
   $env:BLOB_READ_WRITE_TOKEN = Read-Host "Tempel token Blob"
   C:\xampp\php\php.exe deploy\unggah-berkas-ke-blob.php              # lihat rencana dulu
   C:\xampp\php\php.exe deploy\unggah-berkas-ke-blob.php --jalankan   # unggah sungguhan
   Remove-Item Env:BLOB_READ_WRITE_TOKEN
   ```

Keamanan file:
- URL Blob **tidak pernah** dikirim ke browser. Semua file dibuka lewat `GET /backend/public/berkas/{id}`
  yang memeriksa login dan hak akses (admin, pengunggah, pembaca modul, peserta aktivitas/tugas) lebih dulu.
- Validasi upload tetap sama: jenis file diperiksa dari isinya (PDF, gambar, DOCX tanpa makro), ukuran,
  dan ekstensi. Nama file di penyimpanan dibuat acak oleh server.
- Metadata file (nama asli, MIME, ukuran, SHA-256, pengunggah) tetap di tabel `berkas`.

---

## 7. Menguji image di komputer sendiri (Docker Desktop)

Docker belum terpasang di komputer ini. Langkah pemasangan:

1. Unduh **Docker Desktop for Windows** dari situs resmi docker.com, pasang dengan opsi **WSL 2**
   (installer akan memasang WSL bila belum ada; komputer perlu restart). Virtualisasi harus aktif di BIOS.
2. Buka Docker Desktop sampai statusnya *Engine running*. Cek: `docker --version`.
3. Dari folder proyek:
   ```powershell
   docker build -f Dockerfile.vercel -t dellearn-vercel .
   Copy-Item deploy\contoh-env-docker.txt deploy\env.lokal-docker   # lalu isi nilainya dengan Notepad
   docker run --rm -p 8080:80 --env-file deploy\env.lokal-docker dellearn-vercel
   ```
4. Buka `http://localhost:8080/` (frontend) dan `http://localhost:8080/backend/public/health`
   (harus `{"ok":true,"data":{"status":"ok"}}`).
5. **Jangan lanjut ke Vercel bila build gagal.**

**Vercel CLI** (opsional, untuk deploy dari terminal): perlu Node.js, lalu
`npm i -g vercel`, `vercel login`, `vercel link` di folder proyek.

---

## 8. Deployment pertama

### 8.1 Menghubungkan GitHub (dilakukan pemilik)

1. Commit & push semua perubahan ke GitHub (oleh Anda sendiri).
2. Vercel → **Add New → Project** → pilih repository DelLearn → **Import**.
   Bila memakai project Vercel lama: **Settings → General → Framework Preset** → pilih **Container**
   (atau `vercel project update --framework container --yes`). `vercel.json` di repo juga sudah memilihnya.
3. Root Directory: biarkan kosong (root repository).
4. Isi environment variables (bagian 5) dan hubungkan Blob store (bagian 6) **sebelum** deploy.
5. Project lama **jangan dihapus** sampai deployment baru terbukti berjalan.

### 8.2 Deployment preview (uji dulu)

Push ke branch selain `main` (mis. `uji-vercel`) → Vercel membuat **Preview Deployment** dengan URL sendiri.
Atau dari terminal: `vercel deploy` (tanpa `--prod`).

Uji di URL preview, berurutan:

| No | Uji | Hasil yang benar |
|---|---|---|
| 1 | Buka `/` | Halaman login tampil |
| 2 | `/backend/public/health` | `{"ok":true,"data":{"status":"ok"}}`. Bila 503 → lihat **Logs** Vercel: tertulis nama pengaturan yang kurang |
| 3 | `/backend/public/auth/me` | JSON `401` (bukan 404, bukan teks) |
| 4 | `/backend/src/routes.php`, `/database/schema.sql`, `/backend/.env`, `/docs/PROGRESS.md`, `/.git/config` | semua **404** |
| 5 | Login Admin, Pengajar, Peserta | masuk dashboard sesuai role, data tampil |
| 6 | Pindah halaman, refresh, tunggu ±1 menit, buka lagi | tetap login |
| 7 | Admin → `/backend/public/sistem/status` | `deployment.https = true`, `kekurangan = []` |
| 8 | Unggah PDF kecil (< 1 MB) di Modul, lalu buka | tampil |
| 9 | Unggah PDF 5–9 MB | dicatat: diterima atau pesan batas ukuran (batas Vercel) |
| 10 | Buka file milik kelas lain dengan akun Peserta | ditolak (403) |
| 11 | Kerjakan satu kuis/latihan sebagai Peserta sampai selesai | nilai tersimpan |
| 12 | Tugas: peserta unggah jawaban, pengajar menilai | tersimpan |
| 13 | Buka di HP | tampilan responsif |
| 14 | Logout | kembali ke login; tombol Back tidak membuka dashboard |

### 8.3 Deployment production

Hanya setelah semua uji preview lolos dan Anda menyetujui: merge ke `main` (atau `vercel deploy --prod`).
Ulangi uji 1–5 dan 14 di domain production.

### 8.4 Cara membatalkan (rollback)

- Vercel → Deployments → pilih deployment lama → **Promote to Production** (instan).
- XAMPP lokal tidak terpengaruh; semua perubahan kode berjalan dengan perilaku lama bila env Vercel tidak diisi.
- Database online: tabel `sesi_php` dapat dihapus dengan `004_vercel_sesi_php_rollback.sql`.

---

## 9. Hasil pengujian lokal (11–12 Desember 2026)

Semua uji memakai **salinan** database (database lokal `dellearn_db` tidak diubah) dan dibersihkan setelahnya.
Docker belum terpasang, jadi container diuji dengan **FrankenPHP 1.14.1 versi Windows** memakai `Caddyfile`
proyek yang sama, plus server tiruan Vercel Blob.

| Uji | Lingkungan | Hasil |
|---|---|---|
| Suite resmi `backend/tests` (8 suite, 679 cek) | MariaDB 10.4, mode XAMPP | **679/679 lulus** |
| Suite resmi `backend/tests` | MySQL 8.4.13, mode XAMPP | **679/679 lulus** (1 cek waktu respons sempat 10,2 ms > batas 10 ms, lulus saat diulang: 0,3 ms) |
| Suite resmi `backend/tests` | MySQL 8.4.13, mode Vercel (session DB + Blob) | 675/679 — 4 cek sengaja memeriksa **file** session/upload di disk lokal; pada mode Vercel tempatnya memang di MySQL/Blob (isinya terbukti ada) |
| Uji API deployment (health, cookie HttpOnly/Secure/SameSite, login 3 role, anti session fixation, hak akses, upload Blob, validasi PDF palsu & ukuran, unduh berizin 200/403/401) | FrankenPHP + PHP 8.6 + MySQL 8 | **26/26 lulus** |
| Session bertahan setelah server dimatikan & dinyalakan ulang; logout membatalkan session | FrankenPHP + MySQL 8 | **6/6 lulus** |
| 34 rute GET × 3 role (369 permintaan) | MariaDB vs MySQL 8 vs FrankenPHP | 0 error 5xx, status **identik** di ketiganya |
| 37 path sensitif (kode PHP, SQL, `.env`, `.git`, docs, traversal `../`, `%2e%2e`, huruf besar) | FrankenPHP + `Caddyfile` | **semua 404**, isi tidak bocor |
| Browser Chrome: login lewat form 3 role, dashboard berisi data, tabel kelas, mobile 390 px, logout | FrankenPHP + MySQL 8 | **13/13 lulus**, tanpa error JavaScript |
| Import database ke MySQL 8.4 sebagai user non-SUPER | MySQL 8.4.13 | Berhasil dengan `--mysql8` + `log_bin_trust_function_creators=1` (bagian 4.2) |
| Salin berkas lokal ke Blob (dry run, unggah, ulang) | server tiruan Blob | 5 berkas terunggah; ulang = 5 dilewati; 5 SVG lama ditolak (memang tidak pernah disajikan aplikasi) |
| Mode XAMPP tetap seperti semula (session file, upload lokal, header proxy palsu diabaikan) | PHP 8.1 XAMPP | lulus |
| Konfigurasi Vercel tidak lengkap | PHP 8.1 | `/health` → 503 pesan umum; nama pengaturan yang kurang hanya di log |

**Masalah yang ditemukan dan sudah diperbaiki selama pengujian**
- PHP 8.4+ menandai `session.sid_length` / `session.sid_bits_per_character` usang → setiap request ber-session
  akan gagal 500 di image PHP 8.4. Diperbaiki (hanya dipasang pada PHP < 8.4).
- PHP 8.6 mewajibkan `create_sid()` pada handler session → ditambahkan di `SesiDatabase`.
- Konstanta `PDO::MYSQL_ATTR_*` usang di PHP 8.5+ → dipilih otomatis sesuai versi PHP.

**Belum dapat diuji (butuh akun/layanan Anda)**
- Build image Docker (`Dockerfile.vercel`) — Docker belum terpasang.
- Deployment preview Vercel, termasuk batas ukuran upload sebenarnya dan header proxy Vercel.
- Vercel Blob sungguhan (hanya server tiruan yang meniru kode SDK resmi).
- Database online sungguhan (penyedia belum dipilih).
