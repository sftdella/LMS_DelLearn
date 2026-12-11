# DATABASE DESIGN — DelLearn (`dellearn_db`)

Milestone 1 Backend · dibuat 10 Desember 2026 · sumber kebenaran: [`database/schema.sql`](../database/schema.sql)

| Item | Nilai |
| --- | --- |
| DBMS | MariaDB 10.4.32 (XAMPP) — kompatibel MySQL 8 |
| Engine / charset | InnoDB · `utf8mb4` / `utf8mb4_unicode_ci` (unik email/nama tidak membedakan huruf besar-kecil) |
| Jumlah | **28 tabel** (27 + `login_percobaan` sejak perubahan 003, M8 Tahap 6f), 2 view, 10 trigger, 56 foreign key |
| Waktu | `DATETIME` waktu lokal WIB (Asia/Jakarta), sama dengan format lama frontend |
| Dasar rancangan | Struktur data aktual `assets/js/script.js` (koleksi `dellearn.*` di localStorage + IndexedDB `dellearn.files`), bukan hanya ERD di `PERANCANGAN.md` |

---

## 1. Keputusan rancangan (dan alasannya)

Daftar kandidat tabel di brief dievaluasi terhadap kode. Perbedaan dari kandidat:

| Kandidat | Keputusan | Alasan (dari kode) |
| --- | --- | --- |
| `users`, `peserta`, `pengajar` | Dipakai | Akun login dipisah dari data profil: 85 peserta & 4 pengajar ada, tetapi hanya 3 akun demo. `user_id` boleh NULL. |
| `kelas_peserta` | Dipakai, **dengan riwayat** | Di kode peserta hanya punya **satu** `kelasId` aktif, tetapi nilai & hasil kelas lama tetap disimpan saat pindah kelas (`getPengumpulanTugas` menampilkan "pindah kelas"). Maka: status `Aktif`/`Keluar` + unique "maks. 1 kelas aktif per peserta". |
| Pengajar dalam kelas | **Tanpa tabel terpisah** — `kelas.pengajar_id` | Kode: satu kelas = satu `pengajarId`. Tabel `kelas_pengajar` tidak diperlukan. |
| `evaluasi` + `tryout` + `tryout_soal` | `evaluasi` (semua jenis) + `tryout` (subtipe); `tryout_soal` **digantikan** `evaluasi_soal` | Pretest/Aktivitas/Latihan (`evaluasi.v1`), Kuis (`kuis.v2`), dan TO (`to.v1`) semuanya "wadah soal" dengan status, durasi, soal, dan hasil. Satu tabel → `percobaan` cukup satu FK. Data khusus TO (tanggal, jam, PTS/PAS, cakupan) di tabel `tryout`. |
| `soal`, `opsi_jawaban` | Dipakai + relasi banyak-ke-banyak `evaluasi_soal` | Soal bank dipakai ulang (TO otomatis dari bank, pretest dari bank) tanpa disalin. |
| `aktivitas_item`, `aktivitas_opsi` | Dipakai + `aktivitas_kategori` | 8 tipe aktivitas punya struktur berbeda (lihat §4). Kategori drag & drop dipisah agar tidak terjadi FK melingkar. Tidak ada kolom JSON/teks bebas. |
| `percobaan`, `jawaban_peserta` | Dipakai | Kode lama **menimpa** hasil setiap percobaan ulang; DB menyimpan **setiap** percobaan (riwayat). |
| `hasil_aktivitas` | Diganti nama **`jawaban_aktivitas`** | Skor aktivitas ada di `percobaan`; yang perlu tabel adalah jawaban per butir (sejajar dengan `jawaban_peserta`). |
| `progres_modul`, `nilai` | Dipakai | `nilai` = nilai dasar per peserta per kelas (koleksi `nilai.v1`). **Nilai akhir tidak disimpan** (dihitung, sama dengan kode). |
| `modul`, `modul_file` | Dipakai + tabel umum **`berkas`** | File dipakai modul (PDF, gambar), tugas (dokumentasi soal), jawaban peserta, gambar aktivitas → satu tabel metadata. Isi file di disk, bukan di DB. |
| `tugas`, `pengumpulan_tugas`, `penilaian_tugas` | Dipakai | Pengumpulan dulu tercampur di koleksi `hasil` (jenis `tugas`). |
| — | **`migrasi_peta_id`** (tambahan) | Mencatat ID lama → ID baru untuk kuis & TO (ID-nya bertabrakan dengan evaluasi saat digabung). |
| Jadwal | **Tanpa tabel** | Di kode jadwal = `pertemuan.tanggal` (+ mode akses otomatis/manual) dan `tryout.tanggal/waktu`. |
| Forum diskusi | Tidak dibuat | Sesuai brief. |

