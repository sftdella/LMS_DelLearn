# BACKEND MILESTONE 6 — Tugas & Pengumpulan Tugas

Dikerjakan 10 Desember 2026. Lanjutan dari [BACKEND-MILESTONE-5.md](BACKEND-MILESTONE-5.md).

**Cakupan: Tugas saja** (keputusan pemilik). Rekap nilai dan dashboard dipindah ke milestone tersendiri sebelum M7 (lihat [BACKEND-PLAN.md](BACKEND-PLAN.md) §6).

**Ringkasnya:** backend kini dapat:
- mengelola tugas (Admin & pengampu), termasuk dokumentasi soal PDF/gambar;
- menerima pengumpulan peserta (ketik langsung atau upload file), menandai keterlambatan, dan mengizinkan kirim ulang sampai dinilai;
- menyimpan penilaian (nilai 0–100 + feedback) yang dapat diubah kembali;
- menampilkan daftar pengumpulan per tugas beserta ringkasannya;
- menyajikan file soal & jawaban hanya kepada yang berhak.

Frontend, struktur tabel, konfigurasi XAMPP, dan `php.ini` **tidak diubah**. Database tetap hanya berisi seed (bank soal 600 soal / 1.920 opsi utuh).

---

## 1. Ruang lingkup (dicocokkan dengan frontend)

| Pekerjaan | Sumber aturan di `script.js` | Status |
| --- | --- | --- |
| Kelola tugas (CRUD + validasi) | `validateTugas()`, form Tugas | Selesai |
| Dokumentasi soal (PDF/JPG/JPEG/PNG ≤ 10 MB) | `fileSoal` di form Tugas | Selesai — lewat `POST /berkas` tujuan `tugas_soal` |
| Pengumpulan ketik / upload / keduanya | `kumpulkanTugas()`, `metode` | Selesai — file jawaban PDF/JPG/JPEG/PNG/DOCX ≤ 10 MB |
| Terlambat & kirim ulang | `kumpulkanTugas()`, `terlambat` | Selesai — terlambat diterima dan ditandai; kirim ulang sampai dinilai |
| Penilaian & feedback | `nilaiTugas()` | Selesai — dapat diubah lagi |
| Status pengumpulan & pemantauan | `getPengumpulanTugas()`, `STATUS_PEMANTAUAN`, `statusItemPeserta()` | Selesai |
| Rekap nilai, nilai efektif, dashboard | `getNilaiEfektif()`, Rekap Nilai | **Dipindah** ke milestone Rekap nilai & dashboard |
| Tugas dalam kunci alur | — | Tidak termasuk (sama dengan frontend: tugas di luar alur berurutan) |

## 2. File

```text
backend/src/
├── routes.php                            + 9 rute M6 (total 68 rute — dihitung dari Router::daftarRute())
├── Layanan.php                           + tugasService(), tugasController(); berkasService() dengan hak lihat lewat tugas
├── Controllers/TugasController.php       BARU
├── Services/TugasService.php             BARU — kelola, kumpul, nilai, daftar pengumpulan, hak berkas
├── Services/BerkasService.php            + tujuan `tugas_soal`, file jawaban `tugas_jawaban` (DOCX diperiksa isinya),
│                                           simpanUnggahan() publik, hak lihat lewat tugas
├── Repositories/TugasRepository.php      BARU
├── Repositories/PengumpulanRepository.php BARU — pengumpulan_tugas + penilaian_tugas
└── Repositories/BerkasRepository.php     + tugasPemakai(), pengumpulanPemakai(), dipakaiSelainTugas()
backend/tests/uji_tugas.php               BARU — 81 uji + 2 pemeriksaan pembersihan
```

Tidak ada perubahan tabel, view, atau trigger. Tabel `tugas`, `pengumpulan_tugas`, `penilaian_tugas` sudah ada sejak M1.

## 3. Kontrak data (ringkas)

