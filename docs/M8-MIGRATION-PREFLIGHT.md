# M8 Tahap 6d — Persiapan Akhir Migrasi (Preflight)

**Tanggal:** 11 Desember 2026
**Status:** **SIAP DIMIGRASI — menunggu persetujuan eksplisit pemilik.** Migrasi sungguhan **belum** dijalankan, `EKSEKUSI_DIIZINKAN = false`, `--execute` tidak dijalankan, akun belum dibuat.

Tahap ini hanya memeriksa, membuat backup, menjalankan simulasi, dan mendokumentasikan. Database utama tidak menerima data migrasi. Data browser (LocalStorage/IndexedDB) tidak disentuh.

---

## 1. Ringkasan

| Pemeriksaan | Hasil |
| --- | --- |
| Audit ulang file ekspor Profile 1 | 52/0 |
| Backup database sebelum migrasi | Dibuat dan **lulus uji pulih** (identik) |
| Dry-run akhir | 2.044 record → 4.471 baris, 9.177/9.177 relasi, 0 masalah, 0 penulisan |
| Normalisasi waktu | **Tepat 20**, ID sama dengan daftar yang disetujui |
| Snapshot database sebelum/sesudah dry-run | Identik |
| Uji perlindungan importer (baru) | 29/0 |
| Regresi | Semua lulus (lihat §7) |
| Kondisi database utama | Belum ada data migrasi; seed utuh; storage bersih |

---

## 2. File sumber

| File (`database/migrations/ekspor/`, diabaikan Git) | SHA-256 | Peran |
| --- | --- | --- |
| `dellearn-lengkap-profile1-20261211.json` (836.680 byte) | `9d6c01573e0af3b2f49278e6b84b5580345b6af4c472adbf8056b903cb31c399` | **File yang akan dimigrasikan.** Hash ini dikunci di importer (`SHA256_EKSPOR_DISETUJUI`) |
| `dellearn-backup-chrome-profile1-20261211.json` (878.860 byte) | `944410602625799dbb45ef2d1d04cf9b2e429dbb5a6b6124ce87de6a523b27f6` | Backup mentah Profile 1 (sumber file lengkap). Cocok dengan `.meta.json` |
| `dellearn-backup-chrome-default-20261211.json` | `b5d2eec69adbf9889bcbccfd6a57f54476bb532adb09acbf6d7b1b5ea743c850` | Arsip Chrome Default — **tidak dimigrasi** |

Pemeriksaan tambahan: file lengkap diturunkan ulang dari backup mentah dengan `lengkapi-ekspor.js`. Hasilnya identik, kecuali stempel waktu `dibuat`. Artinya file lengkap memang berasal dari backup Profile 1 dan tidak diubah tangan.

---

## 3. Audit ulang file ekspor (52/0)

