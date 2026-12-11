# M8 Tahap 6 — Audit Data Browser & Backup

Tanggal pemeriksaan: **11 Desember 2026**. Semua angka di dokumen ini adalah hasil pemeriksaan nyata, bukan perkiraan.

Status: **audit, backup, pemetaan, dan dry-run selesai.** Migrasi sungguhan **belum** dijalankan dan dikunci, menunggu keputusan pemilik.

Dokumen terkait:
- [M8-MIGRATION-MAPPING.md](M8-MIGRATION-MAPPING.md) — pemetaan koleksi → tabel.
- [M8-MIGRATION-DRY-RUN.md](M8-MIGRATION-DRY-RUN.md) — hasil simulasi.

---

## 1. Sumber data yang ditemukan

### 1.1 Cara pencarian

Isi folder LevelDB `Local Storage` dan `IndexedDB` **semua profil** browser di komputer ini dipindai. Pemindaian hanya membaca file; browser tidak dibuka dan profil tidak diubah.

| Browser | Profil yang diperiksa | Jejak `dellearn.*` |
| --- | --- | --- |
| Google Chrome | Default, Guest Profile, Profile 1, 2, 3, 5, 8, System Profile | **Profile 1** (lengkap) dan **Default** (sebagian, versi lama) |
| Microsoft Edge | Default | Tidak ada |
| Opera | Opera Stable | Tidak ada |
| Firefox, Brave, Vivaldi, Chromium | — | Tidak terpasang |

Tidak ada data DelLearn di origin `file://` maupun `http://localhost`.

Pemindai juga menemukan kata "dellearn" di IndexedDB situs lain (docs.google.com, vercel.com, chatgpt.com). Itu adalah teks biasa di data situs tersebut, bukan database `dellearn.files`. Data situs itu tidak dibaca lebih lanjut.

### 1.2 Hasil (K3)

| | Chrome **Profile 1** (nama tampilan "medium") | Chrome **Default** (nama tampilan "eazy") |
| --- | --- | --- |
| Origin | `http://127.0.0.1:5500` (VS Code Live Server) | `http://127.0.0.1:5500` |
| Kunci `dellearn.*` | 17 | 7 |
| `dellearn.schema.v1` | 8 (versi terbaru aplikasi) | tidak ada (versi sangat lama) |
| IndexedDB `dellearn.files` | ada, versi 1, store `files`, 1 file | tidak ada |
| Kunci lain di origin ini | 0 | 0 |

**Kesimpulan:** sumber data utama adalah **Chrome Profile 1, origin `http://127.0.0.1:5500`**.

Data di profil Default adalah salinan lama yang tidak lengkap:
- 7 kunci; semua ID-nya juga ada di Profile 1;
- kelas & pengajar identik dengan Profile 1;
- pertemuan, modul, peserta, `kuis.v1`, dan `tugas.v1` berbeda karena berasal dari versi aplikasi yang lebih lama;
- tidak ada hasil belajar, nilai, maupun file.

Profil Default di-backup juga, tetapi tidak dipakai sebagai sumber migrasi (menunggu konfirmasi pemilik, lihat §6).

---

## 2. Backup

### 2.1 Cara backup (tanpa menyentuh profil asli)

Chrome sedang berjalan dan Live Server aktif di port 5500 saat pemeriksaan. Agar tidak ada yang berubah:

1. Hanya folder `Local Storage` dan `IndexedDB/http_127.0.0.1_5500.*` milik profil yang **disalin**, tanpa file `LOCK`. Salinan ditaruh di folder sementara.
2. Salinan dibuka di **Chrome headless terpisah** (`--user-data-dir` = folder salinan).
3. **Semua permintaan jaringan dicegat** dan dijawab halaman kosong. Script aplikasi DelLearn lama tidak pernah dijalankan, dan Live Server tidak dihubungi.
4. Seluruh `dellearn.*` dibaca dari LocalStorage, serta semua store & record IndexedDB `dellearn.files`. File/blob diubah ke data URL lengkap dengan SHA-256.
5. Folder salinan dihapus setelah selesai.

