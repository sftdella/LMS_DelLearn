# BACKEND MILESTONE 3 — API Master Data

Dikerjakan 10 Desember 2026. Lanjutan dari [BACKEND-MILESTONE-2.md](BACKEND-MILESTONE-2.md). Rancangan database: [DATABASE-DESIGN.md](DATABASE-DESIGN.md).

**Ringkasnya:** backend kini punya API lengkap untuk **Mata Pelajaran, Kelas, Pengajar, Peserta (termasuk pindah kelas), dan Pertemuan**: lihat, tambah, ubah, dan hapus lunak, dengan pembatasan akses per role di server. Aturan validasi dan pesannya disalin dari frontend, sehingga integrasi nanti menampilkan pesan yang sama. **Frontend tidak diubah** (integrasi ditunda ke tahap tersendiri bersama migrasi data), **struktur tabel tidak diubah**, dan database tetap hanya berisi seed.

---

## 1. Keputusan pemilik yang diterapkan

| Keputusan | Penerapan |
| --- | --- |
| Integrasi frontend ditunda | `assets/`, `pages/`, `index.html`, `layout.html` tidak disentuh (diverifikasi `git diff` kosong) |
| Hapus = hapus lunak (Kelas, Pengajar, Peserta, Pertemuan) | §6 |
| Akun pengajar/peserta sementara lewat `database/seeds/buat_akun.php` | Kebutuhan tahap berikutnya dicatat di §9 |
| T-9: Pengajar/Peserta berstatus "Tidak Aktif" tidak boleh login | `AuthService` + `UserRepository`; session yang sedang berjalan langsung berakhir |
| T-1 (batas percobaan login) ditunda | **Wajib sebelum produksi** (§10) |
| Kode otomatis aman saat beberapa admin bekerja bersamaan | §7, diuji paralel lewat Apache XAMPP |
| A1: kode kelas = kode mapel + tingkat (mis. M8), boleh sama | Nama kelas yang unik |
| B: batas panjang sesuai kolom database | Pesan jelas, mis. "Nama kelas maksimal 100 karakter." |
| C: pindah kelas lewat `PUT /peserta/{id}` | Tanpa endpoint terpisah |

## 2. File

```text
backend/src/
├── routes.php                    (+ 23 rute M3; total 31 rute — dihitung dari Router::daftarRute())
│                                  catatan: laporan M3 awal menyebut "+22" — keliru, yang benar 23
├── Layanan.php                   (+ pembuat controller/service M3)
├── Core/
│   ├── Masukan.php               BARU — pembaca input seperti normalisasi*() frontend
│   └── DbGalat.php               BARU — kenali pelanggaran UNIQUE & deadlock
├── Controllers/
│   ├── KelasController.php       BARU — /mapel, /kelas
│   ├── PengajarController.php    BARU — /pengajar
│   ├── PesertaController.php     BARU — /peserta, /kelas/{id}/peserta
│   └── PertemuanController.php   BARU — /kelas/{id}/pertemuan, /pertemuan/{id}
├── Services/
│   ├── Transaksi.php             BARU — transaksi + ulang otomatis bila deadlock
│   ├── KelasService.php          BARU
│   ├── PengajarService.php       BARU
│   ├── PesertaService.php        BARU
│   ├── PertemuanService.php      BARU — jadwal & status efektif
│   ├── AksesService.php          + pastikanKelolaKelas()
│   └── AuthService.php           + T-9 (status profil)
└── Repositories/
    ├── KelasRepository.php       BARU
    ├── PengajarRepository.php    BARU
    ├── PesertaRepository.php     BARU
    ├── PertemuanRepository.php   BARU
    └── UserRepository.php        + status profil pengajar/peserta
backend/public/index.php          + deadlock/kunci → 409 "coba lagi" (bukan 500)
backend/tests/uji_master.php      BARU — 157 kasus uji + 1 pemeriksaan pembersihan (158 dengan Apache; 148 tanpa bagian X)
```

