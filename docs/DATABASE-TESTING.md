# DATABASE TESTING — DelLearn (`dellearn_db`)

Pengujian Milestone 1 Backend · 10 Desember 2026 · lingkungan: Windows 11, XAMPP (PHP 8.1.25, MariaDB 10.4.32), Node 24, Chrome.

## 1. Cara menguji

Semua perintah dijalankan dari folder project. MySQL XAMPP harus berjalan (XAMPP Control Panel → MySQL → Start).

| Uji | Perintah | Mengubah data? |
| --- | --- | --- |
| Koneksi PHP PDO | `C:\xampp\php\php.exe backend\tests\cek_koneksi.php` | Tidak (hanya SELECT) |
| Struktur, constraint, CRUD, trigger, view | `C:\xampp\php\php.exe database\tests\uji_database.php` | Tidak — data uji `UJI-…` dibuat dalam satu transaksi lalu di-ROLLBACK |
| Impor data lama (uji) | lihat `database/migrations/README.md` | Tidak — mode uji di-ROLLBACK |
| phpMyAdmin | `http://localhost/phpmyadmin` → `dellearn_db` → Designer (relasi) | — |

Membangun ulang database kosong (hanya bila `dellearn_db` belum ada — skrip berhenti bila tabel sudah ada, tidak menimpa):

```bat
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 < database\schema.sql
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 dellearn_db < database\seeds\001_mata_pelajaran.sql
C:\xampp\mysql\bin\mysql.exe -u root -p --default-character-set=utf8mb4 dellearn_db < database\seeds\002_bank_soal.sql
```

Konfigurasi koneksi: salin `backend/.env.example` → `backend/.env` dan isi `DB_USER`/`DB_PASS`.

## 2. Pemeriksaan lingkungan

| Pemeriksaan | Hasil |
| --- | --- |
| XAMPP tersedia | Ya — `C:\xampp` (PHP 8.1.25 + `pdo_mysql`, MariaDB 10.4.32) |
| MySQL berjalan | **Awalnya tidak.** Dijalankan dengan `mysqld --defaults-file=mysql\bin\my.ini --standalone` (sama dengan tombol Start XAMPP); log error terakhir bersih |
| Konfigurasi | port 3306, `character-set-server=utf8mb4`, datadir `C:\xampp\mysql\data` |
| Akses | `root@localhost` **tanpa password** (bawaan XAMPP) |
| `dellearn_db` sebelumnya | **Belum ada** → tidak ada konflik; tidak ada tabel yang ditimpa |
| Database lain di server | `db_mahasiswa`, `db_nilai`, `db_reservasi_delima`, `motor_db`, `rentcar`, `toko_della`, `test`, `phpmyadmin` — tidak disentuh: tidak ada perintah yang menargetkannya; daftar database sesudah pekerjaan sama dengan sebelumnya (+ `dellearn_db`) |

## 3. Tabel yang dibuat

27 tabel InnoDB `utf8mb4_unicode_ci` + 2 view + 10 trigger + 56 foreign key:

`users`, `mata_pelajaran`, `pengajar`, `peserta`, `kelas`, `kelas_peserta`, `pertemuan`, `berkas`, `modul`, `modul_file`, `evaluasi`, `tryout`, `soal`, `opsi_jawaban`, `evaluasi_soal`, `aktivitas_kategori`, `aktivitas_item`, `aktivitas_opsi`, `percobaan`, `jawaban_peserta`, `jawaban_aktivitas`, `progres_modul`, `nilai`, `tugas`, `pengumpulan_tugas`, `penilaian_tugas`, `migrasi_peta_id` · view `v_percobaan_terbaik`, `v_rekap_nilai`.

Seed: 5 `mata_pelajaran`; bank soal 600 `soal` (5 mapel × 12 pertemuan × 10) + 1.920 `opsi_jawaban`, setiap soal tepat 1 kunci. Seed dijalankan dua kali → jumlah tetap (idempoten). Tabel lain kosong (belum ada data asli yang dimigrasi).

## 4. Hasil `uji_database.php` — 65 lulus, 0 gagal

| Kelompok | Uji (ringkas) | Hasil |
| --- | --- | --- |
| Database & PDO | koneksi PDO, database aktif, charset utf8mb4 | LULUS |
| Struktur | 27 tabel, semua InnoDB, setiap tabel punya PK, 56 FK, setiap kolom FK ter-index, 2 view | LULUS |
| Seed | 5 mapel; 600 soal bank tepat 1 kunci | LULUS |
| INSERT | users dengan `password_hash` (diverifikasi `password_verify`, password salah ditolak), pengajar, kelas, peserta, kelas_peserta, pertemuan | LULUS |
| SELECT | JOIN kelas–mapel–pengajar–jumlah peserta; kolom SET `komponen_siap` | LULUS |
| UPDATE | ubah kelas | LULUS |
| DELETE | hapus peserta uji tanpa relasi | LULUS |
| UNIQUE | email user (tak peka huruf), nama kelas, nomor pertemuan per kelas, judul modul/kuis per kelas, 1 TO PTS per kelas, 1 pengumpulan per tugas, progres per modul, nomor percobaan | LULUS (ditolak) |
| CHECK | password bukan teks pendek, tingkat 7–9, kapasitas > 0, NIP 18 digit, status sesuai jenis evaluasi, aktivitas wajib tipe, durasi challenge 30–300, TO tanpa pertemuan, upload wajib file, nilai 0–100 (tugas & nilai dasar), progres Selesai wajib waktu | LULUS (ditolak) |
| FK RESTRICT | mapel tidak dikenal; hapus pengajar yang mengampu; hapus kelas berisi pertemuan; hapus soal yang dijawab; hapus evaluasi dengan percobaan; hapus peserta dengan riwayat | LULUS (ditolak) |
| FK SET NULL | hapus pertemuan → modul dilepas (tidak hilang) | LULUS |
| FK CASCADE | hapus percobaan → rincian jawabannya ikut terhapus | LULUS |
| FK komposit | pilihan jawaban harus milik soal yang dijawab; kelas TO = kelas evaluasinya | LULUS (ditolak) |
| Riwayat kelas | peserta maks. 1 kelas aktif; pindah kelas menyimpan riwayat Keluar + Aktif | LULUS |
| Soft delete | nama kelas dapat dipakai lagi, data lama tetap ada; soft delete soal yang sudah dijawab boleh | LULUS |
| Trigger | Kuis hanya 1 kali; hanya 1 percobaan berjalan; teks/kunci soal yang sudah dijawab tidak dapat diubah; butir aktivitas yang dijawab tidak dapat diubah; versi baru butir (soft delete + butir baru) berhasil | LULUS |
| Reuse soal | soal bank dipakai di kuis lewat `evaluasi_soal` | LULUS |
| View | latihan 2 percobaan → skor terbaik 90; `v_rekap_nilai` tugas 88 (hasil), kuis 50 (hasil), PTS 80 (hasil), PAS 90 (dasar) → akhir 78,6 | LULUS |
| Hak akses | `dellearn_app` tanpa DROP/ALTER/CREATE/GRANT | LULUS |
| Kebersihan | jumlah baris 27 tabel sama dengan sebelum uji; tidak ada data `UJI-` tertinggal | LULUS |

Catatan: daftar trigger tidak terlihat oleh `dellearn_app` (sengaja tanpa hak TRIGGER) — diperiksa dengan root: 10 trigger ada; perilakunya diuji di atas. Nilai `AUTO_INCREMENT` beberapa tabel maju karena uji (sifat InnoDB, tidak memengaruhi data).

## 5. Hasil `cek_koneksi.php`

```text
KONEKSI BERHASIL
  Server     : 10.4.32-MariaDB
  Database   : dellearn_db
  User       : dellearn_app@localhost
  Charset    : utf8mb4
  Waktu DB   : 2026-12-10 11:48:28 (PHP: 2026-12-10 11:48:28)
  Tabel/View : 27 / 2
  Mapel      : 5 (prepared statement kode M → Matematika)
```