Logika bacanya sama dengan alat `database/migrations/export-localstorage.html`, dan format keluarannya sama (`dellearn-localstorage-export` v1), ditambah metadata sumber.

### 2.2 File backup

Lokasi: `database/migrations/ekspor/`.
- Folder ini diabaikan Git (`.gitignore`).
- Akses web ditolak (`database/.htaccess`).
- Isinya data peserta, jadi tidak boleh dibagikan.

| File | Isi | Ukuran |
| --- | --- | --- |
| `dellearn-backup-chrome-profile1-20261211.json` | Backup utama: 17 kunci LocalStorage + 1 file IndexedDB (data URL) | 878.860 byte |
| `dellearn-backup-chrome-profile1-20261211.meta.json` | Metadata tanpa isi: origin, waktu ekspor, schema, kunci, jumlah record, ukuran, SHA-256 | — |
| `dellearn-backup-chrome-default-20261211.json` (+ `.meta.json`) | Backup profil Default (7 kunci, tanpa file) | 39.608 byte |
| `dellearn-lengkap-profile1-20261211.json` | Keluaran `lengkapi-ekspor.js`: data lengkap seperti yang dilihat aplikasi (bahan dry-run) | — |
| `dellearn-lengkap-bawaan-20261211.json` | Data bawaan aplikasi (`DATA_AWAL`), untuk pembanding K5 | — |
| `dry-run-profile1-20261211.json` | Laporan dry-run (JSON) | — |

### 2.3 Verifikasi backup

| Pemeriksaan | Hasil |
| --- | --- |
| File backup dibaca ulang; SHA-256 & ukuran = metadata | Lulus (2 file) |
| Format & origin benar | Lulus |
| 17 + 7 kunci dapat di-parse JSON; jumlah record per kunci = metadata | Lulus |
| File IndexedDB terdekode dari data URL; ukuran 4.786 byte & SHA-256 sama | Lulus |
| **Total verifikasi backup** | **11 lulus, 0 gagal** |
| Folder IndexedDB sumber (nama, ukuran, waktu ubah) sebelum = sesudah ekspor | Sama (kedua profil) |
| Data browser dibaca ulang di akhir tahap & dibandingkan dengan backup | **Identik**: Profile 1 (17 kunci + 1 file), Default (7 kunci) |

Data browser **tidak diubah, tidak dikosongkan, dan tidak dihapus**.

---

## 3. Isi data (Chrome Profile 1)

### 3.1 LocalStorage

| Kunci | Record | Ukuran (UTF-16) | Keterangan |
| --- | ---: | ---: | --- |
| `dellearn.schema.v1` | — | 2 B | Versi skema LocalStorage = **8** (terbaru; `migrasiData()` tidak perlu mengubah apa pun: v8 → v8) |
| `dellearn.kelas.v1` | 5 | 1.850 B | |
| `dellearn.pengajar.v1` | 4 | 1.312 B | |
| `dellearn.peserta.v1` | 85 | 27.542 B | semua punya `kelasId` |
| `dellearn.pertemuan.v1` | 60 | 19.630 B | 12 per kelas |
| `dellearn.modul.v1` | 25 | 65.722 B | 5 di antaranya Upload PDF |
| `dellearn.evaluasi.v1` | 152 | 302.656 B | 26 pretest, 26 latihan, 100 aktivitas |
| `dellearn.kuis.v2` | 26 | 108.624 B | |
| `dellearn.to.v1` | 10 | 3.018 B | 5 PTS + 5 PAS; soal belum disusun (otomatis dari bank) |
| `dellearn.tugas.v2` | 25 | 45.716 B | 5 dengan dokumentasi soal (SVG, data URL) |
| `dellearn.nilai.v1` | 85 | 12.886 B | nilai dasar per peserta |
| `dellearn.hasil.v1` | 1.566 | 900.018 B | hasil pengerjaan & pengumpulan tugas |
| `dellearn.progresmodul.v1` | 1 | 262 B | |
| `dellearn.auth.v1` | objek | 294 B | sesi simulasi lama (role terakhir: pengajar); **tidak berisi password** |
| `dellearn.kuis.v1` | 16 | 3.702 B | koleksi lama, sudah dipindah aplikasi ke `kuis.v2` |
| `dellearn.tugas.v1` | 15 | 6.806 B | koleksi lama, sudah dipindah ke `tugas.v2` |
| `dellearn.banksoal.v1` | 5 | 19.518 B | koleksi lama "bank soal" berisi 5 file SVG lembar soal; file yang sama sudah menjadi dokumentasi soal tugas #1/#4/#7/#10/#13 |