**Tugas** — input `{ kelasId, pertemuanId, judul, deskripsi, soal, fileSoalId?, metode, deadline, status }`.

Validasi (pesan dari frontend):
- Judul 3–100 karakter, unik per kelas (tanpa beda huruf besar/kecil): "Judul tugas sudah digunakan di kelas ini."
- Deskripsi wajib, 10–500 karakter.
- Pertemuan wajib dan milik kelas: "Pertemuan tidak termasuk kelas yang dipilih."
- Deadline wajib, format `YYYY-MM-DDTHH:MM`, tidak boleh sebelum tanggal pertemuan ("Deadline tidak boleh sebelum tanggal pertemuan (9 Desember 2026).").
- Status `Draft | Aktif | Ditutup`; metode `ketik | upload | keduanya`.
- Soal teks maks. 3000 karakter. Soal teks **atau** dokumentasi soal wajib ada: "Isi soal tugas (teks) atau unggah dokumentasi soal (PDF/gambar)."
- `fileSoalId`:
  - tidak dikirim → file lama tetap;
  - `null` → file dilepas;
  - id → harus berkas `tugas_soal` milik pengunggah sendiri dan tidak dipakai tugas lain. Bila tidak: "Dokumentasi soal tidak ditemukan. Unggah ulang file (PDF/JPG/JPEG/PNG, maks. 10 MB)."

Bentuk keluaran staf: `{ id, kelasId, pertemuanId, judul, deskripsi, soal, fileSoal: { id, nama, ukuran, tipe, url } | null, metode, deadline, status, pengumpulan: { total, perluDinilai } }`.

Untuk peserta, `pengumpulan` (jumlah sekelas) tidak dikirim. Sebagai gantinya ada:
- `akses: { jadwal, bolehBaca, bolehKirim, alasan }`;
- `statusPeserta` (`Belum dikumpulkan | Ditutup | Dikumpulkan | Dinilai`), `nilai`;
- `pengumpulanSaya` (hanya miliknya sendiri).

Bila pertemuan belum dibuka (`bolehBaca` false), `soal` dan `fileSoal` dikosongkan.

**Pengumpulan** — `POST /tugas/{id}/kumpul` `{ metode?, teks? , berkasId? }`.
- `metode` boleh tidak dikirim: ditebak dari isian (`berkasId` → upload, selain itu ketik).
- Ketik: 10–3000 karakter setelah dirapikan ("Jawaban tugas minimal 10 karakter." / "… maksimal 3000 karakter.").
- Upload: `berkasId` dari `POST /tugas/{id}/berkas`; milik peserta itu sendiri dan tidak dipakai pengumpulan lain. Tanpa file: "Pilih file jawaban terlebih dahulu."
- Metode harus diizinkan tugas: "Tugas ini hanya menerima jawaban dengan metode Ketik Langsung."
- `nilai`, `status`, `terlambat`, `dikumpulkan`, `pesertaId` kiriman klien **diabaikan**.
- Jawaban: 201 `{ pengumpulan, baru: true }` untuk pengumpulan pertama, 200 `{ …, baru: false }` untuk kirim ulang (baris yang sama).

Bentuk pengumpulan: `{ id, tugasId, pesertaId, kelasId, metode, teks, file, dikumpulkan, terlambat, status (Dikumpulkan|Dinilai), nilai, catatan, dinilaiOleh, dinilaiPada }`.

**Penilaian** — `PUT /pengumpulan/{id}/nilai` `{ nilai, catatan }`.
- Nilai bilangan bulat 0–100 ("Nilai wajib diisi." / "Nilai harus berupa bilangan bulat." / "Nilai harus antara 0–100.").
- Feedback maks. 500 karakter ("Feedback maksimal 500 karakter.").
- Nama penilai & waktu dari server. Menilai ulang memperbarui baris penilaian yang sama (tetap 1 baris).