---

## 2. ERD

```mermaid
erDiagram
    users ||--o| pengajar : "akun"
    users ||--o| peserta : "akun"
    mata_pelajaran ||--o{ pengajar : ""
    mata_pelajaran ||--o{ kelas : ""
    pengajar ||--o{ kelas : "mengampu"
    kelas ||--o{ kelas_peserta : ""
    peserta ||--o{ kelas_peserta : "anggota (riwayat)"
    kelas ||--o{ pertemuan : "12 pertemuan"
    kelas ||--o{ modul : ""
    pertemuan |o--o{ modul : ""
    modul ||--o{ modul_file : ""
    berkas ||--o{ modul_file : ""
    kelas ||--o{ evaluasi : ""
    pertemuan |o--o{ evaluasi : "pretest/aktivitas/latihan/kuis"
    evaluasi ||--o| tryout : "subtipe TO"
    evaluasi ||--o{ evaluasi_soal : ""
    soal ||--o{ evaluasi_soal : "dipakai ulang"
    soal ||--o{ opsi_jawaban : ""
    soal |o--o{ soal : "versi (induk)"
    evaluasi ||--o{ aktivitas_kategori : "drag_drop"
    evaluasi ||--o{ aktivitas_item : "butir"
    aktivitas_kategori |o--o{ aktivitas_item : ""
    aktivitas_item ||--o{ aktivitas_opsi : ""
    evaluasi ||--o{ percobaan : ""
    peserta ||--o{ percobaan : ""
    percobaan ||--o{ jawaban_peserta : ""
    soal ||--o{ jawaban_peserta : ""
    opsi_jawaban |o--o{ jawaban_peserta : ""
    percobaan ||--o{ jawaban_aktivitas : ""
    aktivitas_item ||--o{ jawaban_aktivitas : ""
    peserta ||--o{ progres_modul : ""
    modul ||--o{ progres_modul : ""
    peserta ||--o{ nilai : ""
    kelas ||--o{ nilai : ""
    kelas ||--o{ tugas : ""
    pertemuan |o--o{ tugas : ""
    berkas |o--o{ tugas : "dokumentasi soal"
    tugas ||--o{ pengumpulan_tugas : ""
    peserta ||--o{ pengumpulan_tugas : ""
    berkas |o--o{ pengumpulan_tugas : "file jawaban"
    pengumpulan_tugas ||--o| penilaian_tugas : ""
    users |o--o{ penilaian_tugas : "penilai"
```

Ringkasan relasi:

- **Satu-ke-satu:** `users`–`pengajar`, `users`–`peserta` (opsional), `evaluasi`–`tryout`, `pengumpulan_tugas`–`penilaian_tugas`.
- **Satu-ke-banyak:** kelas → pertemuan/modul/evaluasi/tugas; pertemuan → modul/evaluasi/tugas; evaluasi → percobaan; percobaan → jawaban.
- **Banyak-ke-banyak:** `peserta`↔`kelas` (`kelas_peserta`, dengan riwayat), `evaluasi`↔`soal` (`evaluasi_soal`), `modul`↔`berkas` (`modul_file`).

---

## 3. Daftar tabel & struktur kolom

Kolom umum (tidak diulang di tabel bawah): `created_at`/`updated_at` `DATETIME` (otomatis), `deleted_at` `DATETIME NULL` (soft delete), dan `aktif_unik` = kolom *generated* `IF(deleted_at IS NULL, 1, NULL)` yang dipakai dalam index unik agar data yang dihapus lunak tidak menghalangi nama yang sama dipakai lagi. Semua PK `INT UNSIGNED AUTO_INCREMENT` kecuali disebut lain.

