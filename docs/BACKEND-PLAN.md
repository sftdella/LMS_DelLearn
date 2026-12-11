# BACKEND PLAN — DelLearn

Dibuat 10 Desember 2026 (Milestone 1 Backend). Rancangan database: [DATABASE-DESIGN.md](DATABASE-DESIGN.md) · Pengujian: [DATABASE-TESTING.md](DATABASE-TESTING.md)

## 1. Kondisi awal (hasil audit)

- Frontend lengkap dan sudah diverifikasi pemilik: 34 halaman HTML (`index.html`, `layout.html`, 32 di `pages/`), satu file `assets/js/script.js` (±14.500 baris, ±840 KB), satu `assets/css/style.css`.
- Semua data di browser:
  - **localStorage**: `dellearn.kelas.v1`, `peserta.v1`, `pengajar.v1`, `pertemuan.v1`, `modul.v1`, `tugas.v2`, `kuis.v2`, `to.v1`, `nilai.v1`, `evaluasi.v1`, `hasil.v1`, `progresmodul.v1`, versi skema `dellearn.schema.v1` (v8), sesi `dellearn.auth.v1`. Koleksi lama `kuis.v1`, `tugas.v1`, `banksoal.v1` hanya dibaca migrasi internal aplikasi.
  - **IndexedDB** `dellearn.files` (store `files`): isi file tugas/jawaban hingga 10 MB.
  - **sessionStorage**: `dellearn.flash`, `dellearn.akses`, `dellearn.navigation.v1` (pesan & riwayat navigasi, bukan data).
- Login hanya simulasi: 3 akun demo + password tertulis di `script.js`.
- Koleksi yang belum pernah diubah **tidak tersimpan**: aplikasi memakai data bawaan yang dihitung `DATA_AWAL` (penting untuk migrasi).

## 2. Teknologi

| Lapisan | Teknologi |
| --- | --- |
| Web server | Apache (XAMPP) |
| Bahasa | PHP Native 8.1 (XAMPP 8.1.25), `declare(strict_types=1)` |
| Database | MariaDB 10.4.32 (XAMPP) / kompatibel MySQL 8 — InnoDB, utf8mb4 |
| Akses DB | PDO (`pdo_mysql`), prepared statement asli, transaksi |
| API | REST, JSON (`Content-Type: application/json; charset=utf-8`) |
| Autentikasi | Session PHP (cookie `HttpOnly`, `SameSite=Lax`) + `password_hash`/`password_verify` + token CSRF untuk request yang mengubah data |
| Frontend | HTML/CSS/JS yang sudah ada (tanpa framework baru) |
| File | Disimpan di `backend/storage/uploads/` (di luar Git), metadata di tabel `berkas`, diunduh lewat endpoint yang memeriksa hak akses |

## 3. Arsitektur

```text
Browser (HTML/CSS/JS yang ada)
   │  fetch('/…/backend/api/…', JSON, cookie session)
   ▼
backend/public/index.php  (front controller: routing, JSON, error handler)
   │
   ├─ middleware: session → user, role, CSRF, batas kelas
   ├─ controllers/  (validasi input → panggil service → JSON)
   ├─ services/     (aturan bisnis: akses pertemuan, penilaian, transaksi)
   └─ repositories/ (SQL + PDO prepared statement)
   ▼
dellearn_db (MariaDB)          backend/storage/uploads (file)
```

Struktur folder (yang sudah ada ditandai ✔):

```text
backend/
├── .env.example        ✔ contoh konfigurasi (tanpa kredensial)
├── .env                ✔ lokal saja (diabaikan Git)
├── .htaccess           ✔ hanya public/ yang boleh diakses; .env ditolak (M2)
├── config/database.php ✔ koneksi PDO, db(), db_transaksi()
├── public/index.php    ✔ front controller (M2)
├── src/                ✔ bootstrap.php, routes.php (daftar endpoint), Layanan.php, Core/, Controllers/, Services/, Repositories/, Middleware/ (M2; modul Kelas/Pengajar/Peserta/Pertemuan M3)
├── tests/              ✔ cek_koneksi.php, uji_api.php, uji_auth.php, uji_keamanan.php, _klien.php (M2), uji_master.php (M3), uji_materi.php (M4)
├── storage/sessions/   ✔ file session login (dibuat otomatis; diabaikan Git) (M2 hardening)
└── storage/uploads/    ✔ isi berkas unggahan YYYY/MM/<acak>.<ext> (dibuat otomatis; diabaikan Git; ditolak Apache) (M4)
database/
├── schema.sql          ✔
├── seeds/              ✔ 001_mata_pelajaran.sql, 002_bank_soal.sql, buat_akun.php, tools/
├── migrations/         ✔ export-localstorage.html, tools/lengkapi-ekspor.js, import_localstorage.php, README.md
└── tests/uji_database.php ✔
```

