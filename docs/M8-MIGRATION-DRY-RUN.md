# M8 Tahap 6 — Dry-Run Migrasi

Tanggal: **11 Desember 2026**.
- **Sumber:** backup Chrome Profile 1 (`http://127.0.0.1:5500`), diproses `lengkapi-ekspor.js`.
- **Hasil: DRY-RUN LULUS.** Seluruh data dapat dimigrasi tanpa masalah.
- **Penulisan ke database: nol.** Migrasi sungguhan tetap dikunci.

## 1. Mekanisme

Ada 3 file di `database/migrations/`:

| File | Peran |
| --- | --- |
| `tools/lengkapi-ekspor.js` | Tidak diubah. Menjalankan `migrasiData()` & getter `script.js` pada **salinan** backup di sandbox Node, menghasilkan data lengkap (`dellearn-lengkap-*.json`) |
| `import_localstorage.php` | Diubah di Tahap 6: mode default kini **dry-run murni**; `--execute` **dikunci** |
| `simulasi_db.php` | **Baru**: mesin simulasi INSERT (kelas `SimulasiDb`) |

### 1.1 Mengapa mode uji lama tidak dipakai

"Mode uji" importer dari M1 menjalankan semua INSERT di dalam transaksi lalu ROLLBACK. Cara itu **tetap melakukan INSERT**, dan di InnoDB **menaikkan AUTO_INCREMENT secara permanen** walaupun di-rollback. Mode itu sudah dihapus dan diganti dry-run tanpa penulisan.

### 1.2 Cara kerja dry-run

1. Koneksi dibuat **hanya-baca**: `SET SESSION TRANSACTION READ ONLY`. Bila ada perintah tulis, MariaDB menolaknya dengan galat 1792 (sudah diuji, §4).
2. Importer berjalan dengan alur yang sama dengan migrasi sungguhan. Setiap `INSERT` diganti `SimulasiDb::insert()`, yang memeriksa baris di memori terhadap struktur database **yang dibaca langsung** dari `information_schema`:
   - kolom harus ada; kolom wajib tanpa default harus diisi; tipe, panjang teks, rentang angka, ENUM/SET;
   - **kolom generated & CHECK constraint** dihitung MariaDB lewat `SELECT` murni tanpa tabel, misalnya `SELECT (klausa CHECK) FROM (SELECT CAST(? AS SIGNED) AS kolom …)`;
   - **UNIQUE/PRIMARY KEY** terhadap isi database + baris simulasi sebelumnya;
   - **FOREIGN KEY** terhadap isi database + baris simulasi (urutan insert ikut diperiksa);
   - **trigger INSERT**: `trg_percobaan_bi` (pretest/kuis/TO sekali kerja), `trg_opsi_bi`, `trg_aopsi_bi`;
   - **ID AUTO_INCREMENT** disimulasikan dari nilai tabel saat ini.
3. Tidak ada file yang ditulis ke `backend/storage`.
4. Di akhir dicetak **penghitung perintah sesi MariaDB** (`Com_insert`, `Com_update`, `Com_delete`, `Com_replace`, `Com_truncate`, `Com_alter_table`, `Com_create_*`, `Com_drop_*`, `Com_load`, …) sebagai bukti tidak ada penulisan.

Batas simulasi: perbandingan UNIQUE teks memakai huruf kecil dan mengabaikan spasi di akhir, mendekati collation `utf8mb4_unicode_ci`. Beda aksen tidak disamakan.

### 1.3 Perintah

```text
node database/migrations/tools/lengkapi-ekspor.js database/migrations/ekspor/dellearn-backup-chrome-profile1-20261211.json database/migrations/ekspor/dellearn-lengkap-profile1-20261211.json
C:\xampp\php\php.exe database\migrations\import_localstorage.php database\migrations\ekspor\dellearn-lengkap-profile1-20261211.json --laporan=database\migrations\ekspor\dry-run-profile1-20261211.json
```

`--execute` saat ini **ditolak** dengan kode keluar 4 sebelum menyentuh database:

```text
DITOLAK: mode --execute dinonaktifkan (EKSEKUSI_DIIZINKAN = false).
```

Kunci pengaman ini adalah konstanta `EKSEKUSI_DIIZINKAN` di awal `import_localstorage.php`. Konstanta itu hanya boleh diubah setelah persetujuan eksplisit pemilik. Bila dibuka nanti, `--execute` tetap hanya berjalan pada database yang tabel datanya kosong, dalam satu transaksi.

## 2. Hasil

### 2.1 Per koleksi

| Koleksi | Ditemukan | Dapat dimigrasi | Dilewati | Duplikat | Bermasalah |
| --- | ---: | ---: | ---: | ---: | ---: |
| kelas | 5 | 5 | 0 | 0 | 0 |
| peserta | 85 | 85 | 0 | 0 | 0 |
| pengajar | 4 | 4 | 0 | 0 | 0 |
| pertemuan | 60 | 60 | 0 | 0 | 0 |
| modul | 25 | 25 | 0 | 0 | 0 |
| tugas | 25 | 25 | 0 | 0 | 0 |
| kuis | 26 | 26 | 0 | 0 | 0 |
| to | 10 | 10 | 0 | 0 | 0 |
| nilai | 85 | 85 | 0 | 0 | 0 |
| evaluasi | 152 | 152 | 0 | 0 | 0 |
| hasil | 1.566 | 1.566 | 0 | 0 | 0 |
| progresmodul | 1 | 1 | 0 | 0 | 0 |
| **Total** | **2.044** | **2.044** | **0** | **0** | **0** |

Tidak dimigrasi menurut rancangan: 5 kunci LocalStorage (`auth`, `schema`, `kuis.v1`, `tugas.v1`, `banksoal.v1`) dan 1 file IndexedDB tanpa rujukan (lihat Mapping §4).

### 2.2 Baris yang akan dibuat

| Tabel | Baris | Tabel | Baris |
| --- | ---: | --- | ---: |
| pengajar | 4 | evaluasi | 188 |
| kelas | 5 | tryout | 10 |
| peserta | 85 | evaluasi_soal | 1.100 |
| kelas_peserta | 85 | soal | 120 |
| pertemuan | 60 | opsi_jawaban | 390 |
| modul | 25 | aktivitas_item | 328 |
| modul_file | 5 | aktivitas_kategori | 45 |
| berkas | 10 | aktivitas_opsi | 105 |
| tugas | 25 | percobaan | 1.416 |
| nilai | 85 | jawaban_peserta | 29 |
| pengumpulan_tugas | 150 | jawaban_aktivitas | 15 |
| penilaian_tugas | 149 | migrasi_peta_id | 36 |
| progres_modul | 1 | **Total** | **4.471** |

Rincian lain:
- **Soal:** 995 pemakaian soal bank (tanpa salinan), 10 pemakaian ulang dalam kelas, 120 soal baru.
- **Percobaan:** 7 dengan rincian jawaban (data buatan pengguna), 1.409 hanya ringkasan skor (data awal), 0 aktivitas yang rinciannya tidak cocok.

### 2.3 Pemeriksaan struktur

| Pemeriksaan | Hasil |
| --- | --- |
| Relasi FOREIGN KEY terpetakan | **9.177 dari 9.177** (42 jenis relasi), **0 gagal** |
| Duplikat UNIQUE / PRIMARY KEY (termasuk konflik ID) | **0** |
| CHECK constraint gagal | **0** |
| Kolom/tipe tidak cocok | **0** |
| Ditolak trigger | **0** |
| ID baru (kuis & TO → `evaluasi`) | 36. Dimulai dari AUTO_INCREMENT `evaluasi` saat migrasi (saat dry-run akhir: 885) |
| Peringatan | 20 hasil kuis data awal dengan `selesai` < `mulai` → `selesai` disamakan dengan `mulai` |

### 2.4 Bukti tanpa penulisan

| Bukti | Hasil |
| --- | --- |
| Penghitung perintah tulis sesi MariaDB (17 penghitung) | **semua 0** |
| `CHECKSUM TABLE … EXTENDED` 27 tabel, AUTO_INCREMENT semua tabel, jumlah trigger (10), dan daftar file `backend/storage` — sebelum vs sesudah dry-run | **sama persis** (dicek dua kali: setelah dry-run pertama & dry-run akhir) |
| Data browser (LocalStorage & IndexedDB Profile 1 dan Default) dibaca ulang & dibandingkan dengan backup | **identik** |