### 3.1 Pengguna

**`users`** — akun login semua role (pengganti `AKUN_DEMO`).

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | INT UNSIGNED | PK |
| username | VARCHAR(50) NULL | UNIQUE. "ID Pengguna" (login boleh email atau ID, seperti `cariAkun()`) |
| email | VARCHAR(191) | UNIQUE |
| password_hash | VARCHAR(255) | hasil `password_hash()`; CHECK panjang ≥ 50 (menolak password teks biasa) |
| role | ENUM('admin','pengajar','peserta') | INDEX |
| nama | VARCHAR(100) | |
| status | ENUM('Aktif','Nonaktif') | |
| wajib_ganti_password | TINYINT(1), bawaan 0 | 1 = password awal: semua API kecuali `/auth/me`, logout, dan ganti password diblokir sampai password diganti (perubahan 003, M8 Tahap 6f) |
| login_terakhir | DATETIME NULL | |
| + created_at, updated_at, deleted_at | | |

**`login_percobaan`** (perubahan 003) — pembatas login gagal (T-1). PK (`jenis` ENUM akun/identitas/ip, `kunci` CHAR(64) SHA-256), `gagal`, `mulai_pada`, `terkunci_sampai`, `updated_at` (INDEX). Data sementara tanpa email, username, IP, atau password dalam teks biasa; lihat `docs/M8-ACCOUNT-CREATION-AUDIT.md` §12.2.

**`mata_pelajaran`** — PK `TINYINT UNSIGNED`; `kode CHAR(1)` UNIQUE (M/B/I/S/D), `nama VARCHAR(50)` UNIQUE, `ikon`, `urutan`. Seed 5 baris.

**`pengajar`** (`dellearn.pengajar.v1`)

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | INT UNSIGNED | PK (ID lama dipertahankan saat migrasi) |
| user_id | INT UNSIGNED NULL | FK → users, UNIQUE |
| kode | VARCHAR(10) | UNIQUE (PGJ-001) |
| nama | VARCHAR(100) | UNIQUE (selama belum dihapus) |
| gelar | VARCHAR(20) NULL | |
| nip | VARCHAR(25) NULL | CHECK 18 digit (spasi boleh); `nip_angka` generated → UNIQUE |
| email | VARCHAR(191) | UNIQUE (selama belum dihapus) |
| mata_pelajaran_id | TINYINT UNSIGNED | FK → mata_pelajaran |
| status | ENUM('Aktif','Tidak Aktif') | |

**`peserta`** (`dellearn.peserta.v1`) — `id`, `user_id` (FK users, UNIQUE, NULL), `nis VARCHAR(20)` UNIQUE, `nama`, `email` UNIQUE (selama belum dihapus), `sekolah VARCHAR(60)`, `gender ENUM('Laki-laki','Perempuan') NULL` (tidak ditebak), `status ENUM('Aktif','Tidak Aktif')`. Kelas peserta → `kelas_peserta`.

### 3.2 Manajemen kelas

**`kelas`** (`dellearn.kelas.v1`)

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | INT UNSIGNED | PK |
| kode | VARCHAR(10) | M8, B8, … (tidak unik) |
| nama | VARCHAR(100) | UNIQUE (selama belum dihapus) |
| mata_pelajaran_id | TINYINT UNSIGNED | FK |
| tingkat | TINYINT UNSIGNED | CHECK 7–9 (frontend: "SMP Kelas 8") |
| keterangan | VARCHAR(255) NULL | |
| pengajar_id | INT UNSIGNED NULL | FK → pengajar (NULL = "Belum ditentukan") |
| kapasitas | SMALLINT UNSIGNED | CHECK > 0 |
| status | ENUM('Aktif','Tidak Aktif') | INDEX |

Jumlah peserta **tidak disimpan** (dihitung dari `kelas_peserta`, sama dengan kode).