## 4. Pembagian modul backend

| Modul | Tabel utama | Endpoint (rencana) | Role |
| --- | --- | --- | --- |
| Auth | users | `POST /auth/login`, `POST /auth/logout`, `GET /auth/me` | semua |
| Master: Mapel, Kelas, Pengajar, Peserta ✔ M3 | mata_pelajaran, kelas, kelas_peserta, pengajar, peserta | `GET /mapel`, `GET/POST/PUT/DELETE /kelas`, `/pengajar`, `/peserta` (pindah kelas lewat `PUT /peserta/{id}`, keputusan C), `GET /kelas/{id}/peserta` | Admin; Pengajar & Peserta baca sesuai kelas — lihat [BACKEND-MILESTONE-3.md](BACKEND-MILESTONE-3.md) |
| Pertemuan & akses ✔ M3 | pertemuan | `GET/POST /kelas/{id}/pertemuan`, `GET/PUT/DELETE /pertemuan/{id}`, `PUT /pertemuan/{id}/akses` | Admin, pengampu; Peserta baca |
| Modul & file ✔ M4 | modul, modul_file, berkas, progres_modul | `/modul`, `POST /berkas` (upload), `GET /berkas/{id}` (unduh berizin), `PUT /modul/{id}/progres`, `GET /modul/{id}/progres` (pemantauan) | Admin, pengampu; Peserta baca + progres — lihat [BACKEND-MILESTONE-4.md](BACKEND-MILESTONE-4.md) |
| Evaluasi & soal ✔ M5 | evaluasi, tryout, soal, opsi_jawaban, evaluasi_soal, aktivitas_* | `/evaluasi?jenis=…`, `/evaluasi/{id}/soal`, `/evaluasi/{id}/urutan`, `/tryout` | Admin, Pengajar — lihat [BACKEND-MILESTONE-5.md](BACKEND-MILESTONE-5.md) |
| Pengerjaan ✔ M5 | percobaan, jawaban_peserta, jawaban_aktivitas | `POST /evaluasi/{id}/mulai`, `GET /percobaan/{id}`, `PUT /percobaan/{id}/jawaban`, `POST /percobaan/{id}/selesai`, `GET /evaluasi/{id}/pemantauan`, `GET /pertemuan/{id}/alur` | Peserta mengerjakan; Admin & pengampu melihat hasil & pemantauan |
| Tugas ✔ M6 | tugas, pengumpulan_tugas, penilaian_tugas, berkas | `GET/POST /tugas`, `GET/PUT/DELETE /tugas/{id}`, `POST /tugas/{id}/berkas` (file jawaban), `POST /tugas/{id}/kumpul`, `GET /tugas/{id}/pengumpulan`, `PUT /pengumpulan/{id}/nilai`; dokumentasi soal lewat `POST /berkas` tujuan `tugas_soal` | Admin & pengampu kelola + nilai; Peserta kumpul & lihat miliknya — lihat [BACKEND-MILESTONE-6.md](BACKEND-MILESTONE-6.md) |
| Laporan ✔ M7 | v_rekap_nilai (diubah M7), nilai, percobaan, pengumpulan_tugas | `GET /rekap-nilai[?kelasId=&mapel=&cari=]`, `GET /nilai-saya`, `GET /dashboard` (pemantauan per item sudah ada di M4–M6) | Rekap: Admin semua, Pengajar kelas diampu; Nilai Saya: Peserta; Dashboard: semua role. **Nilai tugas/kuis/TO yang dihapus lunak tidak dihitung** (keputusan pemilik) — lihat [BACKEND-MILESTONE-7.md](BACKEND-MILESTONE-7.md) |

Aturan yang dipindah dari `script.js` ke server: validasi form (`validate*`), penilaian (`nilaiJawaban`, `nilaiAktivitas`), akses pertemuan (`cekAksesAksiPeserta`), aturan 1 kali / boleh diulang, batas kelas per role (`dalamKelasTerlihat`), nilai efektif (`getNilaiEfektif`).

## 5. Alur komunikasi frontend ↔ backend

