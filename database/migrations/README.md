# Migrasi data lama (localStorage + IndexedDB) → `dellearn_db`

**Status (M8 Tahap 6e, 11 Desember 2026, 15.24 WIB): MIGRASI SUDAH DIJALANKAN — satu kali, berhasil.** 2.044 record → 4.471 baris, 9.177 relasi, 10 file, tepat 20 normalisasi waktu. Importer dikunci kembali (`EKSEKUSI_DIIZINKAN = false`). **Jangan dijalankan lagi:** importer kini menolak (kode 3) karena `dellearn_db` sudah berisi data. Akun pengguna belum dibuat. Lihat `docs/M8-MIGRATION-EXECUTION.md` (pelaksanaan & verifikasi), `docs/M8-MIGRATION-PREFLIGHT.md`, `docs/M8-MIGRATION-AUDIT.md`, `docs/M8-MIGRATION-MAPPING.md`, `docs/M8-MIGRATION-DRY-RUN.md`.

| File migrasi (`ekspor/`, diabaikan Git) | SHA-256 |
| --- | --- |
| `dellearn-lengkap-profile1-20261211.json` — **satu-satunya file yang diterima `--execute`** | `9d6c01573e0af3b2f49278e6b84b5580345b6af4c472adbf8056b903cb31c399` |
| `dellearn_db-backup-sebelum-migrasi-6d-20261211.sql` — backup database saat preflight | `0702e9c0740d596c7f737e21dff088af40f01822efbbb8ff771c07115ca4c860` |
| `dellearn_db-backup-tepat-sebelum-6e-20261211.sql` — backup terakhir tepat sebelum migrasi (lulus uji pulih) | `42476a2331b114f540a87194c1b38ba732ec0ae06c569b3678a500a0fafa0bad` |
| `migrasi-execute-6e-20261211.txt` — keluaran lengkap `--execute` | `0879e9b70e185fe283af093515468fd3282573f3d0f130e23128974d3adf9efc` |

Prinsip:

- Data di browser **tidak pernah** diubah atau dihapus (semua alat hanya membaca).
- Tidak ada migrasi otomatis. Impor default = **dry-run murni**:
  - koneksi `READ ONLY`;
  - setiap INSERT hanya disimulasikan di memori oleh `simulasi_db.php` terhadap struktur database sebenarnya;
  - tidak ada INSERT/UPDATE/DELETE, AUTO_INCREMENT tidak berubah, dan tidak ada file ditulis.
  - "Mode uji" lama (INSERT + ROLLBACK) dihapus, karena tetap melakukan INSERT dan menaikkan AUTO_INCREMENT.
- `--execute` **dikunci** oleh konstanta `EKSEKUSI_DIIZINKAN = false` di `import_localstorage.php`; konstanta ini hanya diubah atas persetujuan eksplisit pemilik. Bila dibuka:
  - hanya berjalan bila tabel data `dellearn_db` masih kosong (hanya seed), sehingga tidak ada data ganda/tertimpa;
  - satu transaksi: satu kesalahan = seluruh impor dibatalkan (file yang sempat ditulis ikut dihapus).
- **Penanda asal `sumber`** (M8 Tahap 6c, perubahan `database/perubahan/002_m8_kolom_sumber.sql`):
  - Importer mengisi `data_awal` (record identik dengan data bawaan, lihat `identikBawaan`) atau `migrasi` di kelas, peserta, pengajar, pertemuan, modul, tugas, evaluasi (termasuk kuis & TO), soal (mengikuti pemakainya), progres_modul, nilai, percobaan, dan pengumpulan_tugas.
  - Data yang kelak dibuat aplikasi otomatis `manual` (DEFAULT).
- **Importer menolak berjalan (kode keluar 3)** bila:
  - kolom `sumber` belum lengkap, atau bank soal belum semuanya `data_awal`;
  - file berasal dari ekspor **Chrome Default** (arsip saja);
  - ada koleksi lama/asing (`kuis.v1`, `tugas.v1`, `banksoal.v1` tidak pernah masuk `koleksi`);
  - `--execute` memakai file selain ekspor Chrome Profile 1, atau file yang SHA-256-nya bukan `SHA256_EKSPOR_DISETUJUI` (Tahap 6d);
  - proses impor lain sedang berjalan (`GET_LOCK`), atau — untuk `--execute` — folder storage `migrasi/` sudah berisi file (Tahap 6d).