**`kelas_peserta`** — `kelas_id` FK, `peserta_id` FK, `status ENUM('Aktif','Keluar')`, `bergabung_pada`, `keluar_pada NULL`; `aktif_peserta` generated (`peserta_id` bila Aktif) → **UNIQUE = satu kelas aktif per peserta**. CHECK: Aktif tanpa `keluar_pada`; `keluar_pada ≥ bergabung_pada`. Kapasitas diperiksa backend dalam transaksi (`SELECT … FOR UPDATE` pada kelas).

**`pertemuan`** (`dellearn.pertemuan.v1`) — `kelas_id` FK, `nomor TINYINT` CHECK 1–30, `judul VARCHAR(150)`, `tanggal DATE` (jadwal mulai), `status ENUM('Belum Dimulai','Berjalan','Selesai')` (dipakai bila override), `mode_akses ENUM('otomatis','manual')`, `komponen_siap SET('pretest','modul','aktivitas','latihan','kuis')`. UNIQUE (`kelas_id`, `nomor`). TO PTS/PAS **bukan** pertemuan.

### 3.3 File & materi

**`berkas`** — metadata file: `nama_asli`, `path_simpan VARCHAR(500) NULL` (relatif ke `backend/storage/uploads`; UNIQUE; NULL = hanya nama tercatat), `mime`, `ukuran INT UNSIGNED`, `sha256 CHAR(64)` (INDEX, deduplikasi), `sumber ENUM('upload','migrasi_localstorage','migrasi_indexeddb','migrasi_metadata','aset_bawaan')`, `legacy_file_id` (kunci IndexedDB lama), `diunggah_oleh` FK users.

**`modul`** (`dellearn.modul.v1`) — `kelas_id` FK, `pertemuan_id` FK NULL, `judul VARCHAR(100)` (UNIQUE per kelas), `deskripsi VARCHAR(300)`, `format ENUM('Tulis Materi','Upload PDF')`, `isi MEDIUMTEXT`, `contoh TEXT`, `rangkuman TEXT`, `status ENUM('Aktif','Draft')`, `urutan`, `dibuat_oleh` FK users.

**`modul_file`** — `modul_id` FK, `berkas_id` FK, `peran ENUM('pdf','gambar')`, `keterangan VARCHAR(150)`; UNIQUE (`modul_id`, `peran`) = satu PDF / satu gambar per modul (sesuai form saat ini).

### 3.4 Evaluasi & soal

**`evaluasi`** — Pretest, Aktivitas, Latihan, Kuis, Try Out.

| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | INT UNSIGNED | PK; UNIQUE (`id`,`kelas_id`) untuk FK komposit `tryout` |
| kelas_id | INT UNSIGNED | FK |
| pertemuan_id | INT UNSIGNED NULL | FK; CHECK TO selalu NULL |
| jenis | ENUM('pretest','aktivitas','latihan','kuis','tryout') | |
| judul | VARCHAR(150) | UNIQUE per kelas **khusus kuis** (aturan kode) |
| instruksi / deskripsi | TEXT NULL | instruksi (evaluasi), deskripsi (kuis) |
| status | ENUM('Draft','Aktif','Ditutup','Terjadwal','Selesai') | CHECK per jenis: pretest/aktivitas/latihan = Draft/Aktif; kuis = Draft/Aktif/Ditutup; TO = Draft/Terjadwal/Selesai |
| durasi_menit | SMALLINT UNSIGNED | 0 = tanpa batas |
| target_soal | SMALLINT UNSIGNED NULL | latihan: target (10); kuis/TO: jumlah soal direncanakan; pretest: 5 |
| urutan | SMALLINT UNSIGNED | urutan aktivitas dalam pertemuan |
| aktivitas_tipe | ENUM(8 tipe) NULL | CHECK wajib ada ⇔ jenis = aktivitas |
| aktivitas_pertanyaan | VARCHAR(255) NULL | image_selection |
| durasi_detik | SMALLINT UNSIGNED NULL | Mini Challenge, CHECK 30–300 |
| boleh_diulang | TINYINT(1) generated | 1 untuk aktivitas & latihan (`BOLEH_DIULANG`) |

