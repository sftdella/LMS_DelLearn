# BACKEND MILESTONE 7 — Rekap Nilai & Dashboard

Dikerjakan 10 Desember 2026. Lanjutan dari [BACKEND-MILESTONE-6.md](BACKEND-MILESTONE-6.md).

**Ringkasnya:** backend kini dapat:
- menyajikan **rekap nilai** per peserta (tugas, kuis, PTS, PAS, nilai akhir, status) beserta ringkasan kelas untuk Admin dan Pengajar;
- menyajikan **Nilai Saya** untuk peserta: nilai sendiri dan riwayat hasil;
- menyajikan data **dashboard** untuk Admin, Pengajar, dan Peserta, sesuai isi dashboard di frontend.

Satu perubahan database atas persetujuan pemilik: view `v_rekap_nilai` diganti agar tugas, kuis, dan TO yang sudah dihapus lunak **tidak dihitung**. Tabel, trigger, frontend, konfigurasi XAMPP, dan `php.ini` **tidak diubah**. Database tetap hanya berisi seed (bank soal 600 soal / 1.920 opsi utuh).

---

## 1. Keputusan pemilik

| Pertanyaan | Keputusan |
| --- | --- |
| Item terhapus di `v_rekap_nilai` | **Ubah view**: `CREATE OR REPLACE` dengan filter `deleted_at IS NULL`. API membaca komponen dari view; nilai akhir dan rata-rata dihitung di PHP persis seperti frontend |
| Kuis yang dihapus | **Tidak dihitung**, sama dengan tugas. TO yang dihapus sudah tidak dihitung |
| Isi dashboard Pengajar | **Ikuti frontend**: tidak ada ringkasan pengumpulan / perlu dinilai |

## 2. Ruang lingkup (dicocokkan dengan frontend)

| Pekerjaan | Sumber aturan di `script.js` | Status |
| --- | --- | --- |
| Nilai efektif per komponen | `getNilaiEfektif()` | Selesai |
| Nilai akhir & bobot | `hitungNilaiAkhir()`, `BOBOT_NILAI`, `bulatkan()` | Selesai — paritas diuji langsung dengan fungsi frontend lewat Node |
| Ringkasan rekap | `getRingkasanRekap()` | Selesai |
| Filter rekap (kelas, mapel, cari) | halaman Rekap Nilai | Selesai |
| Nilai Saya peserta | halaman Nilai peserta, `getRiwayatPeserta()` | Selesai |
| Dashboard Admin | `renderDashboard()`, `getKelasStats()`, `renderTOMendatang()`, `renderDistribusiModul()` | Selesai |
| Dashboard Pengajar | `initDashboardPengajarPage()` | Selesai |
| Dashboard Peserta | `initDashboardPesertaPage()`, `getKontenPertemuanPeserta()`, `hitungProgresKonten()`, `getAktivitasKelas()` | Selesai |

Tidak ditambahkan kartu statistik atau informasi yang tidak ada di frontend.

## 3. File

```text
database/perubahan/001_m7_v_rekap_nilai.sql  BARU — CREATE OR REPLACE VIEW v_rekap_nilai (dijalankan sebagai root)
database/schema.sql                          v_rekap_nilai diselaraskan dengan perubahan 001
backend/src/
├── routes.php                               + 3 rute M7 (total 71 rute, dihitung dari Router::daftarRute())
├── Layanan.php                              + rekapService(), laporanController()
├── Controllers/LaporanController.php        BARU — rekap, nilaiSaya, dashboard
├── Services/RekapService.php                BARU — nilai efektif, nilai akhir, ringkasan, filter, Nilai Saya
├── Services/DashboardService.php            BARU — dashboard per role
├── Repositories/RekapRepository.php         BARU — baca v_rekap_nilai + nilai dasar + jumlah hasil; riwayat hasil
└── Repositories/DashboardRepository.php     BARU — riwayat aktivitas peserta
backend/tests/uji_laporan.php                BARU — 77 uji + 2 pemeriksaan pembersihan
```

## 4. Perubahan view `v_rekap_nilai` (disetujui pemilik)