- **Normalisasi waktu** (Tahap 6d): catatan dengan `selesai` < `mulai` harus **tepat** sama dengan `NORMALISASI_WAKTU_DISETUJUI` (20 ID hasil kuis data awal). Hanya `selesai` yang diubah (= `mulai`); setiap catatan dilaporkan per ID.
- **Gerbang eksekusi** (Tahap 6d): record yang dilewati, relasi tidak ditemukan, file yang dirujuk tidak tersedia, waktu kosong, jawaban yang tidak dapat dipetakan, atau normalisasi di luar persetujuan → dry-run keluar kode 1 dan `--execute` di-rollback. Dulu hal-hal ini hanya peringatan.
- Akun login tidak pernah dibuat importer.

## Langkah

```text
1. Browser   database/migrations/export-localstorage.html  →  dellearn-ekspor-YYYYMMDD.json
             (Tahap 6: backup diambil dari salinan profil Chrome, format sama — lihat docs/M8-MIGRATION-AUDIT.md §2)
2. Node      node database/migrations/tools/lengkapi-ekspor.js <ekspor.json> <lengkap.json>
3. PHP       C:\xampp\php\php.exe database\migrations\import_localstorage.php <lengkap.json> [--laporan=<laporan.json>]   ← dry-run
4. Periksa laporan (jumlah per koleksi, relasi, CHECK/UNIQUE/trigger, peringatan, bukti tanpa penulisan).
5. (DIKUNCI) --execute — hanya setelah persetujuan pemilik
```

