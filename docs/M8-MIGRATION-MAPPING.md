# M8 Tahap 6 — Pemetaan Data Browser → `dellearn_db`

Pemetaan ini sama dengan yang benar-benar dijalankan `database/migrations/import_localstorage.php`. Sumbernya keluaran `lengkapi-ekspor.js`, yang dihasilkan dari backup Chrome Profile 1 (lihat [M8-MIGRATION-AUDIT.md](M8-MIGRATION-AUDIT.md)).

Seluruh pemetaan diuji terhadap struktur database yang sebenarnya lewat dry-run ([M8-MIGRATION-DRY-RUN.md](M8-MIGRATION-DRY-RUN.md)):
- 42 jenis relasi FOREIGN KEY;
- 24 CHECK;
- 16 kolom generated;
- semua UNIQUE;
- trigger INSERT.

**Tidak ada perubahan schema maupun endpoint yang dibutuhkan.**

## 1. Urutan & ringkasan

| # | Sumber browser | Tabel tujuan | ID | Baris (dry-run) |
| --- | --- | --- | --- | ---: |
| 1 | `pengajar.v1` | `pengajar` | dipertahankan | 4 |
| 2 | `kelas.v1` | `kelas` | dipertahankan | 5 |
| 3 | `peserta.v1` | `peserta` + `kelas_peserta` | dipertahankan | 85 + 85 |
| 4 | `pertemuan.v1` | `pertemuan` | dipertahankan | 60 |
| 5 | `modul.v1` | `modul` + `modul_file` + `berkas` | dipertahankan | 25 + 5 + 5 |
| 6 | `evaluasi.v1` (pretest/latihan/aktivitas) | `evaluasi` + `aktivitas_item`/`aktivitas_kategori`/`aktivitas_opsi` + `soal`/`opsi_jawaban`/`evaluasi_soal` | dipertahankan | 152 |
| 7 | `kuis.v2` | `evaluasi` (jenis kuis) + soal | **baru** → `migrasi_peta_id` | 26 |
| 7 | `to.v1` | `evaluasi` (jenis tryout) + `tryout` + soal | **baru** → `migrasi_peta_id` | 10 + 10 |
| 8 | `tugas.v2` | `tugas` (+ `berkas` dokumentasi soal) | dipertahankan | 25 + 5 |
| 9 | `nilai.v1` | `nilai` | dipertahankan | 85 |
| 10 | `hasil.v1` jenis pretest/latihan/aktivitas/kuis/to | `percobaan` + `jawaban_peserta` / `jawaban_aktivitas` | `percobaan.id` = `hasil.id` | 1.416 (+ 29 + 15) |
| 10 | `hasil.v1` jenis tugas | `pengumpulan_tugas` (+ `penilaian_tugas`) | `pengumpulan_tugas.id` = `hasil.id` | 150 (+ 149) |
| 11 | `progresmodul.v1` | `progres_modul` | dipertahankan | 1 |
| 12 | (disimpulkan) peserta dengan data di kelas lain | `kelas_peserta` status `Keluar` | baru | 0 |
| — | IndexedDB `dellearn.files` (file yang dirujuk) | `berkas` + file `backend/storage/uploads/migrasi/` | `berkas.legacy_file_id` | 0 (tidak ada rujukan) |

Bank soal (seed 002, 600 soal) dipakai ulang, tidak disalin:
- 995 pemakaian soal identik dengan bank;
- 10 pemakaian ulang soal identik dalam kelas;
- **120 soal baru**, dengan 390 pilihan jawaban.

## 2. Rincian kolom & transformasi

### pengajar ← `pengajar.v1`
`id`, `kode` (atau `PGJ-xxx`), `nama` (spasi dirapikan), `gelar`, `nip`, `email` (huruf kecil), `status`.
- `mapel` (nama) → `mata_pelajaran_id` lewat tabel seed `mata_pelajaran`. Nama yang tidak dikenal dianggap galat.

### kelas ← `kelas.v1`
`id`, `kode`, `nama`, `keterangan`, `kapasitas`, `status`.
- `"SMP Kelas 8"` → `tingkat` 8 (harus 7–9).
- `mapel` → `mata_pelajaran_id`.
- `pengajarId` → `pengajar_id`. Data lama yang hanya berisi nama pengajar dicocokkan lewat nama. Bila tidak ada → `NULL` + peringatan.

### peserta & kelas_peserta ← `peserta.v1`
- `peserta`: `id`, `nis`, `nama`, `email` (huruf kecil), `sekolah`, `gender` (hanya Laki-laki/Perempuan, selain itu NULL), `status`.
- `kelasId` → baris `kelas_peserta` (`Aktif`, `bergabung_pada` = waktu migrasi).

### pertemuan ← `pertemuan.v1`
`id`, `kelas_id`, `nomor` (1–30), `judul`, `tanggal` (tanggal saja), `status`.
- `modeAkses` → `mode_akses` (`manual`/`otomatis`).
- `komponen[]` → SET `komponen_siap` (hanya pretest/modul/aktivitas/latihan/kuis).