File: `database/perubahan/001_m7_v_rekap_nilai.sql`. Definisi sama dengan aslinya, dengan tambahan:

| Subquery | Tambahan |
| --- | --- |
| Tugas | `JOIN tugas tg ON tg.id = pt.tugas_id AND tg.deleted_at IS NULL` |
| Kuis | `JOIN evaluasi e … AND e.deleted_at IS NULL` |
| PTS / PAS | `JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL` |

- `DEFINER=root@localhost SQL SECURITY DEFINER` dipertahankan. Akun aplikasi tetap dapat membaca view (diperiksa).
- Diterapkan sekali sebagai root: `mysql -u root dellearn_db < database\perubahan\001_m7_v_rekap_nilai.sql`.
- Definisi lama disimpan sebagai cadangan sebelum diganti.
- Pemeriksaan: `information_schema.VIEWS` memuat 4 filter `` `deleted_at` is null `` baru.
- Tidak ada data yang dihapus. Pengumpulan, penilaian, dan percobaan item terhapus tetap tersimpan (diuji di bagian H).
- `database/schema.sql` diselaraskan, sehingga pemasangan baru langsung memakai definisi ini.

Kolom `nilai_akhir` di view tetap ada, tetapi API tidak memakainya. API menghitung nilai akhir di PHP dengan aturan pembulatan JavaScript. Hasilnya sama dengan `ROUND()` di view: 5.000 kasus acak tanpa beda. API dipakai sebagai acuan supaya kesamaan dengan frontend terjamin.

## 5. Aturan perhitungan

**Komponen** (per peserta, per kelas). Nilai hasil nyata menggantikan nilai dasar (tabel `nilai`) per komponen:

| Komponen | Hasil nyata |
| --- | --- |
| Tugas | `Math.round(rata-rata nilai tugas berstatus Dinilai)` |
| Kuis | rata-rata skor kuis Selesai |
| PTS / PAS | rata-rata skor TO PTS / PAS Selesai |

- Item yang dihapus lunak tidak dihitung.
- `sumber` per komponen: `hasil` (dari hasil nyata), `awal` (baris nilai dasar ada, meskipun komponennya kosong), atau `null`. Bila keempat komponen kosong, `nilai` = `null`.

**Nilai akhir** = `bulatkan(tugas×0,2 + kuis×0,2 + PTS×0,3 + PAS×0,3)`, hanya bila keempat komponen ada.
- `bulatkan(x, d=1)` = `Math.round(x·10^d)/10^d`.
- `Math.round` meniru JavaScript: pecahan ≥ 0,5 dibulatkan ke atas, termasuk bilangan negatif.

**Status baris:** `Lengkap` (nilai akhir ada) · `Belum lengkap` (sebagian komponen ada) · `Belum dinilai`.

**Ringkasan** (`getRingkasanRekap`):
- `jumlah`, `dinilai`, `belumDinilai`;
- rata-rata tugas/kuis/PTS/PAS/akhir: hanya dari baris yang punya nilai akhir, 1 desimal, `null` bila tidak ada;
- `tertinggi` / `terendah`: dari urutan menurun yang stabil (sama dengan sort frontend).

**Filter:**
- `kelasId`: angka; selain itu 422 "Filter tidak valid.";
- `mapel`: nama mapel, cocok persis;
- `cari`: nama (huruf kecil, mengandung) atau NIS;
- `mapel` / `cari` maks. 100 karakter.

Baris diurutkan menurut id peserta.

**Peserta pindah kelas:** rekap kelas lama tidak lagi memuat peserta itu. Nilainya di kelas lama tetap tersimpan. Di kelas baru peserta mulai tanpa nilai.

## 6. Endpoint (3 rute baru; total 71)

Semua GET dan wajib login.

| Method | Alamat | Siapa | Keterangan |
| --- | --- | --- | --- |
| GET | `/rekap-nilai[?kelasId=&mapel=&cari=]` | Admin, Pengajar | Admin: semua kelas · Pengajar: hanya kelas yang diampu (kelas lain → 403) · Peserta → 403 |
| GET | `/nilai-saya` | Peserta | nilai sendiri + riwayat |
| GET | `/dashboard` | semua role | isi menurut role |

Jumlah rute dihitung dari `Router::daftarRute()`: 71 = 68 (M1–M6) + 3 (M7).

### Bentuk data

**`/rekap-nilai`** → `{ baris, ringkasan, bobot }`:
- **baris:** `{ peserta{id,nis,nama}, kelas{id,nama,mapel,pengajar}, nilai{sumber, tugas, kuis, pts, pas, lengkap}|null, akhir, status, jumlahHasil{tugas,kuis,pts,pas} }`;
- **ringkasan:** `{ jumlah, dinilai, belumDinilai, rataRata{tugas,kuis,pts,pas,akhir}, tertinggi, terendah }`.

**`/nilai-saya`** → `{ peserta, kelas{id,nama,mapel}|null, nilai, akhir, status, jumlahHasil, riwayat, bobot }`:
- `riwayat`: `{ jenis, jenisTO, itemId, judul, waktu, nilai, catatan }`;
- diurutkan dari yang terbaru;
- item terhapus tidak ikut.

**`/dashboard`**

Admin:
- `statistik`:
  - `totalKelas`, `kelasAktif`, `persenAktif`, `tingkat`;
  - `totalPeserta`, `totalKapasitas`, `persenKapasitas`, `rataPeserta`;
  - `pengajarAktif`, `belumDitugaskan`, `rasioPeserta`;
- `kelas` (bentuk sama dengan `GET /kelas`);
- `toMendatang` per PTS/PAS `{ to, kelas{id,nama,peserta}, lain }`;
- `modul{ total, aktif, draft, kelasAktif, totalKelas }`.

Pengajar:
- `pengajar{id,nama,mapel}`;
- `statistik{ kelas, kelasAktif, peserta, modul, modulAktif, tugas, kuis }`;
- `kelas[{ id, nama, status, peserta, kapasitas, pertemuan, pertemuanSelesai, to{PTS,PAS} }]`;
- `pertemuanMendatang` (maks. 4, dengan `komponenSiap`/`komponenTotal`);
- `aktivitas`.

Peserta:
- `peserta{id,nis,nama,gender}`;
- `kelas{id,nama,mapel,pengajar}`;
- `progres`;
- `lanjut{ pertemuan, status, progres, berikut }`;
- `statistik{ modul, kuis, nilaiAkhir, statusNilai, progres }`;
- `to{PTS,PAS}` (masing-masing `{ to, status, skor }` atau `null`);
- `riwayat` (5 terbaru: hasil kuis/TO terakhir per item, tugas, modul selesai);
- `terbaruKelas`.

Peserta tanpa kelas: hanya `peserta` dan `kelas: null`.

## 7. Hak akses

| Data | Admin | Pengajar | Peserta |
| --- | --- | --- | --- |
| Rekap nilai | semua kelas | kelas yang diampu | 403 |
| Nilai Saya | 403 | 403 | miliknya sendiri |
| Dashboard | ringkasan sistem | kelas yang diampu | kelasnya sendiri |

Kelas tidak ada: Admin 404, Pengajar 403 (sama dengan `AksesService::pastikanKelas` di milestone sebelumnya). Tanpa login: 401.

## 8. Pengujian

```bat
C:\xampp\php\php.exe backend\tests\uji_laporan.php
C:\xampp\php\php.exe backend\tests\uji_laporan.php --url=http://localhost/dellearn/backend/public
```

Hal-hal yang dilakukan suite ini:
- Memakai akun uji sementara (`@uji.invalid`). Semua data uji dihapus di akhir.
- Memeriksa bahwa jumlah baris tabel terkait, hash bank soal, dan jumlah file storage kembali seperti semula.
- Uji paritas mengambil fungsi `bulatkan`, `hitungNilaiAkhir`, dan `BOBOT_NILAI` langsung dari `script.js`, lalu menjalankannya dengan Node.js. Bila Node tidak tersedia, uji itu ditandai **[LEWAT]** dan dihitung di baris hasil. Pada run final, Node tersedia dan uji paritas benar-benar dijalankan.

**Hasil (dihitung dari baris `[LULUS]` keluaran run final, 10 Desember 2026):**