**Daftar pengumpulan** — `GET /tugas/{id}/pengumpulan` → `{ tugas, baris, ringkasan }`.
- `baris`: semua peserta aktif kelas (yang belum mengumpulkan juga), ditambah peserta yang sudah pindah kelas tetapi punya pengumpulan di tugas ini (`pindahKelas: true`). Tiap baris: `{ peserta, kelasId, status, statusPemantauan, nilai, pengumpulan, pindahKelas }`.
- `status`: `Belum mengumpulkan` (tugas belum Ditutup) / `Tidak mengumpulkan` (Ditutup) / `Perlu dinilai` / `Dinilai`.
- `statusPemantauan`: `Belum Mengumpulkan / Tidak Mengumpulkan / Sudah Mengumpulkan / Sudah Dinilai`.
- `ringkasan`: `peserta, mengumpulkan, perluDinilai, dinilai, terlambat, rataRata (1 desimal, null bila belum ada nilai)`, ditambah bentuk pemantauan M5 `terdaftar, sudah, sedang (0), belum, bernilai`.

## 4. Daftar endpoint (9 rute baru; total 68)

POST/PUT/DELETE otomatis wajib `X-CSRF-Token`. Semua endpoint wajib login.

| Method | Alamat | Siapa | Keterangan |
| --- | --- | --- | --- |
| GET | `/tugas[?kelasId=&pertemuanId=&status=]` | semua | Admin: semua · Pengajar: kelas yang diampu (filter kelas lain → 403) · Peserta: Aktif & Ditutup di kelasnya |
| GET | `/tugas/{id}` | semua | Peserta: tanpa Draft, hanya kelasnya |
| POST | `/tugas` | Admin, pengampu | 201 |
| PUT | `/tugas/{id}` | Admin, pengampu | |
| DELETE | `/tugas/{id}` | Admin, pengampu | hapus lunak |
| POST | `/tugas/{id}/berkas` | Peserta | unggah file jawaban (multipart `file`) → 201 `{ berkas }` |
| POST | `/tugas/{id}/kumpul` | Peserta | 201 baru · 200 kirim ulang |
| GET | `/tugas/{id}/pengumpulan` | Admin, pengampu | daftar + ringkasan |
| PUT | `/pengumpulan/{id}/nilai` | Admin, pengampu | nilai & feedback |

Dokumentasi soal diunggah staf lewat rute M4 `POST /berkas` dengan `tujuan=tugas_soal` (hanya nilai tujuan baru; rute tidak berubah). Peserta tetap ditolak di `POST /berkas` (403). File diunduh lewat `GET /berkas/{id}` (M4).

Jumlah rute dihitung dari `Router::daftarRute()`: 68 = 59 (M1–M5) + 9 (M6).

## 5. Aturan bisnis pengumpulan

- Peserta hanya melihat tugas **Aktif** dan **Ditutup** di kelas aktifnya. Draft dan tugas kelas lain → 403.
- Kirim hanya bila tugas **Aktif** dan pertemuan **Berjalan** (jadwal otomatis atau override pengajar, sama dengan M3/M5):
  - Ditutup → 409 "Pengumpulan tugas ini sudah ditutup oleh pengajar.";
  - Draft → 403;
  - pertemuan Belum Dimulai / Selesai → 403 dengan alasan jadwal (mis. "Pertemuan 3 belum dimulai …").
- Tugas tanpa pertemuan diperlakukan sebagai Berjalan (preseden modul M4).
- **Deadline tidak menolak pengumpulan.** Lewat deadline tetap diterima dan ditandai `terlambat`, sama dengan frontend. Waktu dari jam database; deadline berlaku sampai detik :59 menit tenggat.
- **Kirim ulang** boleh sampai dinilai. Setelah dinilai → 409 "Tugas sudah dinilai pengajar dan tidak dapat dikirim ulang." (juga untuk unggah file jawaban).
- Tugas Ditutup tetap dapat dinilai dan diubah nilainya.
- Peserta pindah kelas: tidak lagi dapat membuka tugas kelas lamanya. Pengumpulan & nilainya tetap tersimpan dan tampil di daftar pengumpulan kelas lama dengan `pindahKelas`.

