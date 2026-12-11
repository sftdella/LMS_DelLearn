# M8 Tahap 6b — Rancangan Kolom `sumber` (Penanda Asal Data)

Dibuat 11 Desember 2026. **Status: DISETUJUI pemilik dan DITERAPKAN di Tahap 6c (11 Desember 2026)** — hasil di §13. Migrasi sungguhan belum dijalankan.

Selama penyusunan rancangan ini tidak ada ALTER TABLE, tidak ada perubahan struktur atau isi database, dan migrasi belum dijalankan. Semua pemeriksaan bersifat baca saja (`information_schema`, kode, dan uji).

## 1. Keputusan pemilik yang menjadi dasar

| Nilai `sumber` | Arti |
| --- | --- |
| `data_awal` | Data bawaan aplikasi (isinya sama persis dengan data contoh `script.js` / seed bank soal) |
| `migrasi` | Data dari browser (Chrome Profile 1) yang **bukan** data bawaan |
| `manual` | Data yang dibuat pengguna lewat aplikasi **setelah** migrasi |

Ketentuan lain dari pemilik:

- Kolom `sumber` boleh ditambah pada tabel yang memang membutuhkannya.
- Field telepon tidak ditambah.
- Isi dan relasi data bawaan tidak boleh berubah.

## 2. Kondisi database sebenarnya (diperiksa 11 Desember 2026)

- `dellearn_db` berisi 27 tabel dan 2 view, dengan 10 trigger.
- Hanya tiga tabel yang berisi data:
  - `mata_pelajaran`: 5;
  - `soal`: 600 bank soal dari seed `002_bank_soal.sql`;
  - `opsi_jawaban`: 1.920.
- Tabel lain kosong; data browser belum dimigrasi.

Kolom `sumber` yang **sudah ada**:

| Tabel | Tipe sekarang | Default | Catatan |
| --- | --- | --- | --- |
| `nilai` | `ENUM('data_awal','manual','migrasi')` | `manual` | Sudah sesuai keputusan |
| `percobaan` | `ENUM('aplikasi','migrasi','data_awal')` | `aplikasi` | Memakai `aplikasi`, bukan `manual` |
| `pengumpulan_tugas` | `ENUM('aplikasi','migrasi','data_awal')` | `aplikasi` | Sama seperti `percobaan` |
| `berkas` | `ENUM('upload','migrasi_localstorage','migrasi_indexeddb','migrasi_metadata','aset_bawaan')` | `upload` | **Arti lain:** asal isi file, dipakai importer & diuji `uji_materi` |

Temuan lain yang menentukan rancangan:

- **Semua INSERT di backend menyebut daftar kolom** (23 tempat di `Repositories/`). Tidak ada `SELECT *` di kode aplikasi.
  - Kolom baru dengan DEFAULT otomatis terisi untuk data yang dibuat aplikasi, **tanpa perubahan kode**.
  - Tidak ada query yang ikut berubah bentuk.
- **Aplikasi tidak pernah meng-INSERT `nilai`.** Nilai dasar hanya berasal dari importer; rekap dihitung lewat `v_rekap_nilai`.
- **View tidak memakai `sumber`.**
  - `v_rekap_nilai` dan `v_percobaan_terbaik` menyebut kolomnya satu per satu, jadi kolom baru tidak mengubah keduanya.
  - Rekap tetap menghitung semua data tanpa melihat asalnya, sesuai aturan bisnis sekarang.
- **Trigger tidak memakai `sumber`.**
  - `trg_soal_bu` dan `trg_aitem_bu` hanya menolak perubahan kolom isi (teks/tipe/pembahasan, butir aktivitas) pada soal yang sudah dijawab. Mengisi `sumber` lewat UPDATE tidak ditolak.
  - `trg_percobaan_bi` hanya memeriksa `boleh_diulang`.