Rincian lain:
- **Aktivitas per tipe:** matching 16, drag_drop 18, ordering 13, true_false 8, image_selection 6, sentence_builder 5, find_error 9, challenge 25.
- **Soal di evaluasi/kuis:** 750 (pg 420, bs 330). 200 di antaranya punya `ref` ke bank soal.
- **Hasil per jenis:**
  - data awal: pretest 210, aktivitas 840, latihan 210, kuis 149, tugas 149 (semua tugas berstatus Dinilai);
  - dibuat pengguna: pretest 1, aktivitas 4, latihan 1, kuis 1, tugas 1.
- **Field sensitif** (password/token/hash): tidak ditemukan di kunci mana pun.

### 3.2 IndexedDB `dellearn.files`

| ID | Nama | Tipe | Ukuran | Dirujuk data? |
| --- | --- | --- | ---: | --- |
| `fmuzmr7kw1urhhl` | tangkapan layar (`Cuplikan layar 2026-05-21 …png`) | image/png | 4.786 B | **Tidak**: tidak ada `tugas.fileSoal.fileId` atau `hasil.lampiran.fileId` yang menunjuk ke file ini |

Kemungkinan file ini sisa unggahan yang kemudian diganti atau dihapus. File tersimpan utuh di backup.

### 3.3 File yang dirujuk data

| Rujukan | Jumlah | Sumber isi |
| --- | ---: | --- |
| PDF modul #2, #6, #9, #12, #15 (PDF contoh) | 5 | `assets/pdf/` (isi tidak disimpan di browser; diambil dari aset proyek) |
| Dokumentasi soal tugas #1, #4, #7, #10, #13 (SVG) | 5 | data URL di LocalStorage |
| Lampiran jawaban tugas peserta | 0 | — |
| Gambar aktivitas Pilih Gambar berupa data URL | 0 | emoji/teks |

Semua file yang dirujuk punya isi, jadi tidak ada file yang hilang.

---

## 4. Data bawaan vs data yang diubah pengguna (K5)

Semua 12 koleksi berstatus **tersimpan** di browser, karena aplikasi menyimpan koleksi setelah ada perubahan. Status tersimpan belum berarti isinya diubah pengguna. Karena itu setiap record dibandingkan dengan data bawaan aplikasi (`DATA_AWAL`, dihitung `script.js` saat ini lewat `lengkapi-ekspor.js --bawaan`).

| Koleksi | Jumlah | Identik bawaan | Diubah | Baru (buatan pengguna) | Dihapus dari bawaan |
| --- | ---: | ---: | ---: | ---: | ---: |
| kelas | 5 | 5 | 0 | 0 | 0 |
| peserta | 85 | 85 | 0 | 0 | 0 |
| pengajar | 4 | 4 | 0 | 0 | 0 |
| pertemuan | 60 | 60 | 0 | 0 | 0 |
| modul | 25 | 25 | 0 | 0 | 0 |
| tugas | 25 | 25 | 0 | 0 | 0 |
| kuis | 26 | 25 | 0 | **1** | 0 |
| to | 10 | 10 | 0 | 0 | 0 |
| nilai | 85 | 85 | 0 | 0 | 0 |
| evaluasi | 152 | 150 | 0 | **2** | 0 |
| hasil | 1.566 | 1.558 | 0 | **8** | 0 |
| progresmodul | 1 | 0 | 0 | **1** | 0 |

**Data buatan pengguna (12 record):**

| Koleksi | ID | Isi |
| --- | --- | --- |
| kuis | #26 | "Kuis Gradien", kelas 1, pertemuan 7, **Draft**, 10 soal, 20 menit |
| evaluasi | #151 | Latihan "Sistem Persamaan Linear Dua Variabel", kelas 1, pertemuan 6, **Draft**, 10 soal |
| evaluasi | #152 | Pretest "pretes pertemuan 6", kelas 1, pertemuan 6, **Draft**, **0 soal** |
| hasil | #1559–#1566 | Pengerjaan **peserta #1** pada 9 Oktober 2026 (14.37–14.45): pretest #121 (skor 40), aktivitas #122–#125 (100, 33, 20, 75), latihan #126 (40), kuis #21 (20), tugas #21 (teks, Dikumpulkan) |
| progresmodul | #1 | Peserta #1 menyelesaikan modul #21 (9 Oktober 2026) |

Data lainnya (**1.558 hasil, 85 peserta, 85 nilai, dan seluruh konten**) identik dengan data contoh bawaan aplikasi. Contohnya: 85 peserta fiktif dengan email domain contoh, dan 1.558 hasil sintetis bertanda `awal: true`.

---

## 5. Kualitas data

| Pemeriksaan | Hasil |
| --- | --- |
| Relasi kelas↔pengajar, peserta↔kelas, pertemuan↔kelas | 5/5, 85/85, 60/60 terpetakan |
| Modul/evaluasi/kuis/tugas → kelas & pertemuan (pertemuan harus di kelas yang sama) | 25, 152, 26, 25 terpetakan; 0 beda kelas |
| TO, nilai, progres → kelas/peserta/modul | semua terpetakan |
| Hasil → peserta, kelas, item sesuai jenis; jenis hasil = jenis evaluasi; kelas hasil = kelas item | 1.566/1.566 terpetakan, 0 gagal |
| Hasil di kelas selain kelas aktif peserta (pindah kelas) | 0 |
| ID ganda di tiap koleksi | 0 |
| Email/NIS peserta, email/NIP pengajar, nama/kode kelas ganda | 0 |
| Hasil ganda (peserta + jenis + item), nomor pertemuan ganda per kelas, TO ganda per kelas | 0 |
| Field wajib kosong, tanggal/email tidak valid, soal tanpa teks/kunci, teks terlalu panjang | 0 |
| ID bukan bilangan bulat | 0 |
| **ID bertabrakan antar-koleksi** | `kuis.id` 1–26 dan `to.id` 1–10 **sama** dengan `evaluasi.id`, karena ketiganya masuk tabel `evaluasi`. Diselesaikan importer: kuis & TO diberi ID baru, dan ID lama dicatat di `migrasi_peta_id` |
| Waktu tidak konsisten | 20 hasil kuis **data awal** punya `selesai` < `mulai` (fungsi `jam()` di `buatHasilAwal()` aplikasi). Importer menyamakan `selesai` = `mulai` dan melaporkannya |

---

## 6. Keputusan K2–K5: hasil pemeriksaan & rekomendasi

Keputusan tetap di tangan pemilik; di bawah ini hanya hasil pemeriksaan dan saran.

**K2 — Akun pengguna**
- **Temuan:**
  - Data browser **tidak berisi akun atau password**. Akun demo lama ada di kode dan sudah dihapus di Tahap 2. `dellearn.auth.v1` hanya sesi simulasi, tidak dimigrasi.
  - Tabel `users` saat ini kosong.
  - `database/seeds/buat_akun.php` menyimpan password sebagai **hash** (`password_hash`). Password dibaca dari STDIN atau variabel lingkungan `DELLEARN_PASSWORD`, tidak dari argumen, sehingga tidak tercatat di riwayat perintah. Akun pengajar/peserta ditautkan ke profil lewat `--pengajar-id`/`--peserta-id`, yang baru ada setelah migrasi.
