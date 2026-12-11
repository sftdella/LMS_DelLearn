# BACKEND MILESTONE 4 — Materi & File

Dikerjakan 10 Desember 2026. Lanjutan dari [BACKEND-MILESTONE-3.md](BACKEND-MILESTONE-3.md). Sesuai [BACKEND-PLAN.md](BACKEND-PLAN.md) §4–6: **Modul, upload/unduh berkas berizin, progres modul**.

**Ringkasnya:** backend kini dapat:
- menerima upload file materi (PDF dan gambar) dengan pemeriksaan isi file yang ketat;
- menyimpannya di luar jangkauan browser, lalu menyajikannya hanya kepada pengguna yang berhak;
- mengelola modul pembelajaran (Tulis Materi / Upload PDF);
- mencatat progres belajar modul per peserta, beserta pemantauan untuk pengajar.

Frontend, struktur tabel, konfigurasi XAMPP, dan `php.ini` **tidak diubah**. Database tetap hanya berisi seed.

---

## 1. Ruang lingkup & ketergantungan (diperiksa sebelum implementasi)

| Pekerjaan | Sumber aturan di frontend | Status |
| --- | --- | --- |
| Upload & unduh berkas | `validateModul()` (PDF ≤ 10 MB & isi `%PDF-`; gambar JPG/JPEG/PNG/GIF/WEBP ≤ 500 KB) | Selesai |
| Modul CRUD | `validateModul()`, `normalisasiModul()` | Selesai |
| Akses peserta ke modul | `getKontenPertemuanPeserta()`, `terapkanJadwal()` | Selesai — aturan jadwal pertemuan |
| Progres modul | `setProgresModul()` | Selesai |
| Pemantauan modul | `getPemantauan('modul')`, `STATUS_PEMANTAUAN.modul` | Selesai |
| **Kunci alur berurutan** (modul baru terbuka setelah Pretest) | `alurPertemuan()` / `terapkanKunci()` | **Belum — bergantung pada M5** (butuh data hasil Pretest). Server sekarang menerapkan aturan jadwal saja |
| Penandaan komponen "modul" siap | — | Frontend **tidak** menandai komponen otomatis untuk modul (`tandaiKomponenSiap` hanya dipanggil untuk Pretest/Aktivitas/Latihan), jadi M4 juga tidak. Catatan di dokumen M3 sudah dikoreksi |

Lingkungan: `upload_max_filesize` = `post_max_size` = 40M dan ekstensi `fileinfo` aktif. Tidak perlu mengubah `php.ini`.

## 2. File

```text
backend/src/
├── routes.php                       + 9 rute M4 (total 40 rute — dihitung dari Router::daftarRute())
├── Layanan.php                      + modul/berkas
├── Core/Request.php                 + upload multipart (batas 12 MB khusus upload; body JSON tetap 1 MB), berkas(), form()
├── Core/Response.php                + Response::berkas() (kirim file dengan header aman)
├── Controllers/BerkasController.php BARU — POST /berkas, GET /berkas/{id}
├── Controllers/ModulController.php  BARU — /modul, /modul/{id}/progres
├── Services/BerkasService.php       BARU — pemeriksaan isi file, penyimpanan, hak unduh
├── Services/ModulService.php        BARU — modul, akses peserta, progres, pemantauan
├── Services/PertemuanService.php    + aksesPeserta(), formatTanggal()
├── Repositories/BerkasRepository.php        BARU
├── Repositories/ModulRepository.php         BARU
└── Repositories/ProgresModulRepository.php  BARU
backend/storage/uploads/YYYY/MM/<acak>.<ext>   isi berkas (dibuat otomatis; diabaikan Git; ditolak Apache)
backend/tests/uji_materi.php         BARU — 102 kasus uji + 2 pemeriksaan pembersihan
backend/tests/_klien.php             + unggah() multipart; jeda sebelum membersihkan file session uji
```

## 3. Keamanan berkas