- **Bank soal dapat dikenali tepat.** Ke-600 baris memenuhi `kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL`; tidak ada versi turunan (`induk_id`) maupun yang terhapus.
- **API & frontend tidak membaca `sumber`.**
  - `PercobaanRepository` ikut memilih `p.sumber`, tetapi nilainya tidak dikirim ke API.
  - `RekapService` memakai istilah `sumber` (`hasil`/`awal`) untuk hal lain, yaitu asal angka per komponen nilai. Itu bukan kolom database dan tidak diubah.
- **Pengujian:**
  - Tidak ada yang bergantung pada nilai `aplikasi`.
  - Uji yang menulis `nilai` memakai `manual`, nilai yang tetap ada.
  - `uji_materi` memeriksa `berkas.sumber = 'upload'`, kolom yang tidak diubah.
  - `cek_koneksi` menghitung 27 tabel / 2 view; jumlah itu tidak berubah.

## 3. Tabel yang direkomendasikan mendapat kolom `sumber` (9 tabel)

Kriteria: tabel berisi **record utama** yang dapat berasal dari data bawaan, migrasi, atau dibuat manual, dan asalnya tidak dapat diturunkan dari tabel induk.

| Tabel | Isi | Mengapa perlu | Perkiraan dari Profile 1 |
| --- | --- | --- | --- |
| `kelas` | Kelas bimbel | Master data; bawaan & buatan Admin bercampur | 5 `data_awal` |
| `peserta` | Profil peserta | 85 peserta contoh fiktif harus dapat dibedakan dari peserta asli | 85 `data_awal` |
| `pengajar` | Profil pengajar | Sama seperti peserta | 4 `data_awal` |
| `pertemuan` | Pertemuan per kelas | Konten kelas; dibuat Admin/Pengajar | 60 `data_awal` |
| `modul` | Materi | Konten utama | 25 `data_awal` |
| `tugas` | Tugas | Konten utama | 25 `data_awal` |
| `evaluasi` | Pretest, aktivitas, latihan, **kuis**, dan **TO** (satu tabel, kolom `jenis`) | Konten utama; kuis buatan pengguna (#26) & 2 evaluasi Draft harus dikenali | 185 `data_awal`, 3 `migrasi` (152 evaluasi + 26 kuis + 10 TO) |
| `soal` | Bank soal & soal kuis/TO/pretest/latihan | 600 bank soal seed = bawaan; soal baru dari migrasi & dari Kelola Soal harus dibedakan | 600 bank `data_awal`; ±120 soal baru mengikuti evaluasinya (dihitung di dry-run) |

Ditambah satu tabel aktivitas peserta:

| Tabel | Mengapa | Perkiraan |
| --- | --- | --- |
| `progres_modul` | Disebut pemilik dan setara dengan `percobaan` (riwayat belajar peserta yang tampil di pemantauan & dashboard). Data bawaannya tidak ada, tetapi 1 record migrasi (peserta #1) harus dibedakan dari progres yang dicatat aplikasi setelah migrasi. | 0 `data_awal`, 1 `migrasi` |

**Jadi totalnya 9 tabel:** 8 tabel konten/master di atas ditambah `progres_modul`.

Penyelarasan **dua kolom yang sudah ada** (perubahan kecil, juga perlu persetujuan):

| Tabel | Perubahan | Alasan |
| --- | --- | --- |
| `percobaan` | `aplikasi` → `manual`; default `manual` | Satu kosakata di semua tabel, sesuai keputusan. Tabel kosong, jadi tidak ada data yang diubah |
| `pengumpulan_tugas` | Sama | Sama |

`nilai` sudah sesuai dan tidak diubah.

## 4. Tabel yang tidak perlu diubah

| Tabel | Alasan |
| --- | --- |
| `tryout` | Perluasan 1:1 dari `evaluasi` (PK = `evaluasi_id`); asal TO dibaca dari `evaluasi.sumber` |
| `aktivitas_item`, `aktivitas_kategori`, `aktivitas_opsi` | Isi aktivitas, selalu dibuat & dihapus bersama evaluasinya; asal = `evaluasi.sumber` |
| `opsi_jawaban` | Bagian dari satu soal; asal = `soal.sumber` |
| `evaluasi_soal` | Tabel penghubung (evaluasi ↔ soal), tanpa isi sendiri |
| `modul_file` | Penghubung modul ↔ berkas; asal = `modul.sumber` |
| `kelas_peserta` | Riwayat keanggotaan (`bergabung_pada`, `keluar_pada`, `status`). Keanggotaan awal ikut dari `peserta`; perpindahan setelahnya tercatat sebagai baris baru dengan waktunya sendiri |
| `penilaian_tugas` | 1:1 dengan `pengumpulan_tugas` yang sudah bertanda; penilai & waktunya sudah tercatat (`dinilai_oleh`, `dinilai_oleh_nama`, `dinilai_pada`) |
| `jawaban_peserta`, `jawaban_aktivitas` | Rincian satu percobaan; asal = `percobaan.sumber` |
| `nilai` | Sudah punya kolom yang sesuai |
| `berkas` | Sudah punya kolom asal file dengan arti lain (`upload`/`migrasi_*`/`aset_bawaan`). Mengubahnya akan memengaruhi importer & `uji_materi`; tidak perlu |
| `users` | Akun dibuat setelah migrasi lewat `buat_akun.php`, jadi semuanya otomatis "manual". Akun tidak ikut migrasi |
| `mata_pelajaran` | 5 data acuan tetap dari seed, tidak dapat ditambah lewat aplikasi |
| `migrasi_peta_id` | Catatan proses migrasi itu sendiri |

## 5. Rancangan struktur kolom

Untuk semua tabel baru dan dua tabel yang diselaraskan:

```sql
sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual'
```

- **Tipe ENUM**: sama dengan kolom `nilai.sumber` yang sudah ada (urutan nilai juga sama). Nilai lain ditolak database (strict mode aktif).
- **NOT NULL DEFAULT `manual`**:
  - data yang dibuat aplikasi setelah migrasi otomatis `manual` tanpa mengubah kode Repository;
  - data lama aplikasi tidak pernah menghasilkan NULL.
- **Letak:** sebelum `created_at`, mengikuti `nilai`.
- **Tanpa index:** kolom hanya untuk identifikasi/laporan, belum dipakai sebagai filter. Index dapat ditambah kemudian bila dibutuhkan.
- **Tidak masuk UNIQUE mana pun**, sehingga aturan nama/kode unik tidak berubah.

**Arti `sumber` = asal pembuatan record, bukan status perubahan.**

- Record `data_awal` yang kemudian diedit pengguna tetap `data_awal`. Waktu perubahannya terlihat di `updated_at`.
- Dengan begitu UPDATE di semua Service tidak perlu diubah dan asal data tidak hilang.
- Bila pemilik ingin "diedit = manual", setiap UPDATE di 9 Service harus diubah. Itu perubahan perilaku yang tidak direkomendasikan.

## 6. Cara penandaan

| Asal | Cara | Pelaksana |
| --- | --- | --- |
| **Bank soal seed** (600) | Setelah kolom ditambah: `UPDATE soal SET sumber='data_awal' WHERE kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL` (harus tepat 600 baris). `002_bank_soal.sql` diberi `sumber='data_awal'` agar instalasi baru sama | Skrip perubahan skema |
| **Data bawaan dari browser** | Importer: `data_awal` bila koleksi tidak tersimpan atau record identik dengan data bawaan (`identikBawaan`, sudah dibuat di Tahap 6a) | `import_localstorage.php` |
| **Data browser bukan bawaan** | Importer: `migrasi` | `import_localstorage.php` |
| **Soal dari migrasi** | Mengikuti asal evaluasi/kuis/TO-nya. Soal bank yang dipakai ulang tetap `data_awal` (tidak di-INSERT ulang) | `import_localstorage.php` |
| **Data baru lewat aplikasi** | DEFAULT `manual` (tanpa kode baru) | Database |

Pengaman importer: sebelum menulis, importer memastikan kolom `sumber` ada di ke-9 tabel. Bila belum ada, `--execute` ditolak. Ini mencegah data migrasi terlanjur bertanda `manual` karena DEFAULT. Dry-run tetap dapat berjalan dan melaporkan kolom yang belum ada.

## 7. Dampak perubahan

| Bagian | Dampak |
| --- | --- |
| Foreign key & relasi | **Tidak ada.** Kolom baru bukan FK; FK, ON DELETE, dan index yang ada tidak disentuh. ID & AUTO_INCREMENT tetap |
| INSERT | Tanpa perubahan kode: semua INSERT menyebut kolomnya, jadi kolom baru memakai DEFAULT `manual` |
| UPDATE | Tanpa perubahan (`sumber` tidak ikut diubah, lihat §5) |
| DELETE / hapus lunak | Tanpa perubahan; baris terhapus tetap menyimpan asalnya |
| Versi soal (soal yang sudah dijawab diedit → baris versi baru) | Versi baru otomatis `manual`; versi lama tetap dengan asalnya. Sesuai arti "dibuat pengguna setelah migrasi" |
| Service PHP & endpoint API (71 rute) | **Tidak berubah.** Format JSON tidak memuat `sumber`, jadi kontrak API tetap |
| CRUD Admin, Pengajar, Peserta | Tidak berubah |
| Frontend (`script.js`, `api.js`, HTML/CSS) | Tidak berubah |
| Dashboard, rekap nilai, laporan, view | Tidak berubah. View menyebut kolomnya satu per satu; tidak ada filter berdasarkan `sumber`; data bawaan tetap ikut dihitung seperti sekarang (aturan bisnis tetap) |
| Trigger | Tidak berubah dan tidak menghalangi pengisian `sumber` |
| `import_localstorage.php` | Perlu diperbarui: isi `sumber` untuk 9 tabel lewat `sumberData()` yang sudah ada, soal mengikuti evaluasinya, pengaman kolom (§6). `percobaan`/`pengumpulan_tugas` tetap `data_awal`/`migrasi` |
| `simulasi_db.php` (dry-run) | Tanpa perubahan: membaca kolom, tipe ENUM, & DEFAULT langsung dari `information_schema` |
| Seed | `002_bank_soal.sql` menambah `sumber` pada INSERT soal; `001_mata_pelajaran.sql` tetap |
| `database/schema.sql` | Disamakan dengan database (seperti perubahan 001 di M7) |
| Pengujian regresi | Tidak ada uji yang bergantung pada `aplikasi`. Tambahan uji: default `manual` untuk data baru, bank soal `data_awal`, versi soal baru `manual`, `percobaan`/`pengumpulan` baru `manual` |

## 8. Strategi perubahan skema yang aman

Semua langkah di bawah **belum dijalankan**. Langkah 1–7 baru dikerjakan setelah rancangan ini disetujui.

1. **Snapshot sebelum** (baca saja):
   - jumlah baris, AUTO_INCREMENT, dan `CHECKSUM TABLE` semua tabel;
   - sidik isi `soal` per kolom lama: `COUNT(*)` + `SUM(CRC32(CONCAT_WS('|', id, tipe, teks, pembahasan, mata_pelajaran_id, kelas_id, bank_pertemuan, ref_bank, induk_id, hash_konten, dibuat_oleh, created_at, updated_at, deleted_at)))`;
   - jumlah FK (`REFERENTIAL_CONSTRAINTS`), jumlah trigger (10), dan isi view.
2. **Backup penuh** `dellearn_db` dengan `mysqldump --single-transaction --routines --triggers` ke `database/migrations/ekspor/` (diabaikan Git).
3. **Skrip perubahan** `database/perubahan/002_m8_kolom_sumber.sql`, dijalankan sebagai root seperti perubahan 001:

   ```sql
   -- 9 tabel baru (contoh satu; sama untuk pengajar, peserta, pertemuan, modul, tugas, evaluasi, soal, progres_modul)
   ALTER TABLE kelas ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER status;
   -- Bank soal seed → data_awal (harus tepat 600 baris; bila tidak, hentikan & rollback)
   UPDATE soal SET sumber = 'data_awal' WHERE kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL;
   -- Penyelarasan aplikasi → manual (dua langkah agar aman bila tabel sudah berisi)
   ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';
   UPDATE percobaan SET sumber = 'manual' WHERE sumber = 'aplikasi';
   ALTER TABLE percobaan MODIFY sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';
   -- (sama untuk pengumpulan_tugas)
   ```

   Semua tabel yang diubah sekarang kosong kecuali `soal` (600 baris), jadi perubahan berlangsung singkat.
4. **Verifikasi sesudah** (perubahan gagal bila salah satu tidak terpenuhi):
   - jumlah baris & AUTO_INCREMENT sama;
   - sidik isi `soal` (kolom lama) sama;
   - `CHECKSUM TABLE` tabel yang tidak diubah sama;
   - 600 `soal.sumber = 'data_awal'`, 0 NULL;
   - FK, trigger (10), dan view (2) sama dan dapat di-SELECT;
   - `information_schema` menunjukkan 13 kolom `sumber` (4 lama + 9 baru) dengan tipe & default yang benar (`berkas` tetap).
5. **Perbarui kode pendukung:** importer (§6), seed `002`, dan `schema.sql`.
6. **Uji:**
   - dry-run Profile 1: target 0 masalah, 0 penulisan, dan jumlah `data_awal`/`migrasi` per tabel dilaporkan;
   - uji baru untuk default `manual`;
   - regresi lengkap: M1–M7 828, M8 T2 54, T3 145, T4 95, T5 109, mode lokal 7, validasi 82 + 36.
7. Laporan ke pemilik. **Migrasi sungguhan tetap menunggu persetujuan terpisah.**

## 9. Rollback

- **Tanpa kehilangan data aplikasi**: yang dihapus hanya kolom penanda yang baru ditambah. Skrip `database/perubahan/002_m8_kolom_sumber_rollback.sql`:

  ```sql
  ALTER TABLE kelas DROP COLUMN sumber;   -- dst. untuk 9 tabel yang ditambah
  ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','migrasi','data_awal','manual') NOT NULL DEFAULT 'aplikasi';
  UPDATE percobaan SET sumber = 'aplikasi' WHERE sumber = 'manual';
  ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','migrasi','data_awal') NOT NULL DEFAULT 'aplikasi';
  -- (sama untuk pengumpulan_tugas)
  ```

- Seed `002`, importer, dan `schema.sql` dikembalikan ke versi sebelumnya.
- **Bila rollback sebagian gagal**: pulihkan dari backup langkah 2 (`mysql dellearn_db < backup.sql`). Setelah itu verifikasi snapshot langkah 1 harus sama persis.
- Rollback **sebelum** migrasi tidak menghilangkan apa pun (tabel masih kosong). Rollback **sesudah** migrasi hanya menghilangkan penanda asal; isi dan relasi tetap utuh.

## 10. Analisis: apa yang dipertahankan

| Hal | Dipertahankan? | Penjelasan |
| --- | --- | --- |
| Data lama (600 soal, 1.920 opsi, 5 mapel) | Ya | Hanya kolom baru; isi kolom lama diverifikasi lewat sidik CRC sebelum/sesudah |
| Seluruh ID & AUTO_INCREMENT | Ya | ADD COLUMN tidak mengubah PK maupun AUTO_INCREMENT; diverifikasi di langkah 4 |
| Seluruh relasi | Ya | Tidak ada FK yang ditambah, diubah, atau dihapus |
| Data bawaan | Ya | Isi & relasi tidak diubah; hanya ditandai `data_awal` (keputusan 9) |
| Data hasil migrasi | Ya | Ditandai `migrasi` oleh importer; isinya sama dengan dry-run Tahap 6a |
| Data manual setelah migrasi | Ya | DEFAULT `manual`; tidak ada kode yang perlu mengisinya |

## 11. Risiko dan penanganannya

| Risiko | Penanganan |
| --- | --- |
| Migrasi dijalankan **sebelum** kolom ada → data migrasi bertanda `manual` | Pengaman importer: `--execute` ditolak bila kolom belum lengkap |
| UPDATE bank soal mengenai baris yang salah | Syarat tepat (`kelas_id IS NULL` + `ref_bank` + `dibuat_oleh IS NULL`), harus tepat 600 baris, dicek sebelum lanjut |
| Data `data_awal` diedit pengguna tetap `data_awal` | Disengaja (§5): `sumber` = asal; perubahan terlihat di `updated_at`. Perlu konfirmasi pemilik |
| Perubahan nilai `aplikasi` → `manual` | Tabel kosong dan tidak ada kode/uji yang memakai `aplikasi`. Bila pemilik memilih tidak menyelaraskan, `aplikasi` dianggap sama dengan `manual` dan dua tabel itu tidak disentuh |
| `berkas.sumber` memakai kosakata berbeda | Dibiarkan (arti berbeda: asal isi file). Dicatat di dokumentasi agar tidak tertukar |
| Istilah `sumber` di respons rekap (`hasil`/`awal`) mirip nama kolom | Tidak diubah; hanya dicatat di dokumentasi |
| Laporan masih menghitung data bawaan (85 peserta contoh) | Sama seperti sekarang. Memisahkan atau menyembunyikan data bawaan di laporan adalah **perubahan aturan bisnis** dan tidak termasuk rancangan ini |
| Instalasi baru dari seed menandai bank soal `manual` | Seed `002` diperbarui di langkah 5 |

Tidak ditemukan risiko kehilangan data. Rancangan tidak mengubah perilaku aplikasi maupun aturan bisnis yang ada.

## 12. Perlu persetujuan pemilik

1. Daftar 9 tabel yang mendapat kolom: `kelas`, `peserta`, `pengajar`, `pertemuan`, `modul`, `tugas`, `evaluasi`, `soal`, `progres_modul`.
2. Penyelarasan `percobaan` & `pengumpulan_tugas`: `aplikasi` → `manual`. Alternatifnya dibiarkan apa adanya.
3. Arti `sumber` = asal pembuatan; data bawaan yang diedit tetap `data_awal`.
4. Menjalankan langkah 1–7 §8 (backup, ALTER sebagai root, verifikasi, pembaruan importer/seed/schema, uji).

## 13. Hasil penerapan (M8 Tahap 6c, 11 Desember 2026)

Keputusan pemilik:

- 9 tabel disetujui;
- `aplikasi` → `manual` disetujui;
- `sumber` = asal pembuatan, data bawaan yang diedit tetap `data_awal`;
- telepon tidak ditambah.

### 1. Backup

`database/migrations/ekspor/dellearn_db-backup-sebelum-6c-20261211.sql` (diabaikan Git):

- dibuat dengan `mysqldump --single-transaction --routines --triggers`, 1 baris per INSERT;
- SHA-256 `979AF59A…F187`;
- isinya 27 tabel, 2 view, 10 trigger, dan 2.525 baris (soal 600, opsi 1.920, mapel 5).
- **Diuji pulih** ke database sementara terpisah (lalu dihapus): tabel, baris, ID, sidik isi, AUTO_INCREMENT, FK, index, trigger, dan CHECK identik dengan aslinya. Satu-satunya beda adalah teks definisi view, yang memuat nama database.

### 2. Gladi di salinan

Perubahan 002 dan rollback dijalankan lebih dulu di database sementara yang dipulihkan dari backup.

- Gladi pertama menemukan masalah: UPDATE penanda ikut mengubah `soal.updated_at` (`ON UPDATE CURRENT_TIMESTAMP`).
- Perbaikannya: setiap UPDATE penanda memakai `updated_at = updated_at`.
- Gladi kedua: hanya definisi kolom yang berubah; rollback mengembalikan semuanya identik.

### 3. Perubahan di `dellearn_db`

Dijalankan sebagai root, setelah memastikan database masih identik dengan saat backup.

- 9 kolom baru;
- `percobaan` dan `pengumpulan_tugas` diselaraskan;
- 13 kolom `sumber`: 12 kolom `ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual'` ditambah `berkas` (tetap).
- **Bank soal:** syarat `kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL` mengenai 600 dari 600 baris (`ref_bank` unik 600). Sesudah perubahan: 600 `data_awal`, 0 lainnya. Isi, pembahasan, opsi, dan `updated_at` tidak berubah.
- **Pembandingan sebelum/sesudah:** baris, ID (min/maks/jumlah), sidik isi kolom lama semua tabel, AUTO_INCREMENT, 56 FK, 112 index, 10 trigger, 2 view, dan 24 CHECK **identik**. Yang berubah hanya 11 definisi kolom (9 baru + 2 diselaraskan).

### 4. File proyek

- `database/schema.sql` disamakan.
  - Instalasi bersih `schema.sql` + seed di database sementara menghasilkan struktur identik dengan `dellearn_db`, dengan 600 bank soal `data_awal`.
- `seeds/002_bank_soal.sql` dibangkitkan ulang lewat `tools/generate-bank-soal.js`.
  - Hasilnya identik byte demi byte dengan seed lama, hanya ditambah `sumber = 'data_awal'` di 600 INSERT.
- `import_localstorage.php`:
  - mengisi `sumber` di 12 tabel; soal baru mengikuti asal pemakainya;
  - pengaman: kolom harus lengkap, bank soal harus `data_awal`, Chrome Default ditolak, koleksi lama/asing ditolak, dan `--execute` hanya untuk Profile 1;
  - `EKSEKUSI_DIIZINKAN = false` tetap.

### 5. Dry-run Profile 1

- 2.044 record → 4.471 baris dan 9.177/9.177 relasi — sama dengan Tahap 6/6a;
- 0 duplikat/CHECK/trigger/kolom gagal;
- 0 perintah tulis; snapshot database sama sebelum/sesudah dry-run.

Penanda sumber per tabel:

| Tabel | `data_awal` | `migrasi` |
| --- | ---: | ---: |
| kelas | 5 | 0 |
| peserta | 85 | 0 |
| pengajar | 4 | 0 |
| pertemuan | 60 | 0 |
| modul | 25 | 0 |
| tugas | 25 | 0 |
| evaluasi (termasuk kuis & TO) | 185 | 3 |
| soal baru | 100 | 20 |
| progres_modul | 0 | 1 |
| nilai | 85 | 0 |
| percobaan | 1.409 | 7 |
| pengumpulan_tugas | 149 | 1 |
| bank soal (sudah ada, dipakai ulang) | 600 | — |

### 6. Pengujian

| Uji | Hasil |
| --- | --- |
| Kolom `sumber` lewat API (`uji_sumber.php`, scratchpad): struktur 13 kolom & ENUM konsisten; data baru dari 11 jalur API → `manual`; respons API tanpa `sumber`; kelas, peserta, dan tugas `data_awal` yang diedit tetap `data_awal`; versi soal baru `manual`, versi lama utuh; bank soal tidak berubah; data uji dibersihkan | 28/0 |
| Pengaman importer: `--execute` → exit 4; ekspor Chrome Default → exit 3; koleksi lama `banksoal` → exit 3. Uji alat dry-run Tahap 6 | 13/0 |
| Regresi M1–M7 | 828/0 |
| M8 Tahap 2 / 3 / 4 / 5 / mode lokal | 54/0, 145/0, 95/0, 109/0, 7/0 |
| Validasi API / validator frontend (Tahap 6a) | 82/0, 36/0 |

Setelah semua uji, database identik dengan keadaan sesudah perubahan (selain AUTO_INCREMENT yang selalu maju oleh uji):

- akun 0, berkas 0;
- storage hanya file kunci.

### 7. Catatan

- Soal yang identik dalam satu kelas dipakai ulang. Asalnya mengikuti pemakai **pertama**: data bawaan diproses lebih dulu, sehingga soal yang sama dengan data bawaan tetap `data_awal`.
- Pengaman "kolom belum lengkap" tidak dapat diuji langsung tanpa membuang kolom di database aktif. Kondisinya diperiksa dengan kueri yang sama oleh `uji_sumber.php`.