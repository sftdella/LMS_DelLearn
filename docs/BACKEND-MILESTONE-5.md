# BACKEND MILESTONE 5 — Evaluasi & Pengerjaan

Dikerjakan 10 Desember 2026. Lanjutan dari [BACKEND-MILESTONE-4.md](BACKEND-MILESTONE-4.md). Sesuai [BACKEND-PLAN.md](BACKEND-PLAN.md) §4–6: **Soal, Aktivitas Interaktif 8 tipe, Pretest, Latihan Soal, Kuis, Try Out, percobaan, penilaian di server, pemantauan**, ditambah dua pekerjaan yang ditunda dari M4: **kunci alur belajar berurutan** dan **penandaan komponen pertemuan otomatis**.

**Ringkasnya:** backend kini dapat:
- mengelola Pretest, Aktivitas Interaktif (8 tipe), Latihan Soal, Kuis, dan Try Out PTS/PAS beserta soalnya;
- menjalankan pengerjaan peserta: mulai → simpan jawaban → selesai, dengan **penilaian dihitung di server**;
- menegakkan aturan pengerjaan (satu kali / boleh diulang, batas waktu, jadwal pertemuan, status kuis/TO);
- mengunci alur belajar peserta (Pretest → Modul → Aktivitas → Latihan → Kuis), termasuk modul (M4);
- menandai komponen pertemuan "siap" secara otomatis;
- menampilkan pemantauan pengerjaan untuk Admin dan pengampu.

Frontend, struktur tabel, konfigurasi XAMPP, dan `php.ini` **tidak diubah**. Database tetap hanya berisi seed (bank soal 600 soal / 1.920 opsi utuh).

---

## 1. Ruang lingkup (dicocokkan dengan frontend)

| Pekerjaan | Sumber aturan di `script.js` | Status |
| --- | --- | --- |
| Pretest, Latihan Soal, Kuis (CRUD + validasi) | `validateEvaluasi()`, `validateKuis()`, `normalisasiEvaluasi()` | Selesai |
| Kelola Soal (PG, B/S, Menjodohkan) | `getItemKelolaSoal()`, `simpanSoalItem()` | Selesai — soal yang sudah dijawab tidak diubah, tetapi dibuat versi baru |
| Aktivitas Interaktif 8 tipe | form bertipe + `nilaiAktivitas()` | Selesai — matching, drag_drop, ordering, true_false, image_selection, sentence_builder, find_error, challenge |
| Urutan aktivitas | `geserUrutanAktivitas()` | Selesai |
| Try Out PTS/PAS | `validateTO()`, `getSoalTO()`, `getCakupanTO()` | Selesai — soal bawaan dari bank, dapat disusun ulang lewat Kelola Soal |
| Pengerjaan & penilaian | `nilaiJawaban()`, `nilaiAktivitas()`, `BOLEH_DIULANG` | Selesai — dinilai di server; kunci jawaban tidak pernah dikirim ke peserta |
| **Kunci alur berurutan** | `alurPertemuan()`, `statusItemPeserta()`, `terapkanKunci()`, `terapkanJadwal()` | Selesai — berlaku juga untuk modul M4 |
| **Penandaan komponen siap** | `tandaiKomponenSiap()` | Selesai — hanya Pretest/Aktivitas/Latihan saat disimpan Aktif (sama dengan frontend; modul & kuis tidak ditandai) |
| Pemantauan pengerjaan | `getPemantauan()`, `STATUS_PEMANTAUAN` | Selesai |
| Tugas (pengumpulan & penilaian) | — | **M6** (di luar ruang lingkup; tidak termasuk alur) |

## 2. File