| Ancaman | Pencegahan | Diuji |
| --- | --- | --- |
| File berbahaya menyamar (PHP, SVG berskrip, teks bernama .pdf) | Jenis file ditentukan dari **isi**: tanda `%PDF-` + `finfo` untuk PDF; `getimagesize` + `finfo` untuk gambar. Nama/MIME kiriman pengunggah diabaikan | `shell.php`, kode PHP bernama `.png`, SVG bernama `.png`, `.svg`, PDF palsu → semuanya 422 |
| File dijalankan di server | Disimpan sebagai `storage/uploads/YYYY/MM/<32 hex acak>.<ext dari server>` (hanya pdf/jpg/png/gif/webp); folder `backend/` ditolak Apache (hardening M2) | Akses langsung ke file, folder, varian huruf besar, `../`, `%2e%2e` → 403 (Apache XAMPP) |
| Nama file berisi path (`../../`) | Hanya nama dasar yang dicatat untuk tampilan; nama di disk selalu acak | `../../../backend/public/evil.pdf` → tercatat `evil.pdf`, tidak ada file di `public/` |
| Ditafsirkan browser sebagai HTML/skrip | `Content-Type` dari server + `X-Content-Type-Options: nosniff`; gambar dengan `CSP default-src 'none'`; `X-Frame-Options: SAMEORIGIN` | Header diperiksa |
| Mengunduh file orang lain | `GET /berkas/{id}` hanya untuk Admin, pengunggah, atau siapa pun yang **boleh membaca modul pemakainya** (aturan sama dengan `GET /modul/{id}`) | Pengajar lain, peserta kelas lain, modul Draft/Belum Dimulai/terhapus → 403 |
| "Meminjam" file orang lain ke modul sendiri | Berkas hanya boleh dipasang oleh pengunggahnya (atau bila sudah terpasang di modul itu) dan tidak sedang dipakai di tempat lain | Berkas unggahan pengajar lain / sudah dipakai modul lain → 422 |
| File sangat besar | Request upload > 12 MB ditolak (413) sebelum diproses; PDF > 10 MB dan gambar > 500 KB → 422 | Diuji |
| Upload tanpa izin | Hanya Admin & Pengajar; CSRF otomatis (router M2) | Tamu 401, peserta 403, tanpa token 403 |

## 4. Kontrak data

**Berkas** — `{ id, nama (nama asli), ukuran, tipe (MIME dari server), url: "/berkas/{id}" }`. Path di disk tidak pernah dikirim.

**Modul** — sama dengan objek modul frontend: `{ id, kelasId, pertemuanId, judul, deskripsi, format, isi, contoh, rangkuman, file, gambar, status }`.

- Perbedaan dari frontend: isi file **tidak** disimpan sebagai data URL. Isian `file` dan `gambar` berupa metadata berkas + `url` unduh berizin; `gambar` ditambah `keterangan`.
- Input: `kelasId, pertemuanId, judul, deskripsi, format, isi, contoh, rangkuman, status`, ditambah `fileId` (Upload PDF) atau `gambarId` + `gambarKeterangan` (Tulis Materi). Alurnya: unggah dulu (`POST /berkas`), lalu kirim ID berkasnya.
- Isian yang tidak sesuai format diabaikan, sama dengan `normalisasiModul()`: PDF → isi/contoh/rangkuman/gambar dikosongkan; Tulis Materi → file PDF dilepas.

Validasi (pesan dari `validateModul()`):
- Judul: 3–100 karakter, unik per kelas.
- Pertemuan: wajib, dan harus milik kelas yang dipilih.
- Deskripsi: 10–300 karakter.
- Isi: ≥ 20 karakter (Tulis Materi).
- Contoh: maks. 2000; rangkuman: maks. 1000; keterangan gambar: maks. 150.
- File: Upload PDF wajib punya file.
- Status: Aktif atau Draft.
- **Batas baru (keputusan B M3):** isi maks. 200.000 karakter (kolom `MEDIUMTEXT`, body JSON maks. 1 MB).