### modul ← `modul.v1`
`id`, `kelas_id`, `judul`, `deskripsi`, `format`, `isi`, `contoh`, `rangkuman`, `status`.
- `pertemuan_id`: harus pertemuan di kelas yang sama. Bila tidak → dilepas + peringatan.
- PDF (`format` Upload PDF) → `berkas` + `modul_file` peran `pdf`.
- Gambar (Tulis Materi) → peran `gambar` + keterangan.

### evaluasi (pretest/latihan/aktivitas) ← `evaluasi.v1`
`id`, `kelas_id`, `pertemuan_id`, `jenis`, `judul`, `instruksi`, `status`, `urutan`.
- `durasi_menit` (aktivitas 0).
- `target_soal`: latihan dari `target`, pretest 5.
- `aktivitas_tipe`; `aktivitas_pertanyaan` (image_selection); `durasi_detik` (challenge, dibatasi 30–300).

Konten aktivitas per tipe:

| Tipe | Tujuan |
| --- | --- |
| matching | `aktivitas_item` (`teks` = kiri, `teks_pasangan` = kanan) |
| drag_drop | `aktivitas_kategori` + `aktivitas_item.kategori_id` |
| ordering | `aktivitas_item` berurutan (urutan = kunci) |
| true_false | `aktivitas_item.kunci_benar`, `penjelasan` |
| image_selection | `aktivitas_item` (`teks` = label, `gambar` = emoji/teks, gambar data URL → `gambar_berkas_id`), `kunci_benar` |
| sentence_builder | `aktivitas_item.teks` (kalimat) + `aktivitas_opsi` jenis `kata_pengecoh` |
| find_error | `aktivitas_item` (`teks_pasangan` = koreksi) + `aktivitas_opsi` jenis `bagian` (`is_kunci` = bagian salah) + `koreksi_pengecoh` |
| challenge / pretest / latihan | `soal` + `opsi_jawaban` + `evaluasi_soal` |

**Soal:**
1. Dinormalkan seperti `normalisasiSoal()`; `bs` → pilihan Benar/Salah.
2. Di-hash SHA-256 (sama dengan generator bank). Hash yang sama dengan soal bank → dipakai ulang. Hash yang sama di kelas yang sama → dipakai ulang.
3. Selain itu → `soal` baru dengan `kelas_id`. Bila punya `ref` bank → `induk_id` menunjuk soal bank.
4. `opsi_jawaban.is_benar` dari `kunci`. Menjodohkan → `teks_kiri` per pasangan.

### kuis ← `kuis.v2`
- `evaluasi` jenis `kuis`: `deskripsi`, `durasi_menit`, `target_soal` = `jumlahSoal`.
- **ID baru** (AUTO_INCREMENT); `migrasi_peta_id` (`dellearn.kuis.v2`, id lama → id baru).
- Soal seperti di atas.

### TO ← `to.v1`
- `evaluasi` jenis `tryout` (tanpa pertemuan) + `tryout`:
  - `jenis` PTS/PAS;
  - `tanggal`, `waktu` (HH:MM:00);
  - cakupan pertemuan PTS 1–6, PAS 7–12.
- **ID baru** + `migrasi_peta_id`.
- Soal: semua 10 TO belum disusun, sehingga soal otomatis dari bank (`getSoalTO()`) dimaterialisasi. Ini dicatat di `migrasi_peta_id.catatan`.

### tugas ← `tugas.v2`
`id`, `kelas_id`, `pertemuan_id`, `judul`, `deskripsi`, `soal`, `deadline` (datetime), `status`.
- `metode` (ketik/upload/keduanya, selain itu keduanya).
- `fileSoal` → `berkas` (`file_soal_id`).

### nilai ← `nilai.v1`
`id`, `peserta_id`, `kelas_id`, `nilai_tugas/kuis/pts/pas` (0–100).
- `sumber` = `data_awal` bila koleksi tidak tersimpan **atau** record identik dengan data bawaan (`identikBawaan`, keputusan 11 Desember 2026); selain itu `migrasi`.

### percobaan & jawaban ← `hasil.v1` (pretest/latihan/aktivitas/kuis/to)
`id` = `hasil.id`, `peserta_id`, `kelas_id`, `benar/salah/kosong/total`.
- `evaluasi_id`: kuis/TO lewat peta ID baru.
- `percobaan_ke` = `percobaan`.
- `status`: Selesai / Sedang dikerjakan.
- `mulai`, `selesai`: bila `selesai` < `mulai` → disamakan + peringatan.
- `batas_menit` = `durasi`; `durasi_detik` = `durasiTerakhir`.
- `skor`: aktivitas memakai `skorTerakhir`.
- `skor_terbaik_warisan` bila terbaik > terakhir.
- `sumber`: `data_awal` bila record identik dengan data bawaan (`identikBawaan`). File ekspor lama tanpa `identikBawaan`: bila `awal: true`. Berlaku juga untuk `pengumpulan_tugas`.