1. **Ekspor** — buka `export-localstorage.html` di browser **dan alamat yang sama** dengan yang dipakai membuka DelLearn (file:// atau http://…). Halaman menampilkan kunci `dellearn.*` yang ditemukan, lalu tombol *Unduh* menyimpan JSON (localStorage apa adanya + isi file IndexedDB `dellearn.files` sebagai data URL). Halaman memeriksa keberadaan IndexedDB dengan `indexedDB.databases()` agar tidak membuat database baru. Simpan file di `database/migrations/ekspor/` (folder ini diabaikan Git karena berisi data pribadi peserta).
2. **Lengkapi** — aplikasi tidak menyimpan koleksi yang belum pernah diubah (memakai data bawaan `DATA_AWAL`). `lengkapi-ekspor.js` menjalankan `assets/js/script.js` di sandbox Node pada **salinan** data: menjalankan `migrasiData()` aplikasi (skema → v8), membaca setiap koleksi lewat `getKoleksi()`/`getKelasTersimpan()` (tersimpan = apa adanya, belum = bawaan), dan mematerialisasi soal TO yang belum disusun lewat `getSoalTO()`. Keluaran menandai koleksi mana yang tersimpan vs bawaan.
3. **Dry-run** — lihat laporan. Kode keluar 0 = lulus (termasuk gerbang eksekusi), 1 = ada masalah atau gerbang ditolak (dicetak), 2 = file masukan salah, 3 = ditolak pemeriksaan awal, 4 = `--execute` dikunci.
4. **Impor (`--execute`)** — dikunci; hanya atas persetujuan pemilik.

## Pemetaan koleksi → tabel

| Koleksi lama | Tabel baru | ID lama |
| --- | --- | --- |
| `dellearn.pengajar.v1` | `pengajar` (mapel → `mata_pelajaran_id`) | dipertahankan |
| `dellearn.kelas.v1` | `kelas` ("SMP Kelas 8" → `tingkat` 8; `pengajar` nama lama → `pengajar_id`) | dipertahankan |
| `dellearn.peserta.v1` | `peserta` + `kelas_peserta` (Aktif) | dipertahankan |
| `dellearn.pertemuan.v1` | `pertemuan` (`komponen[]` → `komponen_siap` SET) | dipertahankan |
| `dellearn.modul.v1` | `modul` + `modul_file` + `berkas` (PDF/gambar) | dipertahankan |
| `dellearn.evaluasi.v1` | `evaluasi` (pretest/aktivitas/latihan) + `aktivitas_*` + `soal`/`opsi_jawaban`/`evaluasi_soal` | dipertahankan |
| `dellearn.kuis.v2` | `evaluasi` (jenis kuis) + soal | **baru** → `migrasi_peta_id` |
| `dellearn.to.v1` | `evaluasi` (jenis tryout) + `tryout` + soal (disusun, atau otomatis dari bank) | **baru** → `migrasi_peta_id` |
| `dellearn.tugas.v2` | `tugas` (+ `berkas` dokumentasi soal) | dipertahankan |
| `dellearn.nilai.v1` | `nilai` | dipertahankan |
| `dellearn.hasil.v1` jenis pretest/aktivitas/latihan/kuis/to | `percobaan` + `jawaban_peserta` / `jawaban_aktivitas` | dipertahankan (= `percobaan.id`) |
| `dellearn.hasil.v1` jenis tugas | `pengumpulan_tugas` (+ `penilaian_tugas` bila Dinilai, + `berkas`) | dipertahankan |
| `dellearn.progresmodul.v1` | `progres_modul` | dipertahankan |
| IndexedDB `dellearn.files` (`fileId`) | file di `backend/storage/uploads/migrasi/…` + `berkas.legacy_file_id` | kunci lama dicatat |
| `dellearn.kuis.v1`, `tugas.v1`, `banksoal.v1` | tidak dimigrasi (sudah dipindah aplikasi ke v2) — dilaporkan | — |
| `dellearn.auth.v1`, `dellearn.schema.v1`, sessionStorage | tidak dimigrasi (sesi/metadata) | — |
| Akun demo (`AKUN_DEMO` di kode) | tidak dimigrasi → buat dengan `database/seeds/buat_akun.php` | — |

## Penanganan khusus

- **Soal**: dinormalkan seperti `normalisasiSoal()` lalu di-hash (SHA-256 isi). Soal yang identik dengan soal bank (seed 002) **dipakai ulang**, tidak disalin; salinan dengan `ref` bank yang isinya berubah dibuat sebagai soal baru dengan `induk_id` → soal bank.
- **Hasil dengan salinan soal** (`hasil.soal`): soal versi saat dikerjakan dibuat/dipakai ulang, jawaban dipetakan per pilihan (menjodohkan: per pernyataan kiri).
- **Hasil data awal** (`awal: true`) hanya berisi ringkasan skor (tanpa jawaban per soal) → `percobaan` tanpa baris jawaban, `sumber = data_awal` (bila identik dengan data bawaan).
- **Percobaan ulang** aktivitas/latihan: data lama hanya menyimpan percobaan terakhir + `skorTerbaik` → satu baris `percobaan` (`percobaan_ke` = jumlah percobaan) dan `skor_terbaik_warisan` bila skor terbaik > skor terakhir.
- **Jawaban aktivitas** (bukan challenge) tidak punya salinan konten → dipetakan ke konten saat ini; bila jumlah butir tidak cocok, rincian dilewati (skor tetap) dan dilaporkan.
- **File**: data URL (localStorage) → file; `fileId` → isi dari ekspor IndexedDB; PDF contoh tanpa isi → disalin dari `assets/pdf/` (`sumber = aset_bawaan`); selain itu hanya metadata (`path_simpan` NULL) + peringatan. Isi identik (SHA-256 sama) disimpan sekali.
- **Pindah kelas**: bila peserta punya nilai/hasil/progres di kelas selain kelas aktifnya → baris `kelas_peserta` berstatus `Keluar` (dilaporkan).
- **Waktu tidak konsisten** (selesai < mulai): waktu mulai dipertahankan, selesai disamakan dengan mulai, dilaporkan per ID. Ditemukan pada tepat 20 hasil kuis data awal (fungsi `jam()` di `buatHasilAwal()` memakai `% 8`), disetujui pemilik; di luar daftar itu ditolak.
- **Data yatim** (merujuk kelas/peserta/item yang sudah tidak ada) dilaporkan dan **menolak impor** lewat gerbang eksekusi (Tahap 6d). Data Profile 1 tidak memiliki data yatim.

## Potensi duplikat yang diperiksa

Email & NIS peserta, email/NIP/nama pengajar, nama kelas, dan kunci hasil (peserta + jenis + item) — dilaporkan sebagai peringatan; constraint UNIQUE di database akan menolak duplikat yang tersisa sehingga impor batal (bukan diam-diam tertimpa).

## Hasil uji alat (10 Desember 2026, data uji — bukan data asli; memakai "mode uji" lama yang kini sudah diganti dry-run)

Data uji dibuat dengan memanggil fungsi aplikasi sendiri di sandbox (peserta demo mengerjakan pretest, latihan 2×, kuis setengah jalan, 4 aktivitas, mengumpulkan tugas upload; admin memindahkan peserta #2; pengajar menyusun soal TO PTS kelas 1).

- Mode uji `dellearn_db`: lulus tanpa galat; 20 peringatan waktu + 1 riwayat kelas; tidak ada data tersimpan.
- `--execute` di database sementara `dellearn_uji_tmp`: tersimpan 1.416 percobaan, 150 pengumpulan, 29 jawaban soal, 11 jawaban aktivitas, 11 berkas; **`v_rekap_nilai` identik dengan `getNilaiEfektif()` aplikasi untuk 85/85 peserta**; `--execute` kedua ditolak. Database sementara & file uji sudah dihapus.