**Untuk peserta** ditambah:
- `akses: { status, bolehBaca, bolehCatat, alasan }` (status = status efektif pertemuan, dihitung dengan tanggal server);
- `progres: { status, dibuka, selesai } | null`.

Bila belum boleh dibaca, isi/contoh/rangkuman/file/gambar dikosongkan.

**Progres** — `PUT /modul/{id}/progres { status: "Sedang dipelajari" | "Selesai" }` → `{ progres, dicatat, alasan }`.

**Pemantauan** — `GET /modul/{id}/progres` → `{ modul, statusList: [Belum Membuka, Sedang Dipelajari, Selesai], baris: [{ peserta {id, nis, nama}, kelasId, status, dibuka, selesai, pindahKelas }], ringkasan: { terdaftar, sudah, sedang, belum } }`.

## 5. Daftar endpoint

POST/PUT/DELETE otomatis wajib `X-CSRF-Token`. Semua endpoint wajib login; tidak ada rute publik baru.

| Method | Alamat | Siapa | Keterangan |
| --- | --- | --- | --- |
| POST | `/berkas` | Admin, Pengajar | multipart: `file`, `tujuan` = `modul_pdf` \| `modul_gambar` → 201 |
| GET | `/berkas/{id}[?unduh=1]` | sesuai hak | isi file (inline / attachment) |
| GET | `/modul[?kelasId=&pertemuanId=]` | semua | Admin: semua · Pengajar: kelas yang diampu (termasuk Draft) · Peserta: modul Aktif kelasnya + akses + progres |
| GET | `/modul/{id}` | semua | Peserta: 403 + alasan bila pertemuan Belum Dimulai |
| POST | `/modul` | Admin, pengampu | 201 |
| PUT | `/modul/{id}` | Admin, pengampu | semua isian dikirim ulang; pindah kelas hanya ke kelas yang juga diampu |
| DELETE | `/modul/{id}` | Admin, pengampu | hapus lunak |
| PUT | `/modul/{id}/progres` | Peserta | catat progres |
| GET | `/modul/{id}/progres` | Admin, pengampu | pemantauan modul |

## 6. Aturan akses & progres

**Peserta** hanya dapat membaca modul yang **Aktif** di **kelas aktifnya**. Selain itu 403, dan keberadaan modul lain tidak dibocorkan. Hak baca bergantung pada status efektif pertemuan:

| Status efektif pertemuan | Baca modul & unduh file | Progres |
| --- | --- | --- |
| Belum Dimulai | Tidak (403, "Pertemuan N belum dimulai — dibuka …") | Tidak (403) |
| Berjalan | Ya | Dicatat |
| Selesai | Ya (baca saja) | Tidak dicatat (200, `dicatat: false`, alasan) |
| Modul tanpa pertemuan (pertemuannya dihapus) | Ya | Dicatat |

Aturan progres:
- Status yang sudah **Selesai** tidak turun lagi.
- Waktu selesai **pertama** dipertahankan. Ini perbedaan kecil dari frontend, yang menimpa waktu selesai setiap kali ditandai selesai.
- Satu baris progres per peserta per modul (UNIQUE). Bila dua tab membuka modul bersamaan, request yang kalah tidak gagal tetapi memperbarui baris yang sudah ada.

**Pemantauan** menampilkan peserta aktif kelas, ditambah peserta yang sudah pindah atau keluar kelas tetapi punya progres di modul itu (`pindahKelas: true`). Peserta yang keluar kelas tidak dapat lagi membaca modul kelas lamanya.

## 7. Hapus lunak

| Data | Yang terjadi | Yang tetap |
| --- | --- | --- |
| Modul | `deleted_at` diisi; tidak tampil; peserta tidak dapat membaca/mengunduh | Progres peserta, tautan & isi berkas; pengunggah/Admin masih dapat mengunduh berkasnya; judul dapat dipakai lagi |
| Ganti/lepas file modul | Tautan `modul_file` diganti | Berkas lama tetap tersimpan (dapat dipasang lagi oleh pengunggahnya) |
| Pertemuan dihapus (M3) | Modul dilepas (`pertemuanId` = null) dan tetap dapat dibaca peserta | Isi modul |