- **Rekomendasi:**
  - Akun dibuat **setelah** migrasi, oleh pemilik sendiri, dengan `buat_akun.php` lewat STDIN di terminal pemilik. Claude tidak membuat akun dan tidak melihat password.
  - Minimal 1 admin. Pengajar/peserta sesuai kebutuhan, mis. pengajar #1 dan peserta #1.
  - Catatan: saat diketik di STDIN, password **terlihat di layar** (tidak disamarkan). Bila ingin disamarkan, skrip perlu diubah sedikit; perubahan itu perlu persetujuan.

**K3 — Sumber browser**
- **Temuan:** satu-satunya sumber lengkap adalah Chrome **Profile 1 ("medium")**, origin **`http://127.0.0.1:5500`**. Profil Default ("eazy") hanya berisi salinan lama yang sudah tercakup di Profile 1.
- **Rekomendasi:** gunakan Profile 1 sebagai satu-satunya sumber, dan simpan backup profil Default sebagai arsip saja.

**K4 — Nama peserta default**
- **Temuan:** peserta #1 bernama **"Seftia Della"**, sama persis dengan data bawaan aplikasi. Tidak ada peserta atau pengajar lain dengan nama itu. Seluruh 8 hasil buatan pengguna dan 1 progres modul milik peserta #1.
- **Rekomendasi:** pertahankan nama ini, agar riwayat pengerjaan 9 Oktober tetap utuh dengan pemiliknya. Bila ingin diganti, cukup ubah lewat Data Peserta setelah migrasi; ID & riwayat tidak terpengaruh.

**K5 — Data bawaan**
- **Temuan:** 99,2% data identik dengan data contoh bawaan, termasuk 85 peserta fiktif, 85 nilai, dan 1.558 hasil sintetis bertanda `data_awal`. Hanya 12 record buatan pengguna (§4).
- **Pilihan:**
  - **A — semua data** seperti rancangan M1. Aplikasi langsung terisi seperti versi browser (dashboard, rekap, pemantauan). Hasil sintetis ditandai `sumber = data_awal` sehingga bisa dikenali.
  - **B — konten & master saja:** kelas, pengajar, pertemuan, modul, evaluasi, kuis, TO, tugas, tanpa peserta fiktif, nilai, dan hasil sintetis. Database bersih untuk peserta nyata.
  - **C — hanya data buatan pengguna.** Tidak disarankan, karena data itu bergantung pada kelas/pertemuan/peserta bawaan.
- **Rekomendasi:** **A** bila database ini untuk demo/presentasi tugas kuliah (sesuai tujuan proyek & perilaku aplikasi lama). **B** bila akan dipakai peserta sungguhan.
  - Opsi B butuh penyesuaian importer (melewati peserta/nilai/hasil). Penyesuaian itu dikerjakan setelah dipilih.
  - Konten yang berstatus Draft (kuis #26, evaluasi #151, #152) ikut dimigrasi sebagai Draft pada kedua opsi.

**Hal kecil lain yang perlu keputusan:**
1. File IndexedDB tanpa rujukan (tangkapan layar PNG). Saran: **tidak dimigrasi**; tetap ada di backup.
2. Koleksi lama `kuis.v1` (berisi 1 kuis "tes" #16 yang tidak ada di `kuis.v2`), `tugas.v1`, dan `banksoal.v1`. Saran: **tidak dimigrasi**, karena sudah dipindah aplikasi dan file `banksoal.v1` sama dengan dokumentasi soal tugas.
3. `nilai` akan bertanda `sumber = migrasi` (karena koleksinya tersimpan), padahal isinya identik bawaan. Saran: tandai `data_awal` agar konsisten dengan hasil sintetis; ini perubahan kecil pada importer.
4. ID baru kuis & TO akan dimulai dari AUTO_INCREMENT tabel `evaluasi` saat migrasi (saat ini 885, karena naik oleh uji otomatis M2–M8). ID lama dicatat di `migrasi_peta_id`. Saran: biarkan; mengatur ulang AUTO_INCREMENT memerlukan `ALTER TABLE`.
