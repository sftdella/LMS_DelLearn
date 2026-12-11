<div align="center">

# DelLearn LMS

### Belajar terarah, mengajar lebih ringan, nilai tercatat rapi.

Learning Management System untuk bimbingan belajar tingkat SMP.<br>
DelLearn menyatukan kelas, materi, evaluasi, try out, dan rekap nilai<br>
dalam satu website dengan tiga portal: **Admin**, **Pengajar**, dan **Peserta**.

<br>

![HTML5](https://img.shields.io/badge/HTML5-E34F26?style=for-the-badge&logo=html5&logoColor=white)
![CSS3](https://img.shields.io/badge/CSS3-1572B6?style=for-the-badge&logo=css3&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)
![PHP](https://img.shields.io/badge/PHP_8.1+-777BB4?style=for-the-badge&logo=php&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB_/_MySQL-003545?style=for-the-badge&logo=mariadb&logoColor=white)
![Apache](https://img.shields.io/badge/Apache_(XAMPP)-D22128?style=for-the-badge&logo=apache&logoColor=white)

<br>

[Tentang](#tentang-dellearn) ·
[Fitur](#fitur-utama) ·
[Preview](#preview-website) ·
[Teknologi](#technology-stack) ·
[Developer](#developer) ·
[Instalasi](#panduan-instalasi) ·
[Struktur](#struktur-proyek)

</div>

<br>

<table>
<tr>
<td align="center" width="25%"><b>3</b><br><sub>Portal pengguna</sub></td>
<td align="center" width="25%"><b>34</b><br><sub>Halaman website</sub></td>
<td align="center" width="25%"><b>74</b><br><sub>Endpoint REST API</sub></td>
<td align="center" width="25%"><b>8</b><br><sub>Jenis aktivitas interaktif</sub></td>
</tr>
</table>

---

## Tentang DelLearn

**DelLearn** adalah Learning Management System (LMS) berbasis web untuk bimbingan belajar SMP. Satu website ini menjadi ruang kerja bersama bagi pengelola, pengajar, dan siswa.

<table>
<tr>
<td width="50%" valign="top">

#### Mengapa dibuat
Bimbel kecil sering mengelola jadwal, materi, tugas, dan nilai secara terpisah: di kertas, grup chat, atau spreadsheet. DelLearn merangkum semuanya dalam satu alur yang konsisten dan mudah dipantau.

</td>
<td width="50%" valign="top">

#### Tujuan
- Pembelajaran per pertemuan yang runtut dan terukur.
- Evaluasi dinilai otomatis oleh server.
- Rekap nilai yang transparan bagi pengajar dan siswa.
- Pengelolaan kelas, peserta, dan pengajar yang rapi.

</td>
</tr>
<tr>
<td width="50%" valign="top">

#### Manfaat
- **Pengelola** melihat kondisi bimbel dalam satu dashboard.
- **Pengajar** menyiapkan materi dan evaluasi tanpa repot menghitung nilai.
- **Siswa** tahu apa yang harus dikerjakan berikutnya dan berapa nilainya.

</td>
<td width="50%" valign="top">

#### Pengguna utama
| Peran | Siapa |
| --- | --- |
| Admin | Pengelola bimbel |
| Pengajar | Tutor mata pelajaran |
| Peserta | Siswa SMP kelas 7–9 |

</td>
</tr>
</table>

> **Mata pelajaran:** Matematika, Bahasa Indonesia, Bahasa Inggris, IPA, dan IPS.

---

## Fitur Utama

<table>
<tr>
<td width="33%" valign="top">

### Admin Portal
Pusat kendali bimbel.

- **Dashboard**: statistik kelas, peserta, kapasitas kursi, pengajar aktif, TO mendatang, dan distribusi modul.
- **Data Kelas**: tambah, ubah, dan hapus kelas beserta pengajar dan kapasitasnya.
- **Data Peserta**: kelola siswa, pindah kelas dengan riwayat keanggotaan, ekspor CSV.
- **Data Pengajar**: kelola tutor dan kelas yang diampu.
- **Try Out PTS & PAS**: jadwal dan susunan soal.
- **Rekap Nilai**: nilai seluruh kelas.

</td>
<td width="33%" valign="top">

### Pengajar Portal
Ruang kerja tutor.

- **Dashboard**: kelas yang diampu, pertemuan mendatang, aktivitas terbaru.
- **Pertemuan**: jadwal dan komponen setiap pertemuan.
- **Materi & evaluasi**: Pretest, Modul (tulis materi atau PDF), Aktivitas Interaktif, Latihan Soal, Kuis.
- **Kelola Soal**: dari bank soal atau buat sendiri.
- **Tugas**: pengumpulan dan penilaian.
- **Pemantauan & Hasil Peserta**: siapa yang sudah atau belum mengerjakan.
- **Rekap Nilai** dan **Try Out**.

</td>
<td width="33%" valign="top">

### Peserta Portal
Ruang belajar siswa.

- **Dashboard & Kelas Saya**: progres dan jadwal.
- **Pertemuan Saya**: alur belajar berurutan, dari Pretest → Modul → Aktivitas → Latihan → Kuis.
- **Baca Modul**: termasuk penampil PDF.
- **Aktivitas Interaktif**: belajar sambil bermain.
- **Tugas**: dikumpulkan dengan mengetik jawaban atau mengunggah file.
- **TO PTS & PAS**: dengan timer dari server.
- **Nilai Saya**: rincian dan riwayat nilai.

</td>
</tr>
</table>

<details>
<summary><b>8 jenis Aktivitas Interaktif</b></summary>
<br>

| Jenis | Cara bermain |
| --- | --- |
| Menjodohkan | Pasangkan istilah dengan pasangannya |
| Kelompokkan (Drag & Drop) | Tarik kartu ke kelompok yang tepat |
| Susun Urutan | Urutkan langkah dari awal sampai akhir |
| Benar atau Salah | Tentukan benar atau salah setiap pernyataan |
| Pilih Gambar | Pilih semua kartu yang sesuai |
| Susun Kata | Susun kata menjadi kalimat yang benar |
| Cari Kesalahan | Temukan bagian yang salah dan perbaikannya |
| Mini Challenge | Jawab tantangan sebelum waktu habis |

</details>

<details>
<summary><b>Penilaian & keamanan</b></summary>
<br>

**Penilaian**
- Nilai akhir = **20% Tugas + 20% Kuis + 30% TO PTS + 30% TO PAS**.
- Jawaban pretest, latihan, kuis, aktivitas, dan try out dinilai di server. Kunci jawaban tidak dikirim ke browser.
- Bank soal awal berisi soal pilihan ganda dan benar/salah untuk 5 mata pelajaran × 12 pertemuan.

**Keamanan**
- Login berbasis session dengan proteksi CSRF.
- Password disimpan sebagai hash bcrypt.
- Pengguna wajib mengganti password saat login pertama.
- Login yang gagal berulang dibatasi (per akun dan per IP).
- Hak akses diperiksa per role di setiap endpoint.
- Data dihapus secara *soft delete*, sehingga riwayat nilai tetap tersimpan.
- Folder sensitif (`backend/`, `database/`, `docs/`, `.env`, `.git`) ditutup dari akses browser.

</details>

---

## Preview Website

<div align="center">

<sub><i>Screenshot aplikasi akan ditambahkan.</i></sub>

</div>

| Halaman | Isi yang ditampilkan |
| --- | --- |
| Login | Halaman masuk ketiga role |
| Dashboard Admin | Statistik bimbel, tabel kelas aktif, TO mendatang |
| Dashboard Pengajar | Kelas yang diampu dan pertemuan mendatang |
| Dashboard Peserta | Progres belajar, jadwal, dan nilai |
| Data Kelas | Pengelolaan kelas oleh Admin |
| Pertemuan Saya / Baca Modul | Alur belajar per pertemuan |
| Aktivitas Interaktif / Kuis | Pengalaman belajar interaktif siswa |

<!--
  Galeri screenshot — aktifkan setelah file gambar tersedia di docs/screenshots/.

<table>
<tr>
<td width="50%"><img src="docs/screenshots/login.png" alt="Halaman Login DelLearn"><p align="center"><sub>Login</sub></p></td>
<td width="50%"><img src="docs/screenshots/dashboard-admin.png" alt="Dashboard Admin DelLearn"><p align="center"><sub>Dashboard Admin</sub></p></td>
</tr>
<tr>
<td width="50%"><img src="docs/screenshots/dashboard-pengajar.png" alt="Dashboard Pengajar DelLearn"><p align="center"><sub>Dashboard Pengajar</sub></p></td>
<td width="50%"><img src="docs/screenshots/dashboard-peserta.png" alt="Dashboard Peserta DelLearn"><p align="center"><sub>Dashboard Peserta</sub></p></td>
</tr>
<tr>
<td width="50%"><img src="docs/screenshots/data-kelas.png" alt="Data Kelas DelLearn"><p align="center"><sub>Data Kelas</sub></p></td>
<td width="50%"><img src="docs/screenshots/pembelajaran.png" alt="Halaman Pembelajaran DelLearn"><p align="center"><sub>Pembelajaran</sub></p></td>
</tr>
<tr>
<td width="50%"><img src="docs/screenshots/aktivitas.png" alt="Aktivitas Interaktif DelLearn"><p align="center"><sub>Aktivitas Interaktif</sub></p></td>
<td width="50%"><img src="docs/screenshots/kuis.png" alt="Kuis DelLearn"><p align="center"><sub>Kuis</sub></p></td>
</tr>
</table>
-->

---

## Technology Stack

<table>
<tr>
<th align="left">Lapisan</th>
<th align="left">Teknologi</th>
</tr>
<tr>
<td><b>Frontend</b></td>
<td>HTML5, CSS3 (responsif, font Inter), JavaScript murni tanpa framework</td>
</tr>
<tr>
<td><b>Penampil PDF</b></td>
<td>PDF.js 3.11 (CDN)</td>
</tr>
<tr>
<td><b>Backend</b></td>
<td>PHP 8.1+ native: REST API JSON dengan router, middleware, controller, service, dan repository buatan sendiri</td>
</tr>
<tr>
<td><b>Database</b></td>
<td>MariaDB 10.4 / MySQL lewat PDO: 28 tabel, 2 view, 10 trigger, foreign key, dan CHECK constraint</td>
</tr>
<tr>
<td><b>Server</b></td>
<td>Apache (XAMPP) dengan proteksi folder lewat <code>.htaccess</code></td>
</tr>
<tr>
<td><b>Pengujian</b></td>
<td>Skrip uji PHP CLI (API, autentikasi, keamanan, master data, materi, evaluasi, tugas, laporan, database)</td>
</tr>
</table>

---

## Developer

<table>
<tr>
<td>

**SEFTIA DELLA FIISYATIR RODHIAH**

| | |
| --- | --- |
| NIM | 231011401012 |
| Kelas | 07TPLE016 |
| Mata Kuliah | Pemrograman Web 2 |

</td>
</tr>
</table>

---

## Panduan Instalasi

> DelLearn dirancang untuk berjalan secara lokal dengan XAMPP di Windows.

### Prasyarat
- XAMPP dengan Apache, MariaDB/MySQL, dan PHP 8.1 atau lebih baru.
- Browser modern (Chrome, Edge, atau Firefox).

### 1. Salin proyek
Letakkan folder proyek di lokasi mana pun, misalnya `C:/Pemrograman Web 2/LMS-Admin-Panel`.

### 2. Daftarkan proyek ke Apache
Tambahkan blok berikut di akhir `C:\xampp\apache\conf\extra\httpd-xampp.conf` (sesuaikan path), lalu restart Apache:

```apache
# ---- DelLearn ----
Alias /dellearn "C:/Pemrograman Web 2/LMS-Admin-Panel"
<Directory "C:/Pemrograman Web 2/LMS-Admin-Panel">
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require local
</Directory>
```

> `AllowOverride All` wajib ada, karena perlindungan folder sensitif ditulis di file `.htaccess` proyek.

### 3. Buat database
Jalankan dari folder proyek:

```bash
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 < database\schema.sql
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 dellearn_db < database\seeds\001_mata_pelajaran.sql
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 dellearn_db < database\seeds\002_bank_soal.sql
```

### 4. Buat user database khusus aplikasi
Aplikasi tidak memakai `root`. Buat user dengan hak terbatas, dan ganti `<password-kuat>` dengan password Anda sendiri:

```sql
CREATE USER 'dellearn_app'@'localhost' IDENTIFIED BY '<password-kuat>';
CREATE USER 'dellearn_app'@'127.0.0.1' IDENTIFIED BY '<password-kuat>';
GRANT SELECT, INSERT, UPDATE, DELETE ON dellearn_db.* TO 'dellearn_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON dellearn_db.* TO 'dellearn_app'@'127.0.0.1';
```

### 5. Konfigurasi backend
Salin `backend/.env.example` menjadi `backend/.env`, lalu isi `DB_PASS` dengan password pada langkah 4. File `backend/.env` tidak ikut ke Git.

### 6. Periksa koneksi

```bash
C:\xampp\php\php.exe backend\tests\cek_koneksi.php
```

Lalu buka `http://localhost/dellearn/backend/public/health`. Hasil yang benar: `{"ok":true,"data":{"status":"ok"}}`.

### 7. Buat akun Admin
Password diketik saat diminta dan tidak tersimpan di file mana pun:

```bash
C:\xampp\php\php.exe database\seeds\buat_akun.php --role=admin --email=admin@dellearn.id --nama="Administrator DelLearn" --username=admin
```

Akun baru wajib mengganti password saat login pertama.

### 8. Buka aplikasi
Buka **`http://localhost/dellearn/pages/login.html`**, masuk sebagai Admin, lalu isi data kelas, pengajar, dan peserta dari Portal Admin.

<details>
<summary><b>Menjalankan pengujian backend</b></summary>
<br>

Pengujian membuat data uji sementara (`@uji.invalid`), lalu menghapusnya kembali:

```bash
C:\xampp\php\php.exe database\tests\uji_database.php
C:\xampp\php\php.exe backend\tests\uji_api.php --url=http://localhost/dellearn/backend/public
C:\xampp\php\php.exe backend\tests\uji_auth.php --url=http://localhost/dellearn/backend/public
```

Skrip lain di `backend/tests/`: `uji_keamanan`, `uji_master`, `uji_materi`, `uji_evaluasi`, `uji_tugas`, dan `uji_laporan`.

</details>

---

## Struktur Proyek

```text
LMS-Admin-Panel/
├── index.html              Dashboard Admin
├── pages/                  33 halaman: login, ganti password, portal Admin, Pengajar & Peserta
├── assets/
│   ├── css/style.css       Seluruh gaya tampilan (responsif)
│   ├── js/api.js           Klien REST API (session, CSRF, penanganan galat)
│   ├── js/script.js        Logika halaman, render, dan validasi formulir
│   └── pdf/                Contoh modul PDF
├── backend/
│   ├── public/             Satu-satunya folder backend yang dapat diakses (index.php = pintu masuk API)
│   ├── src/
│   │   ├── Core/           Router, Request, Response, validasi masukan
│   │   ├── Middleware/     Autentikasi, CSRF, dan role
│   │   ├── Controllers/    Penerima request per modul
│   │   ├── Services/       Aturan bisnis (kelas, evaluasi, penilaian, rekap, login)
│   │   ├── Repositories/   Query database lewat PDO
│   │   └── routes.php      Daftar endpoint API
│   ├── config/             Pembacaan konfigurasi .env & koneksi database
│   ├── storage/            File unggahan dan session (tidak dapat diakses browser)
│   └── tests/              Skrip pengujian API
├── database/
│   ├── schema.sql          Struktur lengkap database
│   ├── seeds/              Mata pelajaran, bank soal, dan skrip pembuatan akun
│   ├── perubahan/          Perubahan skema bertahap (+ rollback)
│   ├── migrations/         Alat migrasi data lama dari browser ke database
│   └── tests/              Pengujian struktur database
└── docs/                   Dokumentasi pengembangan per milestone
```

---

<div align="center">

**DelLearn LMS** · Proyek mata kuliah Pemrograman Web 2

<sub>Dibuat oleh Seftia Della Fiisyatir Rodhiah · 07TPLE016</sub>

</div>