**`tryout`** — PK `evaluasi_id`; `kelas_id`; `jenis ENUM('PTS','PAS')`; `tanggal DATE`; `waktu TIME`; `dari_pertemuan`/`sampai_pertemuan` (PTS 1–6, PAS 7–12; CHECK dari ≤ sampai). FK komposit (`evaluasi_id`,`kelas_id`) → `evaluasi(id, kelas_id)`; UNIQUE (`kelas_id`,`jenis`) = satu TO PTS & satu TO PAS per kelas.

**`soal`** — `tipe ENUM('pg','bs','jodoh')`, `teks TEXT` (CHECK 1–1000 karakter), `pembahasan TEXT`, `mata_pelajaran_id` + `bank_pertemuan` (soal bank), `kelas_id` (soal milik kelas), `ref_bank` (mis. `Matematika|1|pg|0`), `induk_id` FK → soal (versi sebelumnya), `hash_konten CHAR(64)` (deteksi duplikat).

**`opsi_jawaban`** — `soal_id` FK, `urutan` (UNIQUE per soal), `teks VARCHAR(300)`, `teks_kiri VARCHAR(200)` (khusus menjodohkan: satu baris = satu pasangan), `is_benar` (**kunci jawaban**). UNIQUE (`id`,`soal_id`) untuk FK komposit dari jawaban.

**`evaluasi_soal`** — PK (`evaluasi_id`,`soal_id`), `urutan` (INDEX). Banyak-ke-banyak.

### 3.5 Konten aktivitas interaktif

**`aktivitas_kategori`** — `evaluasi_id`, `urutan`, `nama VARCHAR(120)` (kelompok drag & drop).

**`aktivitas_item`** — satu butir yang dinilai: `evaluasi_id`, `urutan`, `teks`, `teks_pasangan`, `kunci_benar`, `kategori_id` (FK kategori), `gambar` (emoji), `gambar_berkas_id` (FK berkas), `penjelasan`.

**`aktivitas_opsi`** — milik satu butir: `jenis ENUM('bagian','koreksi_pengecoh','kata_pengecoh')`, `urutan`, `teks`, `is_kunci`.

| Tipe (`TIPE_AKTIVITAS`) | Penyimpanan konten | Jawaban peserta (`jawaban_aktivitas`) |
| --- | --- | --- |
| matching (Menjodohkan) | item: `teks`=kiri, `teks_pasangan`=kanan | `jawaban_item_id` (pasangan kanan dipilih) |
| drag_drop (Kelompokkan) | `aktivitas_kategori` + item `kategori_id` | `jawaban_kategori_id` |
| ordering (Susun Urutan) | item `teks`; `urutan` = posisi benar | `jawaban_posisi` |
| true_false | item `teks`, `kunci_benar`, `penjelasan` | `jawaban_bool` |
| image_selection | `evaluasi.aktivitas_pertanyaan`; item `teks`=label, `gambar`/`gambar_berkas_id`, `kunci_benar` | `jawaban_bool` (= dipilih) |
| sentence_builder | item `teks` = kalimat target; opsi `kata_pengecoh` | `jawaban_teks` (kata tersusun) |
| find_error | opsi `bagian` (`is_kunci`=bagian salah) + `koreksi_pengecoh`; item `teks_pasangan` = koreksi | `jawaban_opsi_id` + `jawaban_teks` |
| challenge (Mini Challenge) | soal PG/BS lewat `evaluasi_soal`; `evaluasi.durasi_detik` | `jawaban_peserta` |

### 3.6 Hasil pengerjaan

**`percobaan`** — satu baris per percobaan: `evaluasi_id`, `peserta_id`, `kelas_id` (kelas **saat** mengerjakan), `percobaan_ke`, `status ENUM('Sedang dikerjakan','Selesai')`, `mulai`, `selesai`, `batas_menit`, `durasi_detik`, `benar/salah/kosong/total`, `skor` (0–100), `skor_terbaik_warisan` (hanya migrasi), `sumber ENUM('data_awal','manual','migrasi')` (§3.8). UNIQUE (`peserta_id`,`evaluasi_id`,`percobaan_ke`); UNIQUE `sedang_unik` = **hanya satu percobaan berjalan**. CHECK: skor ≤ 100, selesai ≥ mulai, status Selesai wajib punya waktu selesai.