Semua SQL ada di Repository dan memakai prepared statement. Nama kolom/tabel yang disusun dinamis hanya berasal dari daftar tetap di kode.

## 3. Kontrak data (JSON = objek frontend)

Nama isian JSON sama dengan objek di `assets/js/script.js`. Isian teks kosong dikirim sebagai `""` (di database `NULL`). Nama isian di `errors` = nama isian input, dengan teks pesan dari `validate*()` frontend.

**Kelas** — `{ id, kode, nama, mapel, mapelId, tingkat: "SMP Kelas 8", keterangan, pengajarId, pengajar (nama atau "Belum ditentukan"), kapasitas, peserta (jumlah), status }`. Input: `nama, mapel (nama), tingkat, keterangan, pengajarId, kapasitas, status`.

- Nama: wajib, 3–100 karakter, unik tanpa membedakan huruf besar/kecil.
- Pengajar: wajib. Pengajar Tidak Aktif hanya boleh bila memang pengajar lama kelas itu.
- Kapasitas: bilangan bulat > 0 dan ≥ peserta terdaftar.
- Keterangan: maksimal 255.
- Kode dihitung ulang setiap kali disimpan.

**Pengajar** — `{ id, kode, nama, gelar, nip, email, mapel, mapelId, status, kelasDiampu: [{id, nama, status}], punyaAkun (hanya Admin) }`. Input: `nama, gelar, nip, email, mapel, status`.

- Nama: 3–100 karakter, unik.
- Gelar: maksimal 20.
- NIP: opsional, 18 digit (spasi boleh), unik.
- Email: wajib dan unik di antara pengajar.
- Status Tidak Aktif ditolak bila masih mengampu kelas Aktif.

**Peserta** — `{ id, nis, nama, email, sekolah, kelasId (null = belum ada kelas), status, gender, punyaAkun (hanya Admin) }`. Input: `nama, email, sekolah, kelasId, status, gender`.

- Nama: 3–100 karakter.
- Email: wajib dan unik di antara peserta.
- Sekolah: maksimal 60.
- `kelasId`: wajib dikirim (angka atau `null`). Kelas penuh ditolak, kecuali peserta memang sudah di kelas itu.
- NIS otomatis dan tidak dapat diubah.

**Pertemuan** — `{ id, kelasId, nomor, judul, tanggal, status, modeAkses, komponen[], statusEfektif, jadwal: {mulai, selesai} }`. Input: `nomor, judul, tanggal, status, modeAkses (opsional), komponen[]`.

- Nomor: 1–30, unik per kelas.
- Topik: 3–80 karakter.
- Tanggal: harus tanggal yang benar-benar ada.
- Mode manual + status Selesai wajib punya kelima komponen.
- Kunci komponen yang tidak dikenal diabaikan.

## 4. Daftar endpoint

POST/PUT/DELETE otomatis wajib header `X-CSRF-Token` (router M2). Semua endpoint wajib login.

