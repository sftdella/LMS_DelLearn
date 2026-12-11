# M8 Tahap 6e — Pelaksanaan Migrasi Data Sungguhan

**Status: BERHASIL.** Data browser Chrome Profile 1 sudah masuk ke `dellearn_db`. Migrasi dijalankan **satu kali**. Importer sudah dikunci kembali (`EKSEKUSI_DIIZINKAN = false`). Akun pengguna **belum** dibuat (tahap berikutnya).

---

## 1. Waktu pelaksanaan

| Langkah | Waktu (WIB, 11 Desember 2026) |
| --- | --- |
| Pemeriksaan pra-eksekusi (drive, sumber, audit, dry-run, kondisi database) | ± 15.15–15.23 |
| Backup terakhir + uji pulih | 15.23 |
| Eksekusi `--execute` (satu kali) | **15.24:14 – 15.24:15**, kode keluar **0** |
| Kunci importer dikembalikan (`false`) | 15.24:15 (otomatis di blok `finally`, sesaat setelah proses selesai) |
| Verifikasi hasil | 15.25–15.35 |

Konstanta hanya diubah selama proses importer berjalan. File importer sesudahnya **byte-identik** dengan sebelum eksekusi. Keluaran lengkap tersimpan di `database/migrations/ekspor/migrasi-execute-6e-20261211.txt` (diabaikan Git; berisi data pribadi; SHA-256 `0879e9b7…adf9efc`).

## 2. File sumber

| Item | Nilai |
| --- | --- |
| File | `database/migrations/ekspor/dellearn-lengkap-profile1-20261211.json` (836.680 byte) |
| SHA-256 | `9d6c01573e0af3b2f49278e6b84b5580345b6af4c472adbf8056b903cb31c399` — **cocok persis** dengan yang disetujui (diperiksa sebelum eksekusi dan oleh importer sendiri) |
| Asal | Google Chrome, Profile 1, `http://127.0.0.1:5500`, diekspor 2026-12-11T04:02:30.968Z |
| Audit ulang sebelum eksekusi | 52/0 (sama dengan Tahap 6d): 12 koleksi sah, 0 ID ganda, semua relasi valid, 10/10 file tersedia, 20 normalisasi |
| Dry-run tepat sebelum eksekusi | Kode keluar 0, gerbang eksekusi LULUS, angka sama dengan 6d (laporan `ekspor/dry-run-profile1-6e-20261211.json`) |
| Sisa file migrasi sebelumnya | Tidak ada (folder `backend/storage/uploads/migrasi/` belum ada) |

## 3. Backup terakhir

| Item | Nilai |
| --- | --- |
| File | `database/migrations/ekspor/dellearn_db-backup-tepat-sebelum-6e-20261211.sql` (282.381 byte, diabaikan Git) |
| SHA-256 | `42476a2331b114f540a87194c1b38ba732ec0ae06c569b3678a500a0fafa0bad` |
| Dump | `mysqldump` sukses (kode 0), diakhiri "Dump completed on 2026-12-11 15:23:38" |
| Uji pulih | Dimuat ke `uji_pulih_dellearn_6e`. Tabel, kolom, baris, ID, isi, AUTO_INCREMENT, FK, index, trigger, dan CHECK **identik**. Teks view identik setelah nama skema disamakan. Database sementara dihapus |

Backup lama tetap ada: `dellearn_db-backup-sebelum-6c-20261211.sql` dan `dellearn_db-backup-sebelum-migrasi-6d-20261211.sql`.

## 4. Kondisi database sebelum migrasi

| Tabel | Jumlah |
| --- | ---: |
| users, peserta, pengajar, kelas, evaluasi, percobaan, pengumpulan_tugas, berkas, migrasi_peta_id | 0 |
| mata_pelajaran | 5 |
| soal | 600 (600/600 bank soal `data_awal`) |
| opsi_jawaban | 1.920 |

Snapshot `dellearn_db` identik dengan kondisi akhir Tahap 6d. Kunci impor bebas. Aplikasi tidak sedang dipakai: belum ada akun, tidak ada sesi aktif, tidak ada proses PHP lain. Akses terakhir ke `/dellearn` pukul 15.00, berasal dari uji Tahap 6d.

**Ruang penyimpanan (drive C:, tempat XAMPP, database, dan proyek):** total 454,53 GB, kosong 123,36 GB. Kebutuhan migrasi diperkirakan < 2 MB:

| Komponen | Ukuran |
| --- | --- |
| Backup baru | ± 0,3 MB |
| File disalin ke storage | 12.299 byte |
| Pertumbuhan data InnoDB | < 1 MB |
| Log & laporan | ± 0,03 MB |

## 5. Record dan baris yang dimigrasikan