**`jawaban_peserta`** — `percobaan_id`, `soal_id`, `urutan` (nomor soal), `opsi_kiri_id` (jodoh), `opsi_id` (NULL = kosong), `is_benar`, `dijawab_pada`. Dibuat untuk semua soal saat percobaan dimulai → susunan soal yang dikerjakan tercatat permanen. FK komposit menjamin pilihan milik soal yang sama.

**`jawaban_aktivitas`** — lihat tabel §3.5. UNIQUE (`percobaan_id`,`item_id`).

**`progres_modul`** — `peserta_id`, `modul_id` (UNIQUE pasangan), `status ENUM('Sedang dipelajari','Selesai')`, `dibuka_pada`, `selesai_pada` (CHECK wajib bila Selesai).

**`nilai`** — nilai dasar: `peserta_id`, `kelas_id` (UNIQUE pasangan), `nilai_tugas/kuis/pts/pas DECIMAL(5,2) NULL` (CHECK 0–100), `sumber` (§3.8).

### 3.7 Tugas

**`tugas`** (`dellearn.tugas.v2`) — `kelas_id`, `pertemuan_id NULL`, `judul VARCHAR(150)` (UNIQUE per kelas), `deskripsi` (petunjuk), `soal TEXT`, `file_soal_id` FK berkas, `metode ENUM('ketik','upload','keduanya')`, `deadline DATETIME`, `status ENUM('Draft','Aktif','Ditutup')`.

**`pengumpulan_tugas`** — `tugas_id`, `peserta_id` (UNIQUE pasangan: satu pengumpulan, boleh dikirim ulang sebelum dinilai), `kelas_id`, `metode ENUM('ketik','upload')`, `teks TEXT` (CHECK ≤ 3000), `berkas_id`, `dikumpulkan_pada`, `terlambat`, `status ENUM('Dikumpulkan','Dinilai')`. CHECK: ketik wajib teks, upload wajib file.

**`penilaian_tugas`** — `pengumpulan_id` UNIQUE, `nilai TINYINT` (CHECK 0–100), `catatan VARCHAR(500)`, `dinilai_oleh` FK users, `dinilai_oleh_nama` (data lama hanya menyimpan nama), `dinilai_pada`.

**`migrasi_peta_id`** — PK (`koleksi_lama`,`id_lama`,`tabel_baru`), `id_baru`, `catatan`.

---

### 3.8 Penanda asal data (`sumber`) — perubahan 002, M8 Tahap 6c (11 Desember 2026)

Kolom `sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual'` (tanpa index) ada di 12 tabel:

- `kelas`, `peserta`, `pengajar`, `pertemuan`, `modul`, `tugas`;
- `evaluasi` (termasuk kuis & TO), `soal`, `progres_modul`;
- `nilai`, `percobaan`, `pengumpulan_tugas`.

Arti setiap nilai:

| Nilai | Arti |
| --- | --- |
| `data_awal` | Data bawaan aplikasi (600 bank soal seed; data browser yang identik dengan data contoh) |
| `migrasi` | Data browser (Chrome Profile 1) yang bukan data bawaan |
| `manual` | Dibuat lewat aplikasi setelah migrasi (DEFAULT; Repository tidak perlu mengisinya) |

Aturan:

- `sumber` = **asal pembuatan**, tidak berubah saat record diedit (waktu perubahan ada di `updated_at`).
- Versi soal baru (soal terjawab yang diedit) = `manual`; versi lama tetap.
- Tabel turunan mengikuti induknya, tanpa kolom sendiri: `tryout`, `aktivitas_*`, `opsi_jawaban`, `evaluasi_soal`, `modul_file`, `kelas_peserta`, `penilaian_tugas`, `jawaban_*`.
- `berkas.sumber` berarti lain (asal isi file) dan tidak diubah.
- Nilai lama `aplikasi` di `percobaan`/`pengumpulan_tugas` diganti `manual`.
- Rancangan: [M8-MIGRATION-SOURCE-PLAN.md](M8-MIGRATION-SOURCE-PLAN.md). Skrip: `database/perubahan/002_m8_kolom_sumber.sql` (+ `_rollback.sql`).
## 4. Index