| Method | Alamat | Siapa | Keterangan |
| --- | --- | --- | --- |
| GET | `/mapel` | semua | 5 mata pelajaran |
| GET | `/kelas` | semua | Admin: semua · Pengajar: yang diampu · Peserta: kelas aktifnya |
| GET | `/kelas/{id}` | semua | `AksesService::pastikanKelas` |
| POST | `/kelas` | Admin | 201 |
| PUT | `/kelas/{id}` | Admin | semua isian dikirim ulang (seperti form) |
| DELETE | `/kelas/{id}` | Admin | hapus lunak; `{pesertaDilepas}` |
| GET | `/kelas/{id}/peserta` | Admin, pengampu | peserta aktif kelas itu |
| GET | `/pengajar` | Admin | + `kelasDiampu`, `punyaAkun` |
| GET | `/pengajar/{id}` | Admin; pengajar itu sendiri | |
| POST / PUT / DELETE | `/pengajar`, `/pengajar/{id}` | Admin | hapus ditolak 409 bila masih mengampu kelas |
| GET | `/peserta[?kelasId=ID\|none]` | semua | Admin: semua · Pengajar: peserta aktif di kelasnya · Peserta: dirinya |
| GET | `/peserta/{id}` | semua | `AksesService::pastikanPeserta` |
| POST / PUT / DELETE | `/peserta`, `/peserta/{id}` | Admin | `PUT` dengan `kelasId` lain = pindah kelas |
| GET | `/kelas/{id}/pertemuan` | semua yang boleh mengakses kelas | urut nomor + `hariIni` (tanggal server) |
| GET | `/pertemuan/{id}` | sama | |
| POST | `/kelas/{id}/pertemuan` | Admin, pengampu | |
| PUT | `/pertemuan/{id}` | Admin, pengampu | `modeAkses` tidak dikirim → mode lama dipertahankan |
| PUT | `/pertemuan/{id}/akses` | Admin, pengampu | `{modeAkses, status}` (override / kembali otomatis) |
| DELETE | `/pertemuan/{id}` | Admin, pengampu | hapus lunak; `{kontenDilepas: {modul, evaluasi, tugas}}` |

Kode respons: 200, 201 (dibuat), 401, 403, 404, 409 (konflik: pengajar masih mengampu, atau data sedang diubah pengguna lain), dan 422 (validasi). Bentuk tetap `{ok, data}` / `{ok, pesan, errors}`.

## 5. Pembatasan akses (di server)

- **Admin**: semua data. Data yang tidak ada → 404.
- **Pengajar**: kelas yang diampu (`kelas.pengajar_id`), peserta yang **aktif** di kelas itu, data dirinya sendiri, dan mengelola pertemuan kelasnya. Kelas/pertemuan/peserta lain → **403**, juga bila datanya tidak ada (keberadaan tidak dibocorkan).
- **Peserta**: kelas aktifnya, pertemuannya (termasuk status efektif), dan data dirinya. Peserta lain (sekelas pun), daftar peserta kelas, dan semua aksi ubah → 403.
- Role selalu dari database dan dibaca ulang setiap request; role di request diabaikan.

## 6. Hapus lunak (keputusan pemilik)

| Data | Yang terjadi | Yang TIDAK terjadi |
| --- | --- | --- |
| Kelas | `deleted_at` diisi; semua keanggotaan Aktif → **Keluar** (+`keluar_pada`), sehingga peserta menjadi "Belum ada kelas" | Pertemuan, nilai, hasil, dan riwayat tidak dihapus (tersembunyi bersama kelasnya) |
| Pengajar | Ditolak (409) bila masih mengampu kelas; bila tidak, `deleted_at` diisi dan akun login-nya otomatis tidak bisa login | Kode PGJ tidak dipakai ulang |
| Peserta | `deleted_at` diisi; keanggotaan Aktif → Keluar | **Nilai & riwayat pengerjaan tetap** (berbeda dengan frontend lama yang menghapusnya); NIS tidak dipakai ulang |
| Pertemuan | `deleted_at` diisi; `pertemuan_id` di **modul, evaluasi, tugas** → NULL (dilepas, sama dengan `lepasDariPertemuan()`) | Konten tidak dihapus; `percobaan` & `nilai` tidak menyimpan `pertemuan_id`, jadi riwayat tidak berubah |

Nama kelas/pengajar, email, NIP, dan nomor pertemuan dari data yang dihapus lunak dapat dipakai lagi. Endpoint untuk **memulihkan** data yang dihapus belum dibuat.

## 7. Keamanan saat beberapa admin bekerja bersamaan