| Bagian | Uji | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- | --- |
| R — Perhitungan: komponen, nilai dasar, nilai akhir, pembulatan, ringkasan | 16 | lulus | lulus |
| F — Filter & urutan | 12 | lulus | lulus |
| A — Hak akses rekap & Nilai Saya | 8 | lulus | lulus |
| S — Nilai Saya | 5 | lulus | lulus |
| D — Dashboard Admin, Pengajar, Peserta | 20 | lulus | lulus |
| H — Item dihapus tidak dihitung; data historis tetap | 8 | lulus | lulus |
| P — Pindah kelas | 3 | lulus | lulus |
| X — Data kosong, API = view, bank soal, paritas dengan frontend | 5 | lulus | lulus |
| Pembersihan data uji | 2 | lulus | lulus |
| **Total** | **79** | **79 lulus, 0 gagal** | **79 lulus, 0 gagal** |

Tidak ada uji yang dilewati.

Paritas:
- nilai akhir: 401 kasus, termasuk batas `.x5`, identik dengan `hitungNilaiAkhir()` frontend;
- rata-rata ringkasan dan persen identik dengan `bulatkan()` frontend;
- pemeriksaan terpisah: `ROUND()` di view vs perhitungan API, 5.000 kasus acak, 0 beda.

**Regresi M1–M6 lewat Apache XAMPP (`http://localhost/dellearn`):**

| Suite | Hasil |
| --- | --- |
| `uji_database` (M1, CLI) | 65 lulus, 0 gagal |
| `cek_koneksi` | koneksi berhasil (27 tabel / 2 view) |
| `uji_api` (M2) | 39 lulus, 0 gagal |
| `uji_auth` (M2) | 65 lulus, 0 gagal |
| `uji_keamanan` (M2, `--apache=http://localhost/dellearn`) | 73 lulus, 0 gagal |
| `uji_master` (M3) | 158 lulus, 0 gagal |
| `uji_materi` (M4) | 104 lulus, 0 gagal |
| `uji_evaluasi` (M5) | 162 lulus, 0 gagal |
| `uji_tugas` (M6) | 83 lulus, 0 gagal |

**Kondisi akhir:**
- **Database:** semua tabel data 0 baris, kecuali bank soal (`soal` 600, `opsi_jawaban` 1.920). Tidak ada sisa akun/data uji. Trigger 10 (dibaca root, hanya SELECT).
- **Storage:** `backend/storage` hanya berisi `rahasia/kunci_pengerjaan.key`. `backend/.env` dan `storage/rahasia/` diabaikan Git (`git check-ignore`).
- **Berkas yatim:** tabel `berkas` kosong dan folder upload kosong, jadi **0 berkas yatim**. Hanya diperiksa; tidak ada yang dihapus.
- **Frontend:** tidak diubah. `git diff` hanya `.gitignore` dan `docs/PROGRESS.md` (keduanya dari milestone sebelumnya/dokumen).
- Tidak ada proses PHP uji yang tertinggal.

**Masalah yang ditemukan selama pengujian** (semuanya di skrip uji, bukan backend):
1. Kunci daftar `GET /tryout` adalah `tryout`, bukan `evaluasi`.
2. Membuat kelas uji tanpa pengajar ditolak (422 "Pilih pengajar."). Ditambahkan pengajar uji untuk mapel IPA.
3. Pemeriksaan filter view memakai teks tanpa backtick. `information_schema` menyimpan definisi dengan backtick, jadi pencarian diubah.

## 9. Catatan & sisa pekerjaan

- Kolom **`nilai_akhir` di view** tidak dipakai API, karena API menghitungnya di PHP untuk paritas dengan frontend. Kolom tetap ada agar view kompatibel.
- **Berkas yatim:** belum ada alat pembersih berkala (catatan M4). Saat ini tidak ada berkas yatim.
- **T-1** (batas percobaan login) tetap **wajib sebelum produksi**.
- **Integrasi frontend** (halaman Rekap Nilai, Nilai Saya, dan tiga dashboard memakai API) dan **migrasi data browser** dikerjakan di tahap berikutnya. **Tidak dijalankan** di M7.