## 6. Keamanan

| Ancaman | Pencegahan | Diuji |
| --- | --- | --- |
| Peserta memberi nilai sendiri / mengubah status | Nilai, status, waktu, terlambat ditentukan server; `PUT /nilai` hanya staf | Body `nilai: 100, status: Dinilai` diabaikan; peserta → 403 |
| Peserta melihat jawaban peserta lain | Peserta hanya menerima `pengumpulanSaya`; file jawaban hanya untuk pemilik & staf pengampu | 403 |
| Pengajar menilai / membuka kelas lain | `pastikanKelas` per tugas | 403 (pesan frontend) |
| Meminjam file orang lain | `berkasId` harus milik pengirim, tujuan yang benar, dan belum dipakai | 422 |
| File berbahaya / palsu | Ekstensi + isi diperiksa: PDF (header + finfo), gambar (getimagesize + finfo, hanya JPEG/PNG), DOCX (ZIP sah berisi `[Content_Types].xml` & `word/document.xml`, **ditolak bila memuat makro `vbaProject.bin`**); maks. 10 MB; DOCX diunduh sebagai attachment | EXE, PHP, GIF, PDF palsu, teks bernama .docx, ZIP biasa, DOCX bermakro, > 10 MB, file kosong → 422 |
| Membuka soal sebelum waktunya | Dokumentasi soal hanya terbuka bila tugas tidak Draft dan pertemuan boleh dibaca | 403 |
| Akses langsung file | Nama acak, folder `backend/storage/uploads` ditolak Apache & diabaikan Git | Apache → 403 (bagian X) |
| Klik ganda / tab ganda | Baris peserta dikunci; tugas dikunci baca; UNIQUE (tugas, peserta) | 8 kumpul paralel → 1 baris |
| Kirim ulang bersamaan dengan penilaian | Baris pengumpulan dikunci `FOR UPDATE` saat kumpul & nilai | Tidak ada 500; setelah dinilai semua kiriman 409 |

## 7. Hapus lunak

| Data | Yang terjadi | Yang tetap |
| --- | --- | --- |
| Tugas | `deleted_at` diisi; tidak tampil, tidak dapat dikumpulkan/dinilai (404/403); judulnya dapat dipakai lagi | Pengumpulan, penilaian, dan file jawaban |

Frontend menghapus tugas beserta pengumpulannya. Backend memakai hapus lunak sesuai aturan proyek, jadi riwayat tetap tersimpan. Dalam rekap, **nilai tugas yang dihapus tidak dihitung** (keputusan pemilik). `v_rekap_nilai` saat ini masih menghitungnya (begitu juga kuis/TO yang dihapus). Penyesuaiannya dikerjakan di milestone Rekap nilai & dashboard, atas persetujuan pemilik karena mengubah view.

## 8. Pengujian

```bat
C:\xampp\php\php.exe backend\tests\uji_tugas.php
C:\xampp\php\php.exe backend\tests\uji_tugas.php --url=http://localhost/dellearn/backend/public
```

Bagian X memerlukan `--url` Apache; tanpa itu dilaporkan **DILEWATI**. Akun uji sementara (`@uji.invalid`), semua data uji, dan isi file uji di disk dihapus di akhir. Setelah itu dicek bahwa jumlah baris tabel terkait (termasuk `tugas`, `pengumpulan_tugas`, `penilaian_tugas`, `berkas`, bank soal) dan jumlah file storage kembali seperti semula.

**Hasil (dihitung dari baris `[LULUS]` keluaran run final, 10 Desember 2026):**