## 8. Pengujian

```bat
C:\xampp\php\php.exe backend\tests\uji_materi.php
C:\xampp\php\php.exe backend\tests\uji_materi.php --url=http://localhost/dellearn/backend/public
```

`--bagian=BMRS` memilih sebagian. Bagian S (akses langsung ke folder penyimpanan) memerlukan `--url` Apache; tanpa itu dilaporkan **DILEWATI**. Data uji dan **isi berkas uji di disk** dihapus di akhir, dan dicek bahwa jumlah baris tabel serta jumlah file di `storage/uploads` kembali seperti semula.

**Hasil (dihitung dari baris `[LULUS]` keluaran run final, 10 Desember 2026):**

| Bagian | Uji | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- | --- |
| B — Berkas: upload, validasi isi, unduh berizin | 27 | lulus | lulus |
| M — Modul: kelola, validasi, akses per role & jadwal | 50 | lulus | lulus |
| R — Progres & pemantauan | 17 | lulus | lulus |
| S — Penyimpanan tidak dapat dibuka langsung | 8 | dilewati | lulus |
| Pembersihan (baris DB + file di disk) | 2 | lulus | lulus |
| **Total** | | **96/96** | **104/104** |

Rumus: 96 = 27 + 50 + 17 + 2; 104 = 96 + 8.

**Regresi M1–M3 setelah M4:**

| Suite | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- |
| `uji_database` (M1) | 65/65 | — |
| `uji_api` (M2) | 43/43 | 39/39 |
| `uji_auth` (M2) | 65/65 | 65/65 |
| `uji_keamanan` (M2) | — | 73/73 |
| `uji_master` (M3) | 148/148 | 158/158 |
| `cek_koneksi` | berhasil | — |

Tidak ada error PHP di log Apache selama uji.

**Masalah yang ditemukan selama pengujian** (semuanya di skrip uji, bukan di backend):
1. Arrow function menyalin variabel token CSRF saat dibuat, sehingga request uji terkirim tanpa token. Backend menolaknya dengan benar (403).
2. Microsoft Defender mengkarantina file uji berisi payload ala *webshell*. Isinya diganti kode PHP yang tak berbahaya; pengujiannya tetap sama.
3. Ekspektasi "tamu upload → 401" keliru: router memeriksa CSRF lebih dulu, sehingga tanpa token hasilnya 403. Uji kini memakai token sah.
4. Dua pemeriksaan uji keliru: *array union* `+` dan `?? 0) === null`. Semua suite sudah diperiksa, dan pola kedua tidak ada lagi.
5. Run uji yang berhenti mendadak meninggalkan 5 file session uji (PHP menulis session setelah respons terkirim). Pembersih kini menunggu sebentar, dan 5 file itu sudah dihapus.

## 9. Catatan & sisa pekerjaan

- **Kunci alur berurutan** (modul terbuka setelah Pretest dikerjakan) → **M5**, setelah API Pretest/percobaan ada. Saat ini server hanya menerapkan aturan jadwal pertemuan.
- **Berkas yatim:** file yang diunggah tetapi tidak pernah dipasang ke modul tetap tersimpan. Perlu alat pembersih berkala (mis. berkas tak terpakai > 24 jam milik pengunggahnya) di tahap berikutnya.
- **Berkas lama** yang diganti tidak dihapus dari disk, agar riwayat aman. Alat pembersih yang sama dapat menanganinya.
- **PDF contoh data awal** (`assets/pdf/`) akan disalin oleh alat migrasi (M1) saat tahap integrasi + migrasi.
- **T-1** (batas percobaan login) tetap **wajib sebelum produksi**. T-7 dan T-8 seperti dicatat di M2.
- Integrasi frontend (upload dari form modul, penampil PDF dari `/berkas/{id}`) dikerjakan di tahap integrasi.