| Hal | Mekanisme | Hasil uji paralel (Apache XAMPP, 8 admin) |
| --- | --- | --- |
| NIS | Transaksi + kunci bernama MySQL `GET_LOCK('dellearn:nis')` + NIS terbesar (termasuk yang dihapus) + 1 + `UNIQUE(nis)` + ulang bila bentrok | 8 × 201, NIS 20260001–20260008 tanpa duplikat/celah |
| Kode pengajar | Dibentuk dari ID AUTO_INCREMENT baris itu sendiri di dalam transaksi + `UNIQUE(kode)` — tanpa "terbesar + 1" | 8 × 201, kode unik = PGJ-(ID) |
| Nama kelas / email / NIP / nomor pertemuan | Pemeriksaan + `UNIQUE` database sebagai pemutus akhir; bentrok → 422 dengan pesan frontend | 8 kelas bernama sama → 1 × 201, 7 × 422; 6 × Pertemuan 5 → 1 × 201, 5 × 422 |
| Kapasitas kelas | Baris kelas dikunci (`FOR UPDATE`) sebelum menghitung peserta | 8 peserta ke kelas berkapasitas 3 → tepat 3 masuk; 3 pindahan ke kelas berkapasitas 1 → tepat 1 |
| Pengajar nonaktif/dihapus vs ditugaskan ke kelas | Baris pengajar dikunci di kedua proses | — |
| Deadlock | Urutan kunci seragam (kunci NIS → peserta → kelas; pengajar → kelas); transaksi diulang otomatis maks. 3× bila terkena deadlock; bila tetap gagal → 409 "Data sedang diubah pengguna lain. Silakan coba lagi." | Sebelum ada pengulangan: 1 dari 3 pindahan paralel mendapat 409 (data tetap benar). Sesudahnya: 3 putaran tanpa 409 |

## 8. Pertemuan: jadwal & status efektif

Logika `jadwalPertemuan()` / `statusPertemuan()` frontend dipindah ke server:

- **Jadwal:** mulai = tanggal; selesai = 1 hari sebelum pertemuan berikutnya di kelas yang sama, maksimal 7 hari.
- **Status efektif:**
  - Mode **manual** → status tersimpan.
  - Mode **otomatis** → dihitung dari hari ini: sebelum mulai "Belum Dimulai", di antara mulai–selesai "Berjalan", sesudahnya "Selesai".
- "Hari ini" memakai **tanggal server** (zona `APP_TIMEZONE`, Asia/Jakarta), bukan tanggal perangkat seperti di frontend. Ini dasar pembatasan pengerjaan di M5 (hanya "Berjalan" yang boleh mengerjakan).
- `PUT /pertemuan/{id}/akses` = `aturAksesPertemuan()`: mengubah mode, dan status hanya untuk manual. Tanggal tidak diubah.

## 9. Kebutuhan pengelolaan akun (untuk tahap berikutnya)

Sementara ini akun dibuat dengan `database/seeds/buat_akun.php` (hanya bisa untuk profil yang sudah ada). Yang dibutuhkan pada tahap pengelolaan akun:

1. **Pembuatan akun dari Admin**: `POST /pengajar/{id}/akun` dan `POST /peserta/{id}/akun`. Email login (boleh berbeda dari email profil), username, dan password awal dibuat acak lalu **ditampilkan sekali**, atau dikirim sebagai tautan aktivasi. Tidak ada password bawaan.
2. **Pengaitan profil**: satu akun ↔ satu profil (`user_id` UNIQUE sudah ada di database). Endpoint untuk melepas/mengganti kaitan; tidak boleh mengaitkan profil yang terhapus.
3. **Reset password oleh Admin**: password sementara + wajib ganti saat login berikutnya (butuh kolom penanda — perubahan struktur, perlu persetujuan).
4. **Ganti password sendiri**: wajib password lama; semua session lain diakhiri.
5. **Nonaktifkan/aktifkan akun** (`users.status`) terpisah dari status profil.
6. **Lupa password** (opsional): butuh email keluar dan token sekali pakai berbatas waktu (tabel baru).
7. Daftar `punyaAkun` di respons Admin sudah tersedia untuk menampilkan status akun di Data Pengajar/Peserta.

## 10. Pengujian

```bat
C:\xampp\php\php.exe backend\tests\uji_master.php
C:\xampp\php\php.exe backend\tests\uji_master.php --url=http://localhost/dellearn/backend/public
```