| No. | Pemeriksaan | Hasil |
| --- | --- | --- |
| 1 | File tersedia & terbaca | Ya (file lengkap & backup mentah) |
| 2 | Metadata asal | Google Chrome, **Profile 1**, `http://127.0.0.1:5500`, diekspor `2026-12-11T04:02:30.968Z`. `sumber.file` = backup Profile 1, tanpa jejak "default" |
| 3 | Hash SHA-256 | Dicatat (§2); hash backup mentah = `meta.sha256`, ukuran = `meta.ukuran` |
| 4 | Struktur JSON | `format = dellearn-ekspor-lengkap`, versi 1; semua bagian ada; skema aplikasi v8 → v8 (tanpa migrasi aplikasi tambahan) |
| 5 | Koleksi lama/asing | Tidak ada. Koleksi = tepat 12 koleksi sah. `kuis.v1`, `tugas.v1` di `kunciDiabaikan`; `banksoal.v1` dikecualikan `lengkapi-ekspor.js` dan tidak dipakai migrasi aplikasi. Ketiganya tetap ada di backup mentah |
| 6 | Duplikasi ID | 0 di 12 koleksi. Email/NIS peserta, email/NIP pengajar, kode & nama kelas, hasil (peserta+jenis+item), nilai (peserta+kelas) semua unik. Email yang dipakai peserta sekaligus pengajar: 0 |
| 7 | Relasi | 8.241 rujukan data sumber diperiksa: kelas→pengajar, peserta→kelas, pertemuan/modul/tugas/kuis/evaluasi/TO→kelas, rujukan pertemuan (kelas sama), nilai & hasil→peserta/kelas/item, jenis hasil = jenis evaluasi, progres→peserta/modul. **0 gagal** |
| 8 | File yang direferensikan | 10 rujukan, semua tersedia: 5 data URL di localStorage + 5 PDF contoh di `assets/pdf/` |
| 9 | File tanpa rujukan | 1 PNG IndexedDB (`fmuzmr7kw1urhhl`, screenshot) — tidak dimigrasi; tetap utuh di backup mentah (SHA-256 cocok meta) |
| 10 | Backup database | §4 |
| — | Peserta demo | "Seftia Della" (peserta #1) ada, nama tidak diubah |
| — | File tidak berubah oleh audit | SHA-256 ketiga file sama sebelum & sesudah |

Total record: kelas 5, peserta 85, pengajar 4, pertemuan 60, modul 25, tugas 25, kuis 26, TO 10, nilai 85, evaluasi 152, hasil 1.566, progres modul 1 = **2.044**.

---

## 4. Backup database sebelum migrasi

| Item | Nilai |
| --- | --- |
| File | `database/migrations/ekspor/dellearn_db-backup-sebelum-migrasi-6d-20261211.sql` |
| Ukuran | 282.381 byte |
| SHA-256 | `0702e9c0740d596c7f737e21dff088af40f01822efbbb8ff771c07115ca4c860` |
| Cara | `mysqldump` (root) `--single-transaction --routines --triggers --events --hex-blob`, utf8mb4; diakhiri "Dump completed" |
| Isi | 27 tabel, 2 view, 10 trigger, 2.525 baris (soal 600, opsi 1.920, mapel 5), 13 kolom `sumber` |

**Uji pulih:** backup dimuat ke database sementara `uji_pulih_dellearn_6d`, lalu dibandingkan dengan `dellearn_db`. Tabel, kolom, baris, ID, isi (sidik per tabel), AUTO_INCREMENT, 56 FK, 112 index, 10 trigger, dan 24 CHECK identik. Bank soal `data_awal` 600. Definisi 2 view identik setelah nama skema disamakan (MariaDB menyimpan nama skema di teks view). Database sementara sudah dihapus.

Backup sebelum Tahap 6c (`dellearn_db-backup-sebelum-6c-20261211.sql`) tetap disimpan.

**Pemulihan bila diperlukan** (hanya atas keputusan pemilik):

```text
C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\migrations\ekspor\dellearn_db-backup-sebelum-migrasi-6d-20261211.sql
```

Folder storage `backend/storage/uploads/migrasi/` saat ini tidak ada, sehingga tidak ada file yang perlu dipulihkan.

---

## 5. Normalisasi 20 catatan waktu

Keputusan pemilik: untuk hasil kuis yang waktu selesainya lebih awal daripada waktu mulai, `selesai = mulai`. Nilai, jawaban, dan riwayat tidak berubah.

**Penerapan di importer:**

- `NORMALISASI_WAKTU_DISETUJUI` memuat 20 ID yang disetujui.
- Importer hanya mengganti kolom `selesai` pada catatan yang `selesai < mulai`.
- Skor, benar/salah/kosong, status, `percobaan_ke`, jawaban, peserta, evaluasi, dan kelas tidak disentuh.
- Setiap catatan yang dinormalisasi dicatat per ID di laporan dry-run, dan kelak di laporan migrasi.
- Bila catatan bermasalah **tidak tepat sama** dengan daftar, impor ditolak. Ini berlaku bila ada catatan ke-21, bila ada yang hilang, atau bila ada normalisasi di tabel lain. Aturan tidak disesuaikan diam-diam.
- File ekspor tidak diubah: SHA-256 sama sebelum & sesudah dry-run.

Jumlah ditemukan: **tepat 20** (dihitung independen oleh audit dan oleh importer). Semuanya hasil kuis data awal (`awal = true`), `sumber = data_awal`, status Selesai. Penyebabnya fungsi `jam()` di `buatHasilAwal()` aplikasi lama.

| ID percobaan (= hasil) | Peserta | Kelas | Mulai | Selesai asli | Selesai baru |
| --- | --- | --- | --- | --- | --- |
| 20 | 2 | 1 | 2026-09-12 16:47 | 09:00 | 16:47 |
| 35 | 3 | 1 | 2026-09-05 16:41 | 09:54 | 16:41 |
| 172 | 10 | 1 | 2026-09-12 16:43 | 09:56 | 16:43 |
| 187 | 11 | 1 | 2026-09-05 16:37 | 09:50 | 16:37 |
| 324 | 18 | 1 | 2026-09-12 16:39 | 09:52 | 16:39 |
| 339 | 19 | 1 | 2026-09-05 16:33 | 09:46 | 16:33 |
| 476 | 26 | 2 | 2026-09-13 16:35 | 09:48 | 16:35 |
| 491 | 27 | 2 | 2026-09-06 16:29 | 09:42 | 16:29 |
| 628 | 34 | 2 | 2026-09-13 16:31 | 09:44 | 16:31 |
| 643 | 35 | 2 | 2026-09-06 16:25 | 09:38 | 16:25 |
| 787 | 43 | 3 | 2026-09-07 16:21 | 09:34 | 16:21 |
| 923 | 51 | 3 | 2026-09-07 16:17 | 09:30 | 16:17 |
| 1046 | 58 | 4 | 2026-09-15 16:19 | 09:32 | 16:19 |
| 1061 | 59 | 4 | 2026-09-08 16:13 | 09:26 | 16:13 |
| 1198 | 66 | 4 | 2026-09-15 16:15 | 09:28 | 16:15 |
| 1213 | 67 | 4 | 2026-09-08 16:09 | 09:22 | 16:09 |
| 1350 | 74 | 5 | 2026-09-16 16:11 | 09:24 | 16:11 |
| 1365 | 75 | 5 | 2026-09-09 16:05 | 09:18 | 16:05 |
| 1502 | 82 | 5 | 2026-09-16 16:07 | 09:20 | 16:07 |
| 1517 | 83 | 5 | 2026-09-09 16:01 | 09:14 | 16:01 |

Selesai asli & baru berada di tanggal yang sama dengan mulai. Progres modul dengan selesai < dibuka: 0.

---

## 6. Dry-run akhir

Perintah: `C:\xampp\php\php.exe database\migrations\import_localstorage.php database\migrations\ekspor\dellearn-lengkap-profile1-20261211.json --laporan=database\migrations\ekspor\dry-run-profile1-6d-20261211.json`. Kode keluar 0.

| Hasil | Sebelumnya (6c) | Sekarang |
| --- | --- | --- |
| Record | 2.044 | **2.044** (semua dapat dimigrasi, 0 dilewati) |
| Baris yang akan dibuat | 4.471 | **4.471** |
| Relasi terpetakan / gagal | 9.177 / 0 (42 jenis) | **9.177 / 0** |
| Konflik UNIQUE/PRIMARY KEY | 0 | **0** |
| Kegagalan CHECK | 0 | **0** |
| Ketidakcocokan tipe | 0 | **0** |
| Penolakan trigger | 0 | **0** |
| Perintah tulis ke database | 0 | **0** (17 penghitung sesi MariaDB) |
| Gerbang eksekusi | — | **LULUS** |

**Baris per tabel:**

| Tabel | Baris | Tabel | Baris |
| --- | ---: | --- | ---: |
| percobaan | 1.416 | aktivitas_opsi | 105 |
| evaluasi_soal | 1.100 | kelas_peserta | 85 |
| opsi_jawaban | 390 | nilai | 85 |
| aktivitas_item | 328 | peserta | 85 |
| evaluasi | 188 | pertemuan | 60 |
| pengumpulan_tugas | 150 | aktivitas_kategori | 45 |
| penilaian_tugas | 149 | migrasi_peta_id | 36 |
| soal | 120 | jawaban_peserta | 29 |
| modul / tugas | 25 / 25 | jawaban_aktivitas | 15 |
| berkas / tryout | 10 / 10 | kelas / modul_file | 5 / 5 |
| pengajar | 4 | progres_modul | 1 |

**Penanda asal:**

| Tabel | `data_awal` | `migrasi` |
| --- | ---: | ---: |
| percobaan | 1.409 | 7 |
| evaluasi (pretest/aktivitas/latihan + kuis + TO) | 185 | 3 |
| pengumpulan_tugas | 149 | 1 |
| soal baru | 100 | 20 |
| peserta / nilai | 85 / 85 | 0 / 0 |
| pertemuan | 60 | 0 |
| modul / tugas | 25 / 25 | 0 / 0 |
| kelas / pengajar | 5 / 4 | 0 / 0 |
| progres_modul | 0 | 1 |
| **Total baris bertanda** | **2.132** | **32** |
| Bank soal (sudah ada, tidak di-INSERT) | 600 | — |

Tabel turunan (tryout, aktivitas_*, opsi_jawaban, evaluasi_soal, modul_file, kelas_peserta, penilaian_tugas, jawaban_*) mengikuti induknya.

**Rincian lain:**

- **Soal:** 995 pemakaian soal bank (dipakai ulang, tidak disalin), 10 dipakai ulang dalam kelas, **120 soal baru**.
- **File:** 10 baris `berkas`, **10 file akan disalin** ke `backend/storage/uploads/migrasi/` (12.299 byte: 5 PDF contoh `aset_bawaan` + 5 file dari localStorage). File IndexedDB yang dimigrasi: 0. PNG tanpa rujukan tidak ikut.
- **Hasil:** 7 percobaan dengan rincian jawaban, 1.409 ringkasan skor data awal, 0 rincian aktivitas tidak cocok.
- **Peringatan (bukan masalah):** hanya 20 normalisasi waktu di atas.
- **Snapshot `dellearn_db`** (struktur, baris, ID, isi, AUTO_INCREMENT) sebelum vs sesudah dry-run: **IDENTIK**.
- **ID baru:** kuis & TO (36 evaluasi) mendapat ID dari AUTO_INCREMENT saat migrasi dan dicatat di `migrasi_peta_id`. ID lain dipertahankan dari data lama. Angka AUTO_INCREMENT saat ini lebih tinggi dari Tahap 6c karena uji regresi membuat lalu menghapus data. Hal ini tidak memengaruhi isi atau relasi.

---

## 7. Perlindungan importer

| Risiko | Perlindungan | Sejak |
| --- | --- | --- |
| Migrasi tanpa izin | `EKSEKUSI_DIIZINKAN = false` → `--execute` keluar kode 4 sebelum menyentuh database | 6 |
| File ekspor salah | Format wajib `dellearn-ekspor-lengkap` (kode 2); `--execute` wajib Profile 1 **dan SHA-256 = file yang diaudit** (`SHA256_EKSPOR_DISETUJUI`). Dry-run menampilkan hash dan status "disetujui" | 6c / **6d** |
| Chrome Default | `sumber.file` atau nama file mengandung "default" → kode 3 | 6c |
| Koleksi lama/asing | Kunci koleksi di luar 12 koleksi sah → kode 3. Laporan mencantumkan `kuis.v1`, `tugas.v1`, `banksoal.v1` sebagai tidak dimigrasi | 6c / **6d** |
| Migrasi ganda | Tabel data (termasuk `users`, `migrasi_peta_id`) dan soal non-bank harus kosong (kode 3). `--execute` ditolak bila folder storage `migrasi/` sudah berisi file. Hanya satu proses impor sekaligus (`GET_LOCK`) | 6 / **6d** |
| ID sudah dipakai | PRIMARY KEY disimulasikan (dry-run) / ditegakkan database (execute); satu galat = seluruh transaksi di-rollback | 6 |
| Konflik email | UNIQUE email peserta/pengajar (tanpa beda huruf besar, email dinormalkan huruf kecil) | 6 |
| Relasi tidak ditemukan | **Gerbang eksekusi:** relasi hilang atau data yatim tidak lagi hanya peringatan; dry-run tidak lulus dan `--execute` di-rollback | **6d** |
| File tidak tersedia | **Gerbang eksekusi:** file yang dirujuk tanpa isi → ditolak | **6d** |
| Data berubah diam-diam | **Gerbang eksekusi:** record dilewati, waktu kosong diganti waktu migrasi, jawaban tidak dapat dipetakan, rincian aktivitas hilang, normalisasi waktu di luar persetujuan → ditolak | **6d** |
| Kolom `sumber` belum lengkap | 12 kolom wajib `ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual'`, dan bank soal semua `data_awal` → bila tidak, kode 3 | 6c |
| Akun login | Importer tidak pernah membuat akun | 6 |

Perubahan Tahap 6d hanya di `database/migrations/import_localstorage.php`. Tidak ada perubahan skema, API, frontend, atau aturan bisnis. Tidak ditambahkan larangan email yang sama antara peserta dan pengajar, karena aplikasi tidak memiliki aturan itu (datanya pun 0).

**Belum dapat diuji langsung:** pemeriksaan yang hanya berjalan saat `--execute` (hash disetujui, Profile 1, sisa file storage) tidak dapat dijalankan. Menjalankannya berarti membuka kunci `--execute`, dan itu dilarang pada tahap ini. Pemeriksaan tersebut diperiksa lewat kode. Pemeriksaan yang sama juga tampil di dry-run (hash & sisa file storage dilaporkan).

---

## 8. Pengujian

| Uji | Hasil |
| --- | --- |
| Audit ulang file ekspor (baru) | 52/0 (run pertama 51/1: harapan uji keliru soal `banksoal.v1` di `kunciDariBrowser` — ditelusuri, uji diperbaiki; data tidak bermasalah) |
| Perlindungan importer (baru, dry-run saja) | 29/0 (run pertama 27/1: salinan uji ternyata byte-identik dengan file asli sehingga hash sama — uji diperbaiki, importer tidak berubah) |
| Alat dry-run Tahap 6 | 13/0 |
| Kolom `sumber` | 28/0 |
| Backend M1–M7 | 828/0 (65 + 39 + 65 + 73 + 158 + 104 + 162 + 83 + 79) |
| M8 Tahap 2 / 3 / 4 / 5 (browser Chrome lewat Apache) | 54/0, 145/0, 95/0, 109/0 |
| Mode lokal | 7/0 |
| Validasi API / frontend | 82/0, 36/0 |

Uji dijalankan berurutan; data uji sementara (`UJI`/`@uji.invalid`) dihapus oleh masing-masing suite. Snapshot database di sekitar uji perlindungan importer: identik.

---

## 9. Kondisi database setelah persiapan

| Pemeriksaan | Hasil |
| --- | --- |
| Akun pengguna (`users`) | 0 |
| Peserta / pengajar / kelas | 0 / 0 / 0 |
| Percobaan / pengumpulan tugas / evaluasi | 0 / 0 / 0 |
| `migrasi_peta_id` / `berkas` | 0 / 0 |
| Soal bertanda `migrasi` | 0 |
| Seed | mata pelajaran 5, soal 600, opsi 1.920 — utuh |
| Bank soal | 600/600 `data_awal` |
| Struktur | 27 tabel, 2 view, 10 trigger, 56 FK, 112 index, 24 CHECK, 13 kolom `sumber` |
| Dibanding backup sebelum migrasi | Baris, ID, dan isi identik; hanya AUTO_INCREMENT naik (data uji regresi yang sudah dihapus) |
| Storage | Hanya `backend/storage/rahasia/kunci_pengerjaan.key`; tidak ada file uji / folder `migrasi/` |
| Database sementara | Tidak ada yang tersisa |

---

## 10. Langkah migrasi sungguhan (BELUM — perlu persetujuan eksplisit pemilik)

1. Pemilik menyetujui migrasi sungguhan.
2. Buat backup baru sesaat sebelum migrasi, uji pulih (cara §4).
3. Ubah `EKSEKUSI_DIIZINKAN` menjadi `true` (satu-satunya perubahan kode).
4. Dry-run sekali lagi → harus LULUS dengan angka yang sama.
5. `--execute` dengan file §2; simpan laporan.
6. Verifikasi isi database (jumlah per tabel, `v_rekap_nilai`, penanda sumber, 20 normalisasi).
7. Kembalikan `EKSEKUSI_DIIZINKAN = false`.
8. Buat akun dengan `buat_akun.php` memakai password dari pemilik (langkah terpisah, setelah migrasi).

## 11. Risiko & hal yang belum selesai

- Migrasi sungguhan dan pembuatan akun belum dilakukan — menunggu persetujuan.
- Pemeriksaan khusus `--execute` belum pernah dijalankan nyata (lihat §7).
- Sebelum `--execute`, kunci tingkat server hanya mencegah dua proses importer bersamaan, bukan perubahan lewat aplikasi. Selama migrasi, aplikasi sebaiknya tidak dipakai. Bila ada data yang masuk lebih dulu, importer menolak karena database tidak kosong.
- ID evaluasi kuis & TO bergantung AUTO_INCREMENT saat migrasi (sekarang mulai 1.084). Pemetaan lama → baru tercatat di `migrasi_peta_id`.
- Tahap 7 (pengujian akhir, termasuk cetak rekap, paginasi > 10 baris, tampilan galat nama di browser) belum dimulai.