- **2.044 record sumber**, semuanya dimigrasi (0 dilewati): kelas 5, peserta 85, pengajar 4, pertemuan 60, modul 25, tugas 25, kuis 26, TO 10, nilai 85, evaluasi 152, hasil 1.566, progres modul 1.
- **4.471 baris baru** — tiap tabel sama persis dengan dry-run:

| Tabel | Baris | Tabel | Baris |
| --- | ---: | --- | ---: |
| percobaan | 1.416 | aktivitas_opsi | 105 |
| evaluasi_soal | 1.100 | kelas_peserta | 85 |
| opsi_jawaban | 390 | nilai | 85 |
| aktivitas_item | 328 | peserta | 85 |
| evaluasi | 188 | pertemuan | 60 |
| pengumpulan_tugas | 150 | aktivitas_kategori | 45 |
| penilaian_tugas | 149 | migrasi_peta_id | 36 |
| soal | 120 | jawaban_peserta | 29 |
| modul | 25 | tugas | 25 |
| jawaban_aktivitas | 15 | berkas | 10 |
| tryout | 10 | kelas | 5 |
| modul_file | 5 | pengajar | 4 |
| progres_modul | 1 | users | **0** |

Isi `dellearn_db` sekarang 6.996 baris = 2.525 seed + 4.471 hasil migrasi.

## 6. Relasi

- **9.177 relasi** hasil migrasi, dihitung langsung dari 56 foreign key di database. Per FK sama dengan dry-run; total = 9.177.
- **0 rujukan yatim** di seluruh FK (termasuk seed).
- 0 konflik UNIQUE/PRIMARY KEY, 0 kegagalan CHECK, 0 ketidakcocokan tipe, dan 0 penolakan trigger. Database menegakkan semuanya saat INSERT, dan transaksi berhasil di-commit tanpa satu galat pun.
- Struktur database tidak berubah: 27 tabel, 2 view, 10 trigger, 56 FK, 112 index, 24 CHECK, 13 kolom `sumber`.

## 7. Normalisasi 20 catatan waktu

Tepat 20 percobaan yang disetujui kini memiliki `selesai = mulai`: #20, 35, 172, 187, 324, 339, 476, 491, 628, 643, 787, 923, 1046, 1061, 1198, 1213, 1350, 1365, 1502, 1517. Semuanya kuis, data awal, status Selesai. Rincian waktu per catatan ada di `docs/M8-MIGRATION-PREFLIGHT.md` §5 dan log eksekusi.

Diverifikasi terhadap file sumber untuk **seluruh 1.416 percobaan**:

- evaluasi, peserta, kelas, `percobaan_ke`, status, skor, benar/salah/kosong/total, dan `mulai` sama dengan sumber;
- `selesai` sama dengan sumber untuk 1.396 percobaan lain, jadi tidak ada normalisasi tambahan;
- tidak ada percobaan dengan `selesai < mulai`.

## 8. Penyalinan sepuluh file

10 baris `berkas` → 10 file di `backend/storage/uploads/migrasi/<2 huruf>/<sha256>.<ext>`, total 12.299 byte.

- 5 PDF contoh (`aset_bawaan`): isinya sama dengan `assets/pdf/`.
- 5 file dari localStorage (`migrasi_localstorage`).

Setiap file ada, ukurannya sama dengan `berkas.ukuran`, dan SHA-256 isinya sama dengan `berkas.sha256`. Folder berisi tepat 10 file.

Rujukan file: 5 `modul_file` (PDF modul) dan 5 `tugas.file_soal_id` (dokumentasi soal).

Akses lewat backend: `GET /berkas/{id}` tanpa login → 401; URL langsung ke file storage → 403. Unduhan dengan login **belum dapat diuji** karena belum ada akun (tahap berikutnya).

## 9. Kondisi database setelah migrasi

| Pemeriksaan | Hasil |
| --- | --- |
| Akun (`users`) | 0 — belum dibuat |
| Peserta / pengajar / kelas | 85 / 4 / 5 |
| Kelas–peserta | 85 baris Aktif, setiap peserta tepat 1 kelas aktif, 0 riwayat Keluar |
| Seed | mata pelajaran 5, bank soal 600 (`data_awal`, `updated_at` tidak tersentuh), opsi bank 1.920 |
| Penanda `sumber` | `data_awal` 2.132, `migrasi` 32, `manual` 0 — sama dengan dry-run per tabel |
| Struktur | Tidak berubah |
| Importer dijalankan lagi | Dry-run ditolak (kode 3, "database sudah berisi data"); `--execute` ditolak (kode 4) |

Penanda sumber per tabel:

| Tabel | data_awal | migrasi |
| --- | ---: | ---: |
| percobaan | 1.409 | 7 |
| evaluasi | 185 | 3 |
| pengumpulan_tugas | 149 | 1 |
| soal baru | 100 | 20 |
| peserta / nilai | 85 / 85 | 0 |
| pertemuan | 60 | 0 |
| modul / tugas | 25 / 25 | 0 |
| kelas / pengajar | 5 / 4 | 0 |
| progres_modul | 0 | 1 |