`--bagian=KGPTX` memilih sebagian. Bagian X (paralel) memerlukan `--url` Apache, karena server PHP bawaan melayani satu request sekaligus; tanpa `--url` bagian X dilaporkan **DILEWATI**. Data uji (`UJI …`, `@uji.invalid`) dibuat lalu **dihapus permanen** di akhir, termasuk yang sudah dihapus lunak, dan dicek bahwa jumlah baris kembali seperti semula.

**Hasil (10 Desember 2026):**

| Modul | Uji | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- | --- |
| K — Kelas & Mapel | 35 | lulus | lulus |
| G — Pengajar + T-9 | 34 | lulus | lulus |
| P — Peserta + keanggotaan | 43 | lulus | lulus |
| T — Pertemuan | 35 | lulus | lulus |
| X — Paralel | 10 | dilewati | lulus |
| Pembersihan data uji | 1 | lulus | lulus |
| **Total** | | **148/148** | **158/158** |

Angka di atas dihitung dari keluaran uji sebenarnya (baris `[LULUS]` per bagian pada run final). Angka per modul **tidak** termasuk pemeriksaan pembersihan, sehingga saat satu modul dijalankan sendiri hasilnya +1 (mis. `--bagian=K` → 36). 148 = 35 + 34 + 43 + 35 + 1; 158 = 148 + 10.

**Regresi M1–M2** (setelah M3): `uji_database` 65/65 · `uji_api` 43/43 (bawaan) dan 39/39 (XAMPP) · `uji_auth` 65/65 (bawaan dan XAMPP) · `uji_keamanan` 73/73 (XAMPP) · `cek_koneksi` berhasil. Tidak ada error PHP di log Apache selama uji. Database setelah uji: hanya seed (600 soal, 1.920 opsi; 0 kelas/peserta/pengajar/akun).

Yang diuji antara lain:
- Bentuk JSON setiap entitas.
- Setiap pesan validasi, termasuk batas panjang baru.
- Trim dan perapian spasi; angka berupa teks.
- Pembatasan Admin/Pengajar/Peserta dan akses lintas kelas.
- Token CSRF.
- 404/403 untuk data yang tidak ada.
- Hapus lunak: riwayat Keluar, nilai tetap, konten pertemuan dilepas, dan nama/nomor dapat dipakai lagi.
- Kode tidak dipakai ulang.
- T-9 (login ditolak dan session berakhir).
- Jadwal dan status efektif (H−10/H−3/H+4).
- Override akses.
- Pemrosesan bersamaan (§7).

## 11. Catatan & sisa pekerjaan

- **T-1 batas percobaan login — WAJIB sebelum produksi** (butuh tabel baru, perlu persetujuan).
- **Integrasi frontend + migrasi data**: tahap tersendiri. Sampai saat itu frontend tetap memakai localStorage dan akun demo. Saat integrasi perlu diingat:
  - Status pertemuan frontend memakai tanggal perangkat, sedangkan API memakai tanggal server.
  - Penghapusan di frontend lama bersifat permanen, sedangkan di API lunak.
- **Database masih kosong**: API dapat dicoba setelah akun admin dibuat (`buat_akun.php`), lalu data dimasukkan lewat API.
- **Belum ada**: endpoint pemulihan data yang dihapus, paginasi/pencarian di server (daftar dikirim utuh, sama seperti frontend menyaring di browser; cukup untuk skala bimbel), pengelolaan akun (§9), dan penandaan komponen pertemuan otomatis saat konten dibuat — *koreksi (M4): frontend hanya melakukannya untuk Pretest/Aktivitas/Latihan (`tandaiKomponenSiap`), tidak untuk modul; jadi tugas ini milik M5.*
- Peserta berstatus Tidak Aktif tetap dihitung dalam jumlah peserta kelas (sama dengan frontend), tetapi tidak dapat login (T-9).
- T-7 (`display_errors` di php.ini) dan T-8 (satu origin `localhost`) masih seperti dicatat di M2.