| Bagian | Uji | Server PHP bawaan | Apache XAMPP |
| --- | --- | --- | --- |
| K — Kelola tugas: CRUD, validasi, role & kelas | 17 | lulus | lulus |
| F — Berkas tugas: dokumentasi soal & file jawaban | 17 | lulus | lulus |
| S — Pengumpulan: ketik/upload, deadline, kirim ulang, status, jadwal, privasi | 25 | lulus | lulus |
| N — Penilaian: nilai & feedback, ubah nilai, batas pengajar | 9 | lulus | lulus |
| P — Daftar pengumpulan, pemantauan, pindah kelas & hapus | 9 | lulus | lulus |
| X — Pengumpulan bersamaan & akses langsung storage | 4 | dilewati | lulus |
| Pembersihan data & file uji | 2 | lulus | lulus |
| **Total** | | **79 lulus, 0 gagal** | **83 lulus, 0 gagal** |

Rumus: 79 = 17 + 17 + 25 + 9 + 9 + 2; 83 = 79 + 4.

Hasil bagian X (Apache):
- 8× `kumpul` paralel oleh peserta yang sama → satu 201 + tujuh 200, satu pengumpulan, 1 baris;
- 7× kirim ulang + 1× penilaian paralel → hanya 200/409, penilaian 200, status akhir Dinilai, 1 baris penilaian;
- 8× kirim ulang setelah dinilai → semua 409, jawaban tidak berubah;
- file jawaban dibuka langsung `…/backend/storage/uploads/…` → 403.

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
- Database: semua tabel data 0 baris, kecuali bank soal (`soal` 600, `opsi_jawaban` 1.920). Tidak ada sisa akun/data uji.
- Trigger: 10, dibaca dengan root (hanya SELECT).
- `backend/storage`: hanya `rahasia/kunci_pengerjaan.key`. `backend/.env`, `storage/uploads/`, `storage/rahasia/` diabaikan Git (`git check-ignore`).
- Frontend: `git diff` kosong. Yang berubah di luar `backend/` hanya dokumen di `docs/`.

**Masalah yang ditemukan selama pengujian:**
1. Satu kali, server PHP bawaan berhenti merespons di tengah bagian F (koneksi ditolak). Masalah ini tidak dapat diulang:
   - bagian K+F lewat server bawaan yang dicatat lognya lulus tanpa galat;
   - pemeriksaan ZipArchive terpisah terhadap semua file DOCX uji normal;
   - dua run penuh berikutnya di server bawaan dan semua run lewat Apache lulus.
   
   Penyebab pastinya belum diketahui. Kemungkinan besar masalah sesaat server pengembangan PHP di Windows, bukan bagian dari Apache.
2. Galat di skrip uji: `array_column` memakai kolom berisi array sebagai kunci (TypeError). Baris itu dihapus.
3. Uji akses langsung storage awalnya mengunggah sebagai peserta yang sudah dinilai (409, tanpa file), sehingga path kosong. Diganti peserta lain yang belum mengumpulkan.

Ketiganya bukan perubahan backend.

## 9. Catatan & sisa pekerjaan

- **Alur integrasi file jawaban:** frontend kini menyimpan file di browser. Saat integrasi, alurnya menjadi `POST /tugas/{id}/berkas` (unggah) lalu `POST /tugas/{id}/kumpul` dengan `berkasId`. Dokumentasi soal: `POST /berkas` (`tujuan=tugas_soal`) lalu `fileSoalId` di form tugas.
- **Rekap nilai & dashboard** → milestone tersendiri sebelum M7, termasuk penyesuaian `v_rekap_nilai` agar tugas/kuis/TO yang dihapus tidak dihitung (butuh persetujuan pemilik).
- **Berkas yatim:** file yang diunggah tetapi tidak jadi dipakai (soal/jawaban yang diganti) tetap tersimpan sampai ada alat pembersih berkala (catatan M4).
- **Deadline** hanya penanda terlambat, tidak menutup pengumpulan (sama dengan frontend). Penutupan dilakukan pengajar dengan status Ditutup.
- **T-1** (batas percobaan login) tetap **wajib sebelum produksi**.
- Integrasi frontend dan migrasi data browser dikerjakan di tahap tersendiri. **Tidak dijalankan** di M6.