Selain PK dan UNIQUE di atas, setiap kolom foreign key memiliki index (diverifikasi otomatis — lihat DATABASE-TESTING.md). Index tambahan untuk query yang sering dipakai halaman:

| Index | Untuk |
| --- | --- |
| `kelas(status)`, `kelas_peserta(kelas_id, status)` | Dashboard, Data Kelas, daftar peserta kelas |
| `pertemuan(kelas_id, tanggal)` | Status akses pertemuan otomatis |
| `evaluasi(kelas_id, jenis, status)`, `evaluasi(pertemuan_id, jenis, urutan)` | Daftar Pretest/Aktivitas/Latihan/Kuis per kelas & per pertemuan |
| `percobaan(evaluasi_id, status)`, `percobaan(kelas_id, peserta_id)` | Pemantauan, Rekap Nilai |
| `tugas(kelas_id, status, deadline)`, `pengumpulan_tugas(kelas_id, status)` | Halaman Tugas & Pengumpulan |
| `soal(mata_pelajaran_id, bank_pertemuan)`, `soal(ref_bank)`, `soal(hash_konten)` | Bank soal & deduplikasi |
| `progres_modul(modul_id, status)` | Pemantauan modul |

---

## 5. Aturan penghapusan data

Prinsip: **data historis (hasil, jawaban, nilai, pengumpulan) tidak boleh ikut terhapus karena data master diubah atau dihapus.**

| Aturan | Diterapkan pada |
| --- | --- |
| **Soft delete** (`deleted_at`) — cara normal "menghapus" | users, pengajar, peserta, kelas, pertemuan, modul, evaluasi, soal, tugas, butir/kategori aktivitas |
| **ON DELETE RESTRICT** — hapus permanen ditolak bila masih dipakai | semua relasi ke kelas, peserta, pengajar, evaluasi (oleh percobaan), soal & opsi (oleh jawaban), tugas (oleh pengumpulan), berkas |
| **ON DELETE SET NULL** — data dilepas, tidak hilang | `modul/evaluasi/tugas.pertemuan_id` (sama dengan `lepasDariPertemuan()`), `dibuat_oleh`, `diunggah_oleh`, `penilaian_tugas.dinilai_oleh`, `soal.induk_id` |
| **ON DELETE CASCADE** — hanya untuk rincian milik satu induk | opsi soal, link `evaluasi_soal`, konten aktivitas, `tryout`, `modul_file`, jawaban milik percobaan, penilaian milik pengumpulan |
| **Trigger (10)** | Soal/opsi/butir aktivitas yang **sudah dijawab** tidak dapat diubah atau dihapus → perubahan dibuat sebagai versi baru (soal baru dengan `induk_id`, atau butir lama di-soft-delete + butir baru). Pretest/Kuis/TO hanya 1 percobaan. |

**Perbedaan yang disengaja dari perilaku localStorage:** di frontend, menghapus kelas ikut menghapus nilai & hasilnya (`RELASI_KELAS` aksi `hapus`), dan menghapus peserta menghapus nilai/hasilnya. Di database, kelas & peserta di-soft-delete sehingga nilai, jawaban, dan riwayat tetap ada (brief §D.7). Hapus permanen hanya mungkin untuk data yang belum punya riwayat.

---

## 6. Keamanan