## 6. Relasi yang diverifikasi

| Relasi | Cara verifikasi |
| --- | --- |
| mata_pelajaran → pengajar, kelas, soal | INSERT dengan mapel tidak dikenal ditolak |
| pengajar → kelas (RESTRICT) | hapus pengajar yang mengampu ditolak |
| kelas → pertemuan (RESTRICT), kelas ↔ peserta (`kelas_peserta`) | hapus kelas ditolak; 1 kelas aktif; riwayat pindah |
| pertemuan → modul (SET NULL) | modul dilepas saat pertemuan dihapus |
| modul ↔ berkas (`modul_file`) | INSERT modul PDF + berkas |
| evaluasi ↔ soal (`evaluasi_soal`), soal → opsi | reuse soal bank; FK komposit jawaban |
| evaluasi → tryout (FK komposit) | TO beda kelas ditolak; 1 TO PTS per kelas |
| evaluasi → aktivitas_kategori/item | drag & drop + jawaban per butir |
| evaluasi/peserta → percobaan (RESTRICT) → jawaban (CASCADE) | lihat §4 |
| tugas → pengumpulan → penilaian | UNIQUE pengumpulan, CHECK nilai, rekap tugas |
| peserta/kelas → nilai; `v_rekap_nilai` | hasil nyata menggantikan nilai dasar |

## 7. Uji alat migrasi (data uji, bukan data asli)

| Uji | Hasil |
| --- | --- |
| `export-localstorage.html` di Chrome (profil sementara, lewat DevTools Protocol) | hanya kunci `dellearn.*` dibaca; file IndexedDB terbaca (nama, tipe, isi); localStorage tidak berubah; bila IndexedDB tidak ada → tidak dibuat |
| `lengkapi-ekspor.js` (data bawaan & data uji campuran) | koleksi tersimpan vs bawaan dikenali; skema aplikasi v8; soal TO otomatis dimaterialisasi (30/40 soal); kunci lama `dellearn.tugas.v1` dilaporkan |
| `import_localstorage.php` mode uji pada `dellearn_db` | lulus tanpa galat; tidak ada data tersimpan |
| `import_localstorage.php --execute` di database sementara `dellearn_uji_tmp` | tersimpan; `v_rekap_nilai` = `getNilaiEfektif()` aplikasi untuk **85/85 peserta**; `--execute` kedua ditolak (anti data ganda). Database sementara & file uji dihapus setelahnya |
| `buat_akun.php --dry-run` | akun admin dapat dibuat, hash terverifikasi, tidak tersimpan; akun peserta untuk peserta yang belum ada ditolak |

## 8. Kendala

1. MySQL XAMPP belum berjalan saat audit — dijalankan dari `mysqld.exe` XAMPP (proses latar). Proses ini tetap berjalan sampai dihentikan (XAMPP Control Panel → Stop, atau `C:\xampp\mysql_stop.bat`). Karena tidak dijalankan lewat Control Panel, status di panel mungkin tidak menunjukkan "running".
2. `root` MySQL XAMPP **tanpa password** (bawaan). Aplikasi tidak memakai root (`dellearn_app`), tetapi root tetap sebaiknya diberi password sebelum server dipakai bersama.
3. Server adalah **MariaDB 10.4**, bukan MySQL 8: schema memakai fitur yang didukung keduanya (CHECK, kolom generated STORED, trigger); tidak memakai tipe JSON.
4. Data asli di browser pemilik belum diekspor/dimigrasi (sesuai aturan: tidak dieksekusi tanpa persetujuan). Uji migrasi memakai data uji yang dibangkitkan dari kode aplikasi.
5. Ditemukan 20 hasil kuis data bawaan dengan waktu selesai < mulai (lihat DATABASE-DESIGN.md §8) — ditangani migrasi, frontend tidak diubah.