1. Login: form `login.html` → `POST /auth/login` → server `password_verify` → session → JSON user `{id, role, nama, pengajarId|pesertaId}`. `dellearn.auth.v1` tidak lagi menjadi sumber kebenaran.
2. Setiap halaman: `GET /auth/me`; role ditentukan server (bukan localStorage).
3. Data: fungsi getter/CRUD di `script.js` (mis. `getAllKelas`, `addKelas`) diarahkan ke lapisan adaptor `api.js` secara bertahap, **per modul**, dengan bentuk JSON yang sama dengan objek lama (`kelasId`, `pengajarId`, …) agar kode tampilan tidak perlu diubah besar-besaran.
4. Pengerjaan: soal dikirim **tanpa kunci**; jawaban disimpan per soal (`PUT`), dinilai server saat `selesai`; pembahasan & kunci dikirim setelah selesai.
5. Format respons: sukses `{ "ok": true, "data": … }`; gagal `{ "ok": false, "pesan": "…", "errors": { "field": "…" } }` (sama dengan pola `{ ok, pesan, errors }` di kode sekarang). Kode HTTP 200/201/400/401/403/404/409/422/500.
6. localStorage, sessionStorage, dan IndexedDB **tidak dihapus**; data lama dipindah lewat alat migrasi (lihat `database/migrations/README.md`) setelah disetujui pemilik.

## 6. Rencana milestone

| Milestone | Isi | Status |
| --- | --- | --- |
| **M1 — Audit, rancangan, database** | Audit; schema 27 tabel; seed; PDO; alat migrasi (uji, belum dieksekusi); pengujian | **Selesai — lihat laporan** |
| M2 — Fondasi API & Auth | Front controller, router, respons JSON, error handler, session login/logout/me, CSRF, middleware role & kelas; akun via `buat_akun.php` | **Selesai — dinyatakan selesai oleh pemilik** (diuji di Apache XAMPP) — [BACKEND-MILESTONE-2.md](BACKEND-MILESTONE-2.md) |
| M3 — Master data | Kelas, Pengajar, Peserta (+pindah kelas), Pertemuan — **backend saja**; adaptor frontend dipindah ke tahap integrasi (keputusan pemilik) | **Selesai — dinyatakan selesai oleh pemilik** — [BACKEND-MILESTONE-3.md](BACKEND-MILESTONE-3.md) |
| Integrasi frontend + migrasi | Login & data lewat API (cache sinkron agar `script.js` tidak direfaktor besar), migrasi data browser — dikerjakan bersama agar tidak ada dua sumber data | Belum (dijadwalkan setelah modul backend yang dibutuhkan siap) |
| M4 — Materi & file | Modul, upload/unduh berkas berizin, progres modul (+ pemantauan modul) | **Selesai — dinyatakan selesai oleh pemilik** — [BACKEND-MILESTONE-4.md](BACKEND-MILESTONE-4.md) |
| M5 — Evaluasi & pengerjaan | Soal, aktivitas 8 tipe, Kuis, TO, percobaan, penilaian server, pemantauan; **+ kunci alur berurutan peserta & penandaan komponen siap** (ketergantungan dari M4) | **Selesai — dilanjutkan ke M6 oleh pemilik** — [BACKEND-MILESTONE-5.md](BACKEND-MILESTONE-5.md) |
| M6 — Tugas | Kelola tugas, dokumentasi soal & file jawaban, pengumpulan (ketik/upload, terlambat, kirim ulang), penilaian & feedback, daftar pengumpulan. Cakupan dipersempit menjadi **Tugas saja** (keputusan pemilik) | **Selesai — dilanjutkan ke M7 oleh pemilik** — [BACKEND-MILESTONE-6.md](BACKEND-MILESTONE-6.md) |
| M7 — Rekap nilai & dashboard | Rekap nilai (nilai efektif `getNilaiEfektif`, nilai akhir & ringkasan identik frontend), Nilai Saya peserta, dashboard Admin/Pengajar/Peserta; `v_rekap_nilai` diubah agar item terhapus tidak dihitung (disetujui pemilik, `database/perubahan/001_m7_v_rekap_nilai.sql`) | **Dikerjakan — menunggu pemeriksaan pemilik** — [BACKEND-MILESTONE-7.md](BACKEND-MILESTONE-7.md) |
| M8 — Migrasi data & uji akhir | Ekspor dari browser pemilik → uji → `--execute` atas persetujuan; uji regresi semua halaman | Belum |