1. **Password** hanya sebagai `password_hash()` (bcrypt); CHECK menolak nilai pendek seperti `admin123`. Akun dibuat lewat `database/seeds/buat_akun.php` (password diketik saat dijalankan, tidak disimpan di file).
2. **PDO prepared statement** wajib (`backend/config/database.php`: `ATTR_EMULATE_PREPARES = false`, `ERRMODE_EXCEPTION`).
3. **Transaksi** untuk proses multi-tabel: `db_transaksi()` — mis. menilai tugas (penilaian + status), memulai percobaan (percobaan + baris jawaban), pindah kelas (tutup riwayat + kelas baru), impor data.
4. **User database terbatas** `dellearn_app`: hanya SELECT/INSERT/UPDATE/DELETE/SHOW VIEW pada `dellearn_db` — tidak bisa DROP/ALTER/CREATE. Kredensial hanya di `backend/.env` (diabaikan Git).
5. **Kunci jawaban tidak boleh bocor:** kolom kunci = `opsi_jawaban.is_benar`, `opsi_jawaban.teks_kiri` (pasangan jodoh), `aktivitas_item.teks_pasangan/kunci_benar/kategori_id/urutan` (ordering), `aktivitas_opsi.is_kunci`, `soal.pembahasan`. API peserta (Milestone berikutnya) tidak boleh memilih kolom ini sebelum percobaan berstatus `Selesai`; untuk menjodohkan/ordering, pilihan dikirim sebagai daftar teks yang diacak/diurutkan server, dan jawaban dipetakan di server. Saat ini (frontend lama) semua kunci memang ada di browser — itu yang akan ditutup oleh backend.
6. **Batas akses per kelas:** Pengajar hanya kelas dengan `kelas.pengajar_id` miliknya; Peserta hanya kelas aktifnya di `kelas_peserta` dan baris `percobaan/pengumpulan/progres` miliknya sendiri. Kolom `kelas_id` ada di semua tabel hasil agar filter ini sederhana dan ter-index. Ditegakkan di lapisan API (Milestone 2+).
7. **Riwayat terlindungi:** RESTRICT + trigger (§5); `percobaan.kelas_id` menyimpan kelas saat mengerjakan, sehingga nilai tetap milik kelas lama walau peserta pindah.

---

## 7. View

- **`v_percobaan_terbaik`** — per peserta per evaluasi: jumlah percobaan, jumlah selesai, skor terbaik (termasuk `skor_terbaik_warisan`).
- **`v_rekap_nilai`** — per peserta di kelas aktifnya: tugas (rata-rata nilai tugas dinilai), kuis (rata-rata skor kuis selesai), PTS, PAS (skor TO); komponen tanpa hasil memakai `nilai` dasar; `nilai_akhir` = 20% + 20% + 30% + 30% bila keempatnya ada. Sama dengan `getNilaiEfektif()` + `hitungNilaiAkhir()` — diverifikasi 85/85 peserta identik (DATABASE-TESTING.md).

---

## 8. Ketidaksesuaian dokumentasi vs source code (temuan audit)

| Dokumen | Isi dokumen | Source code aktual | Diikuti DB |
| --- | --- | --- | --- |
| PERANCANGAN §11 ERD `PESERTA_KELAS` | banyak-ke-banyak bebas | satu `kelasId` aktif per peserta | kode (+ riwayat) |
| PERANCANGAN §11 `AKTIVITAS` | entitas sederhana `jenis_aktivitas` | 8 tipe dengan konten terstruktur; Mini Challenge memakai soal | kode |
| PERANCANGAN §11 `PENILAIAN` | menyimpan `nilai_akhir` | nilai akhir dihitung; nilai efektif dari hasil nyata | kode |
| PERANCANGAN §6.7 Kuis | 5–10 soal pilihan ganda | 1–100 soal (jumlah direncanakan pengajar), PG dan Benar/Salah | kode (tanpa batas keras di DB) |
| Brief: Latihan 8–10, Aktivitas 3–5 | rekomendasi | Latihan target bawaan 10; Aktivitas maks. 5/pertemuan, bawaan 4 | disimpan sebagai `target_soal`; batas dijaga backend |
| PROGRESS.md (Login) | akun peserta demo "Budi Santoso"; progres disimulasikan dari status pertemuan | sejak migrasi v2: "Seftia Della"; progres nyata di `dellearn.progresmodul.v1` | kode |
| Frontend `buatHasilAwal()` | — | 20 hasil kuis data awal punya waktu selesai < mulai (fungsi `jam()` memakai `% 8`) | migrasi: selesai disamakan dengan mulai + dilaporkan |