Rincian jawaban:
- **Dengan salinan soal** (`hasil.soal`): soal versi saat dikerjakan → `jawaban_peserta` per soal (`opsi_id`, `is_benar`; menjodohkan per baris kiri).
- **Aktivitas**: jawaban dipetakan ke butir konten saat ini → `jawaban_aktivitas` (kolom jawaban sesuai tipe + `is_benar`). Bila jumlah butir tidak cocok, rincian dilewati (skor tetap) + peringatan. Hasil dry-run: 0 tidak cocok.
- **Data awal** (`awal: true`): hanya ringkasan skor, tanpa baris jawaban (1.409 percobaan).

### pengumpulan_tugas & penilaian_tugas ← `hasil.v1` (tugas)
`id` = `hasil.id`, `tugas_id`, `peserta_id`, `kelas_id`, `teks`, `terlambat`, `sumber`.
- `metode` (ketik/upload; disimpulkan dari isi bila kosong).
- `lampiran` → `berkas_id`.
- `dikumpulkan_pada`.
- `status` Dinilai/Dikumpulkan.
- Bila Dinilai → `penilaian_tugas`: `nilai`, `catatan`, `dinilai_oleh_nama`, `dinilai_pada`.

### progres_modul ← `progresmodul.v1`
`id`, `peserta_id`, `modul_id`, `status` (Selesai / Sedang dipelajari), `dibuka_pada`, `selesai_pada`.

### berkas (file)

| Asal isi | `berkas.sumber` | Jumlah (dry-run) |
| --- | --- | ---: |
| data URL di LocalStorage | `migrasi_localstorage` | 5 (SVG dokumentasi soal) |
| IndexedDB (`fileId`) | `migrasi_indexeddb` | 0 |
| PDF contoh di `assets/pdf/` | `aset_bawaan` | 5 (PDF modul) |
| tidak ada isi | `migrasi_metadata` (hanya nama) | 0 |

- Isi identik (SHA-256 sama) disimpan sekali.
- Pada migrasi sungguhan, file ditulis ke `backend/storage/uploads/migrasi/<2 huruf sha>/<sha>.<ext>`. Dry-run tidak menulis file apa pun.

## 3. Relasi yang dipertahankan

Hasil dry-run: semua **9.177 rujukan FOREIGN KEY** (42 jenis) terpetakan, **0 gagal**. Relasinya:
- kelas → pengajar & mapel; peserta ↔ kelas (`kelas_peserta`); pertemuan → kelas;
- modul/evaluasi/tugas → kelas & pertemuan; soal → kelas; opsi → soal; `evaluasi_soal` → evaluasi & soal;
- aktivitas item/kategori/opsi → evaluasi; tryout → evaluasi;
- percobaan → evaluasi, peserta, kelas; `jawaban_peserta` → percobaan, soal, opsi; `jawaban_aktivitas` → percobaan, item, kategori;
- pengumpulan → tugas, peserta, kelas; penilaian → pengumpulan; nilai → peserta & kelas; progres → peserta & modul;
- tugas → berkas; `modul_file` → modul & berkas.

## 4. Data yang tidak memiliki pasangan tabel (tidak dimigrasi)

| Data | Alasan |
| --- | --- |
| `dellearn.auth.v1` | Sesi simulasi lama; login kini dari backend |
| `dellearn.schema.v1` | Metadata versi LocalStorage |
| `dellearn.kuis.v1`, `dellearn.tugas.v1` | Koleksi lama; aplikasi sudah memindahkannya ke v2. Satu kuis lama "tes" (#16) tidak ada di v2, dilaporkan (lihat audit §6) |
| `dellearn.banksoal.v1` | Fitur lama; 5 file SVG-nya sama dengan dokumentasi soal tugas yang ikut dimigrasi. Bank soal kini dari seed 002 |
| File IndexedDB `fmuzmr7kw1urhhl` | Tidak dirujuk data mana pun |
| sessionStorage (`flash`, `akses`, `navigation`) | Status tampilan sementara |
| Akun pengguna | Tidak ada di data browser; dibuat setelah migrasi (K2) |

Kolom database yang tidak punya sumber di data lama diisi **default schema**, mis. `created_at`, `deleted_at` NULL, `user_id` profil NULL sampai akun dibuat.

## 5. Duplikat, konflik ID, dan data tidak valid

| Hal | Hasil |
| --- | --- |
| Duplikat email/NIS/NIP/nama kelas/hasil | 0. Importer tetap memeriksa; UNIQUE database akan menolak sisa duplikat |
| Konflik PRIMARY KEY dengan isi database | 0. Tabel data `dellearn_db` kosong; importer menolak berjalan bila tidak kosong |
| ID kuis/TO sama dengan ID evaluasi | 36 record → ID baru + `migrasi_peta_id` (tidak ada tabrakan) |
| `hasil.id` dipakai dua tabel | Tidak bertabrakan: `percobaan` dan `pengumpulan_tugas` adalah tabel berbeda; ID hasil unik |
| ID lama di bawah AUTO_INCREMENT saat ini | Diperbolehkan MariaDB; sesudah migrasi AUTO_INCREMENT naik di atas ID tertinggi |
| Data tidak lengkap/tidak valid | 0 |
| Waktu tidak konsisten | 20 hasil kuis data awal (`selesai` disamakan dengan `mulai`) |