```text
backend/src/
├── routes.php                          + 19 rute M5 (total 59 rute — dihitung dari Router::daftarRute())
├── Layanan.php                         + evaluasi, soal, aktivitas, percobaan, alur, pengerjaan; kunci alur untuk modul & berkas
├── Core/HttpException.php              + konflik() → 409
├── Controllers/EvaluasiController.php  BARU — /evaluasi, /tryout, /percobaan, pemantauan, alur
├── Services/EvaluasiService.php        BARU — kelola evaluasi, soal, TO, komponen siap
├── Services/SoalAturan.php             BARU — normalisasi & validasi soal (PG/BS/Jodoh), skor
├── Services/AktivitasAturan.php        BARU — normalisasi & validasi 8 tipe aktivitas
├── Services/AlurService.php            BARU — kunci alur berurutan & status langkah
├── Services/PengerjaanService.php      BARU — mulai/jawab/selesai, penilaian, waktu, pemantauan
├── Services/ModulService.php           + kunci alur (akses.terkunci, akses.alasanKunci; 403 bila terkunci)
├── Services/BerkasService.php          + tujuan `aktivitas_gambar` (gambar kartu ≤ 200 KB) & hak lihat lewat aktivitas
├── Repositories/EvaluasiRepository.php     BARU
├── Repositories/SoalRepository.php         BARU
├── Repositories/AktivitasRepository.php    BARU
├── Repositories/PercobaanRepository.php    BARU
└── Repositories/BerkasRepository.php       + aktivitasPemakai()
backend/storage/rahasia/kunci_pengerjaan.key   kunci HMAC (dibuat otomatis, 32 byte acak; diabaikan Git; ditolak Apache)
backend/tests/uji_evaluasi.php          BARU — 161 uji + 1 pemeriksaan pembersihan
backend/tests/uji_materi.php            ekspektasi akses modul + `terkunci`/`alasanKunci` (perubahan M5)
.gitignore                              + backend/storage/rahasia/
```

## 3. Keamanan pengerjaan

| Ancaman | Pencegahan | Diuji |
| --- | --- | --- |
| Peserta membaca kunci jawaban | Respons peserta tanpa kunci; untuk Menjodohkan & Ordering, pasangan/urutan dikirim sebagai **token HMAC** dan diacak per percobaan | Respons peserta diperiksa tidak memuat kunci |
| Peserta mengirim nilai sendiri | Skor **selalu dihitung server** dari jawaban tersimpan | Body `{ skor: 100 }` diabaikan → skor sebenarnya 60 |
| Mengerjakan milik orang lain / kelas lain | Percobaan hanya milik pesertanya; evaluasi hanya dari kelas aktifnya | 403 |
| Mengerjakan sebelum waktunya / melompati alur | Jadwal pertemuan + kunci alur dicek di `mulai`, `jawab`, `selesai` | 403 + alasan |
| Mengulang yang hanya boleh sekali | `boleh_diulang` (kolom DB) + trigger DB + kunci baris peserta | 409 |
| Klik ganda / tab ganda | `mulai` dikunci per peserta; percobaan aktif UNIQUE; `selesai` idempoten | 8 permintaan paralel (Apache) → 1 percobaan, dinilai sekali |
| Menjawab setelah waktu habis | Waktu dari jam DB; toleransi 30 detik; percobaan kedaluwarsa diakhiri otomatis | 409 |
| Mencuri kunci HMAC | File di `backend/storage/rahasia/` (Apache 403, diabaikan Git) | Diperiksa manual lewat Apache: file & folder → 403; `git check-ignore` cocok (bukan bagian skrip uji) |
| Gambar kartu aktivitas | Pemeriksaan isi seperti M4, maks. 200 KB; hanya dapat dilihat oleh yang boleh melihat aktivitasnya | 422 / 403 |

## 4. Kontrak data (ringkas)

**Evaluasi** (`jenis`: `pretest` | `aktivitas` | `latihan` | `kuis`) — input: `kelasId, pertemuanId, judul, status, durasi, instruksi` (kuis: `deskripsi`, `jumlahSoal`), latihan: `target`, aktivitas: `tipe, konten`, opsional `soal: [...]`.

Validasi (pesan dari frontend):
- Judul 3–100 karakter; judul kuis unik per kelas.
- Pertemuan wajib dan milik kelas; 1 Pretest per pertemuan; maks. 5 aktivitas per pertemuan.
- Durasi: kuis 5–180 menit; pretest/latihan 0–180 (0 = tanpa batas); aktivitas tanpa durasi.
- Status: Pretest/Aktivitas/Latihan `Aktif|Draft`; Kuis `Draft|Aktif|Ditutup`.
- Instruksi/deskripsi maks. 500 karakter.
- Terbit (Aktif) hanya bila soal cukup: Pretest tepat 5; Latihan sesuai target (5–50, bawaan 10); Kuis sesuai `jumlahSoal` (1–100, tidak boleh kurang dari soal yang ada).

**Soal** — `{ tipe: pg|bs|jodoh, pertanyaan, opsi[], kunci }`; Menjodohkan 2–6 pasangan; maks. 100 soal per evaluasi. Soal yang pernah dijawab tidak ditimpa: perubahan menjadi versi baru, sehingga hasil lama tetap menampilkan soal yang dikerjakan.

**Try Out** — `{ jenis: PTS|PAS, kelasId, judul, tanggal, waktu (JJ:MM), durasi 30–240, jumlahSoal 10–100, status Draft|Terjadwal|Selesai }`.
- Satu TO per jenis per kelas.
- Tanggal tidak boleh sebelum pertemuan terakhir dalam cakupannya (PTS pertemuan 1–6, PAS 7–12).
- Soal bawaan diambil dari bank. Setelah disusun lewat Kelola Soal, jumlahnya mengikuti soal yang disusun.

**Untuk peserta** setiap evaluasi ditambah:
- `hasil` (status, skor, skor terbaik, jumlah percobaan);
- `akses: { jadwal, bolehBaca, terkunci, alasanKunci, bolehMulai, alasan }`.

Detail juga memuat `riwayat` percobaan. Peserta hanya melihat: Pretest/Aktivitas/Latihan berstatus Aktif, Kuis Aktif/Ditutup, TO Terjadwal/Selesai.

**Percobaan** — `{ id, evaluasiId, ke, status, mulai, selesai, sisaDetik, skor, soal|butir … }`.
- Untuk peserta selama mengerjakan: tanpa kunci.
- Setelah selesai: berisi koreksi.
- Untuk staf: lengkap.

**Jawaban soal** — `PUT /percobaan/{id}/jawaban`:
- satu jawaban: `{ soalId, opsiId|null }`;
- Menjodohkan: `{ soalId, pasangan: [{ kiriId, pilihan: token|null }] }`;
- beberapa sekaligus: `{ jawaban: [ … ] }` (1–100).

**Jawaban aktivitas** — dikirim sekaligus saat `POST /percobaan/{id}/selesai`, `{ jawaban: … }` per tipe:

| Tipe | Bentuk |
| --- | --- |
| matching | `[{ itemId, pasangan: token }]` |
| drag_drop | `[{ itemId, kategoriId }]` |
| ordering | `[token, …]` (seluruh langkah) |
| true_false | `[{ itemId, benar }]` |
| image_selection | `[itemId, …]` |
| sentence_builder | `[{ itemId, kata: [] }]` |
| find_error | `[{ itemId, bagianId, koreksi }]` |
| challenge | `[{ soalId, opsiId }]` |

Bila isi aktivitas diubah pengajar ketika peserta sedang mengerjakan, server menjawab 409 "Isi aktivitas baru saja diubah pengajar. Muat ulang aktivitas, lalu kerjakan kembali."

**Pemantauan** — `GET /evaluasi/{id}/pemantauan` → `{ evaluasi, statusList, baris: [{ peserta, status, skor, percobaan, pindahKelas, … }], ringkasan: { terdaftar, sudah, sedang, belum, rataRata (1 desimal), bernilai } }`.
- Status: Belum/Sedang/Sudah Mengerjakan.
- Untuk aktivitas: Belum Mengerjakan/Selesai.

**Alur** — `GET /pertemuan/{id}/alur` → `{ akses, langkah: [{ key, label, ada, selesai, progres, terkunci, status, alasan, items: [{ jenis, id, judul, status, skor, tuntas, terkunci, alasan, bolehDibuka }] }], total, selesai, tuntas, berikut }`.

## 5. Daftar endpoint (19 rute baru; total 59)

POST/PUT/DELETE otomatis wajib `X-CSRF-Token`. Semua endpoint wajib login.

| Method | Alamat | Siapa | Keterangan |
| --- | --- | --- | --- |
| GET | `/evaluasi[?jenis=&kelasId=&pertemuanId=]` | semua | Staf: sesuai kelas · Peserta: yang terlihat + hasil + akses |
| GET | `/evaluasi/{id}` | semua | Staf lengkap · Peserta tanpa kunci + riwayat |
| POST | `/evaluasi` | Admin, pengampu | 201 |
| PUT | `/evaluasi/{id}` | Admin, pengampu | `soal` tidak dikirim → soal tetap |
| DELETE | `/evaluasi/{id}` | Admin, pengampu | hapus lunak |
| PUT | `/evaluasi/{id}/urutan` | Admin, pengampu | geser urutan aktivitas |
| GET | `/evaluasi/{id}/soal` | Admin, pengampu | Kelola Soal (termasuk TO) |
| PUT | `/evaluasi/{id}/soal` | Admin, pengampu | simpan daftar soal |
| GET | `/tryout[?jenis=PTS\|PAS]` | semua | Peserta: TO kelasnya |
| GET | `/tryout/{id}` | semua | |
| POST | `/tryout` | Admin | 201 |
| PUT | `/tryout/{id}` | Admin | |
| DELETE | `/tryout/{id}` | Admin | hapus lunak |
| POST | `/evaluasi/{id}/mulai` | Peserta | 201 percobaan baru · 200 melanjutkan percobaan aktif — `{ percobaan, baru }` |
| GET | `/percobaan/{id}` | pemilik; Admin & pengampu | |
| PUT | `/percobaan/{id}/jawaban` | Peserta pemilik | simpan jawaban soal |
| POST | `/percobaan/{id}/selesai` | Peserta pemilik | nilai di server; idempoten |
| GET | `/evaluasi/{id}/pemantauan` | Admin, pengampu | |
| GET | `/pertemuan/{id}/alur` | Peserta | alur berurutan satu pertemuan |

Jumlah rute dihitung dari `Router::daftarRute()`: 59 = 40 (M1–M4) + 19 (M5).

## 6. Aturan pengerjaan, alur & penilaian

**Pengerjaan:**
- Hanya **Aktivitas** dan **Latihan** yang boleh diulang (kolom `boleh_diulang`). Pretest, Kuis, dan TO hanya sekali: "{Jenis} ini hanya dapat dikerjakan satu kali dan sudah selesai." (409).
- Satu percobaan aktif per peserta per evaluasi. `mulai` saat ada percobaan aktif → **melanjutkan** (200), bukan membuat baru.
- Kuis Ditutup → 409 "Kuis ini sudah ditutup oleh pengajar."; TO Selesai → 409 "TO … ini sudah berakhir."; tanpa soal → 409.
- **Waktu:**
  - dihitung dari jam database;
  - toleransi 30 detik;
  - jawaban setelah waktu habis → 409 "Waktu pengerjaan sudah habis. Jawaban terakhir yang tersimpan telah dinilai.";
  - percobaan kedaluwarsa diakhiri otomatis saat dibaca berikutnya, dengan waktu selesai = mulai + batas.
- **Jadwal pertemuan:**
  - Belum Dimulai → tertutup;
  - Selesai → hanya baca, dan jawaban tidak dapat ditulis (409 "… Pengerjaan dibekukan; jawaban yang sudah tersimpan tetap ada.");
  - Berjalan → mengikuti kunci alur.