## 10. Pemeriksaan integritas

Pemeriksaan hanya membaca (sesi READ ONLY), tanpa membuat atau menghapus data. Regresi lama **tidak** dijalankan, karena suite tersebut membuat data uji dan sebagian mengasumsikan database kosong.

| Pemeriksaan | Hasil |
| --- | --- |
| Verifikasi hasil migrasi terhadap file sumber & dry-run | 36/0 (run pertama 35/1 — lihat §11) |
| Rekap nilai: `v_rekap_nilai` vs perhitungan aplikasi lama (`getNilaiEfektif` + `hitungNilaiAkhir` di `script.js`, dari backup browser) | **85/85 identik** |
| Peserta, pengajar, kelas (nama, email, NIS, status, kelas aktif, pengajar kelas); peserta #1 "Seftia Della" | Sama dengan ekspor |
| Pertemuan, modul, tugas, 152 evaluasi; 26 kuis + 10 TO lewat `migrasi_peta_id` (kelas, jenis, judul, jumlah soal); 10 `tryout` | Sama |
| 8 tipe aktivitas | Ada semua: challenge 25, drag_drop 18, matching 16, ordering 13, find_error 9, true_false 8, image_selection 6, sentence_builder 5 |
| Soal & opsi | Setiap soal baru punya opsi; pilihan ganda/BS tepat 1 kunci; 0 soal kelas yang menyalin soal bank |
| Pemakaian soal bank | 995 = 980 baris `evaluasi_soal` + 15 salinan soal di riwayat jawaban |
| Nilai dasar 85, pengumpulan 150, penilaian 149, progres modul 1 | Sama dengan sumber |
| Jawaban | 7 percobaan berjawaban rinci semuanya punya baris jawaban (29 `jawaban_peserta` + 15 `jawaban_aktivitas`) |
| PHP lint importer | Tanpa galat |
| HTTP (Apache, GET tanpa login) | `/health` → `{"status":"ok"}`. `/auth/me`, `/berkas/440`, `/peserta`, `/dashboard` → 401. File storage & `.env` → 403. Halaman `login`, `index`, `data-peserta`, `kerjakan` dan `script.js`/`api.js` → 200 |
| Chrome headless | Halaman login tampil ("Masuk — DelLearn", form & kolom password ada) |

**Ruang penyimpanan sesudah migrasi:**

| Komponen | Sebelum | Sesudah | Selisih |
| --- | ---: | ---: | ---: |
| Data `dellearn_db` | 4.271.044 | 4.647.876 | +376.832 byte |
| `backend/storage` | 64 | 12.463 | +12.399 byte (12.299 file migrasi + file sesi dari smoke test) |
| `database/migrations/ekspor/` | 3.240.385 | 3.546.458 | +306.073 byte (backup, laporan dry-run, log eksekusi) |

Ruang kosong drive C: tercatat 125,19 GB. Angka ini dipengaruhi aktivitas sistem lain, sehingga bukan ukuran pemakaian migrasi.

## 11. Error atau perbedaan

- **Migrasi:** tidak ada error. Kode keluar 0, gerbang eksekusi LULUS, transaksi di-commit, tidak ada rollback.
- **Uji verifikasi (bukan data):** pada run pertama, satu harapan uji keliru. Uji mengira 995 "dipakai ulang dari bank" semuanya ada di `evaluasi_soal`. Setelah ditelusuri, laporan importer menghitung semua pemakaian, termasuk 25 salinan soal di riwayat jawaban (15 ke soal bank, 10 dipakai ulang): 980 + 15 = 995, dan 1.100 + 25 = 1.125 = 995 + 10 + 120. Uji diperbaiki; hasil akhir 36/0.
- **Catatan perilaku importer:** importer berjalan dalam satu transaksi. Seandainya terjadi galat, MariaDB membatalkan seluruh impor dan file yang sempat ditulis dihapus (kontrak importer sejak Tahap 6). Ini bukan rollback manual. Pada pelaksanaan ini tidak terjadi.

## 12. Status akhir importer

- `const EKSEKUSI_DIIZINKAN = false;` — terkunci kembali, file importer identik dengan sebelum eksekusi, lint bersih.
- `--execute` ditolak (kode 4). Andaikan kunci dibuka lagi, importer tetap menolak (kode 3) karena database sudah berisi data.
- Tidak ada akun yang dibuat, tidak ada perubahan skema, frontend, konfigurasi XAMPP, atau `php.ini`. Data browser tidak disentuh.

**Langkah berikutnya (menunggu persetujuan pemilik):** pembuatan akun Admin, Pengajar, dan Peserta dengan password dari pemilik. Setelah itu: uji unduh berkas dengan login dan Tahap 7 (pengujian akhir).