## 3. Data yang membutuhkan keputusan pemilik

Rincian dan rekomendasi ada di [M8-MIGRATION-AUDIT.md §6](M8-MIGRATION-AUDIT.md).

1. **K5:** 1.558 dari 1.566 hasil, seluruh 85 peserta, dan 85 nilai adalah data contoh bawaan. Pilih A (semua) atau B (konten & master saja).
2. **K3:** konfirmasi Chrome Profile 1 ("medium"), `http://127.0.0.1:5500` sebagai sumber satu-satunya.
3. **K2:** akun yang dibuat setelah migrasi. Pemilik menjalankan `buat_akun.php` sendiri.
4. **K4:** nama peserta #1 "Seftia Della" dipertahankan atau diganti.
5. File IndexedDB tanpa rujukan & koleksi lama (`kuis.v1` "tes", `tugas.v1`, `banksoal.v1`) — disarankan tidak dimigrasi.
6. ~~`nilai.sumber` = `migrasi` atau `data_awal`.~~ **Diputuskan (11 Desember 2026):** data bawaan ditandai `data_awal`.
   - K3: Profile 1 sebagai sumber.
   - K2: akun dibuat setelah migrasi.
   - Koleksi lama & PNG tidak dimigrasi.
   - Diterapkan lewat `identikBawaan`. Hasil dry-run ulang:

     | Tabel | `data_awal` | `migrasi` |
     | --- | ---: | ---: |
     | nilai | 85 | 0 |
     | percobaan | 1.409 | 7 |
     | pengumpulan_tugas | 149 | 1 |

     Angka lain sama (2.044 → 4.471, 9.177/9.177 relasi, 0 penulisan). Lihat `FRONTEND-INTEGRATION-MILESTONE-8.md` §Tahap 6a.
7. ✔ **Diputuskan & diterapkan (Tahap 6b/6c, 11 Desember 2026):** kolom `sumber` ditambah di 9 tabel; `aplikasi` → `manual`. Dry-run ulang tetap 2.044 → 4.471 baris, 9.177/9.177 relasi, 0 masalah. Lihat `M8-MIGRATION-SOURCE-PLAN.md` §13. Pilihan semula:
   - (a) cukup tiga tabel di atas;
   - (b) catat di `migrasi_peta_id`;
   - (c) tambah kolom (perubahan skema).

## 4. Pengujian alat dry-run

Skrip uji sementara di luar proyek: **13 lulus, 0 gagal**.

| Uji | Hasil |
| --- | --- |
| A. INSERT di sesi READ ONLY ditolak MariaDB dengan galat **1792**. Dicoba dengan INSERT yang toh gagal (PK duplikat), jadi tidak ada risiko tulis | Lulus |
| B. Salinan data + kesalahan sengaja: email peserta ganda (UNIQUE), kapasitas 0 (CHECK), NIP salah (CHECK), kuis dikerjakan dua kali (trigger + UNIQUE `uq_percobaan_ke`), nomor pertemuan 31 (CHECK), nama > 100 karakter (tipe), modul yatim (dilewati & dilaporkan), pretest berstatus Ditutup (CHECK) | Semua terdeteksi; total 8 masalah tepat, tanpa masalah palsu (metode tugas tidak dikenal dinormalkan importer) |
| B. Penghitung tulis sesi tetap 0 saat data salah | Lulus |
| C. `--execute` ditolak (kode 4) | Lulus |

Satu temuan saat pengembangan:
- Pada versi pertama, simulasi melaporkan 5 CHECK `chk_tryout_cakupan` gagal untuk TO PAS.
- Penyebabnya ada di simulator, bukan di data: nilai dikirim sebagai teks, sehingga `'7' <= '12'` dibandingkan sebagai string.
- Diperbaiki dengan memberi `CAST` sesuai tipe kolom, lalu diuji ulang. INSERT sungguhan menyimpan angka, jadi data TO PAS memang sah.