**Penilaian (server):**
- Soal: skor = benar / total × 100 (dibulatkan). Menjodohkan benar bila **semua** pasangan benar. Soal kosong = salah.
- Aktivitas: per butir sesuai tipe; jawaban kosong = 0.
- Mini Challenge: dinilai seperti soal. Bila dikirim lewat batas detik + 30 detik, jawaban tidak dihitung.
- Skor terbaik dipakai untuk status tuntas/alur (sama dengan `statusItemPeserta()`).

**Kunci alur berurutan (peserta, pertemuan Berjalan):** Pretest → Modul → Aktivitas Interaktif → Latihan Soal → Kuis.
- Langkah tanpa isi dilewati.
- Langkah berikutnya terkunci sampai langkah sebelumnya selesai (modul = progres "Selesai").
- Langkah yang sudah pernah dikerjakan tidak terkunci kembali.
- Kuis Ditutup tanpa hasil tidak menghalangi.
- Berlaku di `GET /evaluasi*`, `mulai`, `GET/PUT /modul…` (403 + alasan, mis. "🔒 Selesaikan Pretest terlebih dahulu.") dan `GET /pertemuan/{id}/alur`.
- TO tidak termasuk alur pertemuan.

**Komponen siap:** menyimpan Pretest, Aktivitas, atau Latihan berstatus **Aktif** menandai komponen pertemuan itu siap, sama dengan `tandaiKomponenSiap()`. Modul dan Kuis tidak menandai komponen, karena frontend juga tidak melakukannya.

## 7. Hapus lunak

| Data | Yang terjadi | Yang tetap |
| --- | --- | --- |
| Evaluasi | `deleted_at` diisi; tidak tampil ke peserta | Percobaan & jawaban peserta, versi soal |
| Try Out | Hapus lunak + baris jadwal `tryout` dilepas (agar kelas dapat membuat TO jenis itu lagi) | Percobaan & jawaban |
| Soal diubah setelah dijawab | Soal versi baru dibuat | Soal versi lama untuk hasil lama |
| Butir aktivitas diganti | Butir lama dihapus lunak | Jawaban aktivitas lama |

## 8. Pengujian

```bat
C:\xampp\php\php.exe backend\tests\uji_evaluasi.php
C:\xampp\php\php.exe backend\tests\uji_evaluasi.php --url=http://localhost/dellearn/backend/public
```

Bagian X (pengerjaan paralel) memerlukan `--url` Apache; tanpa itu dilaporkan **DILEWATI**. Akun uji sementara (`@uji.invalid`) dan semua data uji dihapus di akhir. Setelah itu dicek bahwa jumlah baris tabel kembali seperti semula dan bank soal tidak berubah (hash).

**Hasil (dihitung dari baris `[LULUS]` keluaran run final, 10 Desember 2026):**

| Bagian | Uji | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- | --- |
| E — Evaluasi: Pretest, Latihan Soal, Kuis | 26 | lulus | lulus |
| Q — Kelola Soal & versi soal | 14 | lulus | lulus |
| T — Try Out PTS/PAS | 15 | lulus | lulus |
| A — Aktivitas Interaktif (8 tipe) | 27 | lulus | lulus |
| P — Pengerjaan peserta & penilaian server | 54 | lulus | lulus |
| L — Kunci alur berurutan, modul & komponen siap | 13 | lulus | lulus |
| M — Pemantauan pengerjaan | 8 | lulus | lulus |
| X — Pengerjaan bersamaan (paralel) | 4 | dilewati | lulus |
| Pembersihan data uji | 1 | lulus | lulus |
| **Total** | | **158 lulus, 0 gagal** | **162 lulus, 0 gagal** |

Rumus: 158 = 26 + 14 + 15 + 27 + 54 + 13 + 8 + 1; 162 = 158 + 4.

Hasil bagian X (Apache):
- 8× `mulai` paralel → satu 201 + tujuh 200 dengan ID yang sama (1 percobaan, 12 baris jawaban);
- 8× `jawab` paralel → semua 200;
- 8× `selesai` paralel → semua 200 dengan skor 67, dinilai sekali;
- 8× `mulai` sesudahnya → 409.

**Regresi M1–M5 lewat Apache XAMPP (`http://localhost/dellearn`):**

| Suite | Hasil |
| --- | --- |
| `uji_database` (M1, CLI) | 65 lulus, 0 gagal |
| `cek_koneksi` | KONEKSI BERHASIL |
| `uji_api` (M2) | 39 lulus, 0 gagal |
| `uji_auth` (M2) | 65 lulus, 0 gagal |
| `uji_keamanan` (M2, `--apache=http://localhost/dellearn`) | 73 lulus, 0 gagal |
| `uji_master` (M3) | 158 lulus, 0 gagal |
| `uji_materi` (M4) | 104 lulus, 0 gagal |
| `uji_evaluasi` (M5) | 162 lulus, 0 gagal |

**Kondisi akhir:**
- Database: semua tabel data kembali 0 baris, kecuali bank soal (`soal` 600, `opsi_jawaban` 1.920). Tidak ada sisa akun uji.
- Trigger: **10 trigger lengkap**, dan definisinya identik dengan `database/schema.sql`.
  - Pemeriksaan dilakukan dengan root, hanya SELECT pada `information_schema`.
  - Lewat user aplikasi `dellearn_app` jumlahnya selalu terbaca 0, karena user itu sengaja tidak diberi hak TRIGGER (lihat [DATABASE-TESTING.md](DATABASE-TESTING.md)).
  - Angka "0 trigger" pada pemeriksaan awal M5 berasal dari skrip pemeriksaan yang memakai koneksi aplikasi; trigger tidak pernah hilang. Diverifikasi ulang 10 Desember 2026.
- `backend/storage`: hanya berisi `rahasia/kunci_pengerjaan.key`. File dan foldernya ditolak Apache (403) dan diabaikan Git (`git check-ignore`).
- Frontend: `git diff` kosong.

**Masalah yang ditemukan selama pengujian** (semuanya di skrip uji, bukan di backend):
1. Ekspektasi uji TO keliru:
   - 30 soal pertama bank memang PG semua, karena PG diurutkan sebelum B/S;
   - cakupan PAS di kelas uji tidak punya pertemuan bertanggal.
2. Uji image_selection memakai pertanyaan "Pilih" (5 karakter, sebenarnya sah). Diganti "Pil" untuk menguji batas minimum.
3. Regresi `uji_materi` gagal pada perbandingan objek `akses` modul. Penyebabnya: M5 sengaja menambah `terkunci` dan `alasanKunci`. Ekspektasi uji diperbarui (perubahan perilaku yang disengaja, bukan bug).

## 9. Catatan & sisa pekerjaan

- **TO tanpa gerbang tanggal/jam:** sama dengan frontend, peserta dapat memulai TO Terjadwal kapan saja. Disarankan menambahkan gerbang jadwal kelak; perlu keputusan pemilik.
- **Timer Mini Challenge** dihitung sejak `POST /mulai`. Saat integrasi, frontend perlu memanggil `mulai` ketika tombol "Mulai Tantangan" ditekan.
- **Modul & Kuis** tidak menandai komponen siap otomatis (sama dengan frontend).
- **Pindah kelas:** peserta yang pindah tidak lagi dapat melihat evaluasi kelas lamanya. Hasilnya tetap tampil di pemantauan dengan tanda `pindahKelas`.
- **Percobaan kedaluwarsa** diakhiri otomatis saat dibaca, juga ketika pertemuan sudah Selesai.
- **Tugas** (pengumpulan, penilaian, masuk rekap) → **M6**.
- **Rekap nilai / nilai efektif / dashboard** → tahap Laporan.
- **T-1** (batas percobaan login) tetap **wajib sebelum produksi**.
- **Berkas yatim** (termasuk gambar kartu aktivitas yang tidak jadi dipakai) masih menunggu alat pembersih berkala (catatan M4).
- Integrasi frontend dan migrasi data browser dikerjakan di tahap tersendiri. **Tidak dijalankan** di M5.
