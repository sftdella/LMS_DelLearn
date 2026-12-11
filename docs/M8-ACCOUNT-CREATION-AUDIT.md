# M8 Tahap 6f — Audit Mekanisme Pembuatan 90 Akun

> **Pembaruan (11 Desember 2026, implementasi Tahap 6f):** pemilik sudah memutuskan pola akun dan meminta wajib ganti password + batas percobaan login. Fitur itu sudah dibuat dan diuji, begitu juga script massal. Lihat **§9–§16** di akhir dokumen. **Akun di database utama BELUM dibuat**; menunggu persetujuan pemilik. §1–§8 di bawah adalah hasil audit sebelum keputusan itu dan dibiarkan apa adanya.

**Tanggal:** 11 Desember 2026
**Status (audit awal):** AUDIT & RENCANA SAJA. **Belum ada akun yang dibuat.** Tidak ada INSERT, UPDATE, atau DELETE. `buat_akun.php` tidak dijalankan sama sekali, termasuk `--dry-run`-nya (lihat §1, temuan S-4). Snapshot `dellearn_db` sebelum dan sesudah audit identik, dan sama dengan kondisi akhir migrasi Tahap 6e.

Laporan ini tidak memuat email lengkap, password, hash, atau isi `.env`.

---

## 1. Kondisi script pembuatan akun

**File yang diperiksa:**

- `database/seeds/buat_akun.php`
- `database/schema.sql` (tabel `users`, `peserta`, `pengajar`)
- `backend/src/Controllers/AuthController.php`
- `backend/src/Services/AuthService.php`
- `backend/src/Repositories/UserRepository.php`
- `backend/src/routes.php`
- `backend/src/Core/Masukan.php`

**Cara kerja aktual `buat_akun.php`:**

| Aspek | Kondisi di kode |
| --- | --- |
| Cara menjalankan | Hanya dari command line (selain CLI → 403). Contoh: `php database\seeds\buat_akun.php --role=peserta --email=… --nama="…" --peserta-id=N` |
| Parameter | `--role` (admin/pengajar/peserta), `--email`, `--nama` wajib. `--username` opsional. `--pengajar-id` wajib untuk pengajar, `--peserta-id` wajib untuk peserta. `--dry-run` opsional |
| Penentuan role | Dari `--role`. Admin tidak terhubung ke profil apa pun |
| Hubungan ke profil | Dalam satu transaksi: INSERT `users`, lalu `UPDATE peserta/pengajar SET user_id = … WHERE id = … AND user_id IS NULL AND deleted_at IS NULL`. Bila tidak tepat 1 baris berubah (profil tidak ada, sudah punya akun, atau dihapus), akun dibatalkan |
| Validasi email | `FILTER_VALIDATE_EMAIL`, huruf kecil, maks. 191 karakter |
| Validasi username | `^[a-z0-9._-]{3,50}$` (sama dengan aturan login); boleh kosong |
| Validasi nama | Spasi dirapikan, 3–100 karakter, aturan nama orang yang sama dengan API (`Masukan::namaOrangSah`) |
| Validasi password | Min. 8 karakter, maks. 72 byte (batas bcrypt). Tanpa aturan kerumitan |
| Hashing | `password_hash(…, PASSWORD_DEFAULT)` = bcrypt (cost 10 di PHP 8.1), lalu dicek ulang dengan `password_verify`. Login memperbarui hash otomatis bila standar PHP berubah |
| Plaintext tersimpan? | Tidak. Hanya hash yang disimpan; password tidak ditulis ke file atau log oleh script |
| Password di terminal? | **Ya, saat diketik.** Bila `DELLEARN_PASSWORD` tidak diisi, password dibaca dengan `fgets(STDIN)`. Ketikan **tidak disembunyikan** (lihat S-1) |
| Akun / email / username ganda | Ditolak oleh UNIQUE `users.email` dan `users.username` → pesan "Email atau username sudah dipakai akun lain", transaksi di-rollback |
| Profil sudah punya akun | Ditolak (syarat `user_id IS NULL`) + UNIQUE `uq_peserta_user` / `uq_pengajar_user` |
| Gagal di tengah proses | Satu akun = satu transaksi. Galat apa pun → akun itu dibatalkan seluruhnya, tidak ada akun setengah jadi |
| Banyak akun sekaligus | **Tidak didukung.** Satu eksekusi = satu akun → 90 akun = 90 kali menjalankan script |

**Temuan pada script (untuk kebutuhan 90 akun):**

| No. | Temuan | Dampak |
| --- | --- | --- |
| S-1 | Input password tidak tersembunyi (`fgets`). PHP di Windows tidak menyediakan input tersembunyi bawaan | Password terlihat di layar saat diketik. Cara lain, `DELLEARN_PASSWORD`, bisa tersimpan di riwayat shell bila diketik di baris perintah |
| S-2 | Tidak ada mode massal | 90 eksekusi manual: rawan salah ketik ID/email dan lama |
| S-3 | Email & nama akun diambil dari parameter, **tidak dicocokkan** dengan email/nama profil yang dihubungkan | Akun bisa terhubung ke peserta yang salah tanpa terdeteksi |
| S-4 | `--dry-run` sebenarnya menjalankan INSERT + UPDATE lalu ROLLBACK | Bukan baca-saja: AUTO_INCREMENT `users` naik dan baris sempat dikunci. Karena itu tidak dijalankan pada audit ini |
| S-5 | `UPDATE … SET user_id` tidak mempertahankan `updated_at` (kolom `ON UPDATE CURRENT_TIMESTAMP`) | `updated_at` 89 baris peserta/pengajar hasil migrasi berubah ke waktu pembuatan akun (isi data lain tetap) |
| S-6 | Keluaran mencetak email lengkap | Bukan rahasia besar, tetapi masuk riwayat terminal |
| S-7 | Bila `password_verify` gagal, commit sudah terjadi (kode keluar 1) | Teoretis saja (hash baru selalu cocok), tetapi urutannya sebaiknya diperbaiki: verifikasi sebelum commit |

**Kesimpulan:** script **aman secara dasar** (hash bcrypt, transaksi, tolak duplikat, profil tidak tertimpa). Namun script **belum siap** untuk membuat 90 akun dengan aman karena S-1, S-2, dan S-3.

## 2. Hasil audit 90 data pengguna

Pemeriksaan memakai sesi READ ONLY (root, `SET SESSION TRANSACTION READ ONLY`).

| Kelompok | Jumlah | ID | Status | Lolos aturan `buat_akun` | Bermasalah |
| --- | ---: | --- | --- | ---: | ---: |
| Peserta | **85** | 1–85 | 85 Aktif | 85 | 0 |
| Pengajar | **4** | 1–4 | 4 Aktif | 4 | 0 |
| Admin | **1 diperlukan** | — (tidak ada tabel profil admin) | — | — | identitas belum ada (§8) |

Diperiksa untuk setiap peserta dan pengajar: belum dihapus, belum punya akun (`user_id` kosong), email valid, huruf kecil, ≤ 191 karakter, nama 3–100 karakter dan lolos aturan nama, tanpa spasi ganda. Semua lolos.

Kondisi lain:

- Akun yang sudah ada: **0** (`users` kosong; `peserta.user_id` dan `pengajar.user_id` semuanya kosong).
- Setiap peserta punya tepat 1 kelas aktif. 5 kelas diampu pengajar yang belum punya akun (wajar, sebelum akun dibuat).
- AUTO_INCREMENT `users` = 1.354 (naik karena uji regresi sebelumnya), sehingga ID akun baru akan dimulai dari 1.354. Hal ini kosmetik: relasi memakai ID, bukan urutan. Mengubahnya butuh `ALTER TABLE`, yang tidak diusulkan.

**Struktur relasi:**

- `users` (id, username NULL UNIQUE, email UNIQUE, password_hash, role, nama, status Aktif/Nonaktif, login_terakhir, deleted_at).
- `peserta.user_id` → `users.id` dan `pengajar.user_id` → `users.id`, keduanya UNIQUE (satu profil = satu akun), `ON DELETE RESTRICT`.
- Admin tidak punya tabel profil.
- FK lain ke `users`: `berkas.diunggah_oleh`, `evaluasi/modul/soal/tugas.dibuat_oleh`, `penilaian_tugas.dinilai_oleh`. Semuanya kosong pada data migrasi dan tidak berubah oleh pembuatan akun.
- Login membaca profil lewat `user_id`. Akun peserta/pengajar tanpa profil terhubung akan ditolak sesinya, sedangkan akun dengan profil "Tidak Aktif" tidak bisa login (keputusan T-9).

## 3. Hasil pemeriksaan duplikasi

| Pemeriksaan | Duplikat |
| --- | ---: |
| Email di antara peserta | 0 |
| Email di antara pengajar | 0 |
| Email lintas peserta & pengajar (penting: `users.email` unik untuk semua role) | 0 |
| Email profil yang sudah dipakai di `users` | 0 |
| NIS peserta | 0 |
| Kode pengajar | 0 |
| Nama peserta sama / nama lintas role sama | 0 / 0 |
| NIS yang sama dengan kode pengajar (bila dipakai sebagai username) | 0 |

**Domain email:** 85 peserta memakai `@email.com` dan 4 pengajar memakai `@dellearn.id`. Keduanya berasal dari data contoh aplikasi, bukan alamat yang terbukti milik pengguna. `email.com` adalah domain publik milik pihak lain. Akibatnya:

- email tetap bisa dipakai sebagai **identitas login** (hanya dicocokkan, tidak ada surat yang dikirim);
- email **tidak boleh** dipakai untuk mengirim password, karena surat bisa jatuh ke orang lain.

**Calon username yang sudah ada di data (tidak dikarang):**

- NIS peserta: 85/85 lolos pola username (8 digit).
- Kode pengajar (mis. `pgj-001` dalam huruf kecil): 4/4 lolos.
- Username juga boleh dikosongkan; login tetap bisa memakai email.

## 4. Mekanisme password yang tersedia

| Mekanisme | Tersedia? | Catatan |
| --- | --- | --- |
| Input password tersembunyi | **Tidak** | `buat_akun.php` membaca dengan `fgets` (ketikan terlihat). Di Windows, PHP tidak punya cara bawaan untuk menyembunyikan ketikan |
| Password lewat environment `DELLEARN_PASSWORD` | Ya | Satu nilai per eksekusi. Berisiko masuk riwayat shell bila diketik langsung di baris perintah |
| Password acak per akun | **Tidak** (belum ada pembangkit) | PHP punya `random_bytes()` / `random_int()` (kriptografis) bila dibuatkan |
| Distribusi password ke pemilik akun | **Tidak ada** | Tidak ada fitur kirim email, SMS, atau halaman unduh kredensial. Email data pun bukan kotak surat nyata (§3) |
| Ganti password oleh pengguna | **Tidak ada** | Tidak ada endpoint atau halaman ganti password (rute auth hanya `csrf`, `login`, `logout`, `me`) |
| Wajib ganti password saat login pertama | **Tidak ada** | Tidak ada kolom penanda di `users`; membuatnya = perubahan skema + endpoint + halaman frontend |
| Reset password oleh Admin | **Tidak ada** | Hanya lewat CLI/database |
| Batas percobaan login (T-1) | **Tidak ada** | Tercatat sejak M2 sebagai "wajib sebelum produksi". Risikonya naik setelah 90 akun aktif |

Konsekuensinya: password yang dibagikan saat ini **tidak bisa diganti sendiri** oleh pengguna. Password awal akan menjadi password tetap sampai ada fitur ganti password atau Admin menggantinya lewat CLI.

## 5. Kendala yang ditemukan

1. **Tidak ada mode massal** (S-2) dan **input password tidak tersembunyi** (S-1).
2. **Email & nama akun tidak dicocokkan dengan profil** (S-3) → risiko akun terhubung ke orang yang salah bila dibuat manual.
3. **`--dry-run` tidak baca-saja** (S-4).
4. **`updated_at` data migrasi ikut berubah** saat menghubungkan akun (S-5).
5. **Tidak ada jalur distribusi password yang aman** di aplikasi, dan email data bukan alamat nyata.
6. **Tidak ada ganti password / wajib ganti saat login pertama / batas percobaan login** — password awal harus kuat dan unik karena akan bertahan lama.
7. **Identitas Admin belum ada** di data mana pun (tidak boleh dikarang).

## 6. Rekomendasi mekanisme pembuatan akun

**Rekomendasi utama:** password acak, kuat, dan unik per akun, dibuat oleh script massal baru. Password hanya ditulis sekali ke satu file kredensial di lokasi yang Anda tentukan **di luar folder proyek**, lalu Anda bagikan langsung (tatap muka atau kertas) dan hapus filenya.

**Script baru yang diusulkan:** `database/seeds/buat_akun_massal.php`. Ini **file baru**: tanpa perubahan skema, API, autentikasi, atau frontend. `buat_akun.php` tetap ada untuk akun satuan.

- **Sumber identitas:**
  - email & nama peserta/pengajar **diambil langsung dari tabel profil**, sehingga tidak ada pengetikan ulang dan tidak ada akun yang salah sambung;
  - identitas Admin berasal dari Anda;
  - username sesuai keputusan Anda (§8).
- **Password:**
  - 16 karakter acak dari `random_int` (huruf besar/kecil + angka, tanpa karakter mirip seperti `0/O`, `1/l/I`), ±90 bit;
  - 90 password dijamin berbeda;
  - hanya hash bcrypt yang masuk database;
  - setiap hash diverifikasi (`password_verify`) **sebelum** commit.
- **Keluaran password:** tidak pernah dicetak ke terminal atau log. Ditulis sekali ke file kredensial (kolom: role, ID profil, nama, identitas login, password) di path yang Anda tentukan; script menolak bila path berada di dalam folder proyek. Terminal hanya menampilkan jumlah dan ID.
- **Keamanan proses:**
  - mode periksa yang benar-benar baca-saja (sesi READ ONLY);
  - eksekusi dalam **satu transaksi untuk 90 akun** (semua atau tidak sama sekali), dengan kunci `GET_LOCK` seperti importer;
  - kunci `EKSEKUSI_DIIZINKAN = false` sampai Anda menyetujui;
  - menolak bila `users` tidak kosong atau ada profil yang sudah punya akun, sehingga pembuatan ganda tercegah;
  - `UPDATE … SET user_id = …, updated_at = updated_at` agar data migrasi tidak berubah sama sekali.
- **Pengujian sebelum dipakai:** di database sementara hasil pulih backup, lalu dihapus. Setelah itu baru mode periksa di `dellearn_db`.

**Alternatif bila Anda tidak ingin file kredensial:** Anda menentukan password sendiri per akun, mengetiknya lewat `buat_akun.php` 90 kali. Kekurangannya: ketikan terlihat (S-1), lama, dan risiko S-3. Tidak direkomendasikan.

**Disarankan sebagai tahap terpisah (perlu persetujuan karena mengubah autentikasi):**

1. **Ganti password sendiri** (endpoint + halaman) dan **wajib ganti saat login pertama** (kolom baru di `users` = perubahan skema).
2. **Batas percobaan login (T-1).**

Keduanya membuat password awal cukup bersifat sementara. Tanpa itu, password awal permanen.

## 7. Urutan eksekusi yang disarankan

1. **Keputusan Anda** (§8).
2. Buat `buat_akun_massal.php` + uji di database sementara (pulih dari backup) → hapus database sementara.
3. Backup `dellearn_db` + uji pulih (cara Tahap 6e).
4. Mode periksa (baca-saja) di `dellearn_db`: 90 calon akun, 0 bentrok.
5. Buka kunci → eksekusi **satu kali**, satu transaksi: 1 Admin, 4 Pengajar, 85 Peserta → kunci kembali.
6. **Verifikasi (baca-saja):**
   - `users` = 90 (1/4/85);
   - setiap peserta & pengajar tepat 1 akun dengan email dan nama sama dengan profilnya;
   - 0 akun tanpa profil (kecuali admin);
   - semua hash bcrypt;
   - snapshot data migrasi identik di luar kolom `user_id`;
   - jumlah baris file kredensial = 90.
7. **Uji login** beberapa akun lewat API. Login mengisi `login_terakhir`, jadi ini perlu persetujuan Anda.
8. Distribusi kredensial oleh Anda, lalu file kredensial dihapus.
9. Dokumentasi `docs/M8-ACCOUNT-CREATION.md`.

## 8. Yang membutuhkan keputusan atau informasi dari Anda

1. **Identitas Admin:**
   - **email** (wajib, unik, belum dipakai peserta/pengajar);
   - **nama tampilan** (3–100 karakter, huruf/spasi/titik/apostrof/tanda hubung);
   - **username** (opsional, 3–50 karakter: huruf kecil, angka, `.`, `_`, `-`).

   Saya tidak akan mengarang identitas ini.
2. **Mekanisme password:** setuju password acak unik + file kredensial di luar proyek (rekomendasi)? Bila ya, **di mana lokasi file kredensial** disimpan?
3. **Username peserta & pengajar:** pakai NIS (peserta) dan kode pengajar huruf kecil, atau dikosongkan (login dengan email saja)?
4. **Email `@email.com`/`@dellearn.id`:** tetap dipakai sebagai identitas login apa adanya? Mengubahnya berarti mengubah data hasil migrasi (perlu keputusan & tahap tersendiri).
5. **Script massal baru** `buat_akun_massal.php`: disetujui untuk dibuat?
6. **Fitur ganti password / wajib ganti saat login pertama / batas percobaan login (T-1):** dibuat sebelum atau sesudah pembuatan akun, atau ditunda?
7. **Uji login sesudah pembuatan akun** (mengisi `login_terakhir`): diizinkan?

---

# Implementasi Tahap 6f — wajib ganti password, batas login (T-1), script 90 akun

**Status:** implementasi dan pengujian **selesai di database sementara**. Akun di `dellearn_db` **belum dibuat** (`users` = 0, tidak ada profil yang terhubung). Pembuatan akun di database utama menunggu persetujuan pemilik (§16).

Bagian ini tidak memuat email per orang, password, hash, atau isi `.env`.

## 9. Keputusan pemilik yang diterapkan

| Hal | Keputusan |
| --- | --- |
| Jumlah | 90 akun: 1 Admin, 4 Pengajar, 85 Peserta |
| Email | `namapengguna@dellearn.id`. `namapengguna` = nama profil, huruf kecil, tanpa spasi dan tanpa karakter selain `a–z`/`0–9`. Nama asli di tabel profil tidak diubah |
| Password awal | Diberikan langsung kepada masing-masing pengguna (tidak dicatat di dokumentasi). Wajib diganti saat login pertama |
| Username | Peserta = NIS, Pengajar = kode pengajar (huruf kecil), Admin = `admin` |
| Admin | `admin@dellearn.id`, username `admin`. Satu Admin saja, tidak ada Admin tambahan |
| Bentrok | Tidak dibuat otomatis; dilaporkan dulu |

**Penerapan atas data `dellearn_db` saat ini** (dicek baca-saja dan di salinannya):

- 90 email pola unik, 90 username unik, 0 bentrok dengan akun yang ada;
- 0 nama beraksen/non-ASCII, dan semua password pola panjangnya 8–72 karakter;
- untuk 85/85 peserta dan 3/4 pengajar, email pola = email profil tanpa titik dan berganti domain.

**Catatan untuk dikonfirmasi:**

- **Pengajar #2.** Email profilnya berbeda pola (singkatan nama belakang). Email loginnya tetap mengikuti pola nama lengkap sesuai keputusan, sedangkan email profil tidak diubah. Ini bukan bentrok.
- **Email login ≠ email profil.** Email login (`…@dellearn.id`) berbeda dengan email profil (`…@email.com` / `…@dellearn.id`). Email profil tidak disentuh.

## 10. Perubahan file

| File | Perubahan |
| --- | --- |
| `database/perubahan/003_m8_wajib_ganti_password_login_percobaan.sql` | **Baru.** Kolom `users.wajib_ganti_password` + tabel `login_percobaan` |
| `database/perubahan/003_…_rollback.sql` | **Baru.** Membatalkan 003 (lihat peringatan di dalam file) |
| `database/schema.sql` | Disamakan dengan hasil 003 (instalasi baru) |
| `backend/src/Services/PembatasLogin.php` | **Baru.** Batas percobaan login gagal (T-1) |
| `backend/src/Services/AuthService.php` | Login memakai pembatas; `gantiPassword()` + aturan password baru; `publik()` berisi `wajibGantiPassword` |
| `backend/src/Middleware/AuthMiddleware.php` | Akun berpenanda hanya boleh `GET /auth/me`, `POST /auth/logout`, `POST /auth/ganti-password`; rute lain → 403 |
| `backend/src/Controllers/AuthController.php` | Login mengirim IP; endpoint baru `POST /auth/ganti-password` |
| `backend/src/Repositories/UserRepository.php` | Membaca `wajib_ganti_password`; `gantiPassword()` (hash baru + penanda 0, optimistic) |
| `backend/src/Core/Request.php` | `ip()` = `REMOTE_ADDR` saja (header `X-Forwarded-For` diabaikan) |
| `backend/src/routes.php`, `backend/src/Layanan.php` | Rute baru (wajib login + CSRF otomatis); pembatas disambungkan |
| `backend/config/database.php` | Nilai bawaan `LOGIN_BATAS_AKUN` 5, `LOGIN_BATAS_IP` 50, `LOGIN_JENDELA_MENIT` 15, `LOGIN_KUNCI_MENIT` 15 (boleh diubah lewat environment). `.env` tidak diubah |
| `pages/ganti-password.html` | **Baru.** Memakai kartu & kelas CSS halaman login (tanpa CSS baru) |
| `assets/js/script.js` | Penanda di `penggunaAktif`; pengalihan ke ganti password (login, penjaga halaman); `initGantiPasswordPage` |
| `assets/js/api.js` | 403 `errors.wajibGantiPassword` diteruskan ke penangan halaman (`saatWajibGantiPassword`) |
| `database/seeds/buat_akun.php` | Akun baru `wajib_ganti_password = 1`; menghubungkan profil memakai `updated_at = updated_at` |
| `database/seeds/buat_akun_massal.php` | **Baru.** Script 90 akun (§13) |
| `database/tests/uji_database.php` | 27 → 28 tabel (`login_percobaan`) |
| `backend/tests/uji_auth.php` | Cek "respons tanpa password" sebelumnya memakai `/password/i` sehingga nama field `wajibGantiPassword` ikut tertangkap; sekarang mencari kunci `"password"`/`"password_hash"`, hash, dan nilai password |
| `backend/tests/uji_keamanan.php` | Uji waktu respons (±93 login gagal) menjalankan server ujinya dengan batas login dilonggarkan, agar yang diukur tetap jalur password salah vs email tidak terdaftar |

## 11. Perubahan skema (003)

```sql
ALTER TABLE users ADD COLUMN wajib_ganti_password TINYINT(1) NOT NULL DEFAULT 0 AFTER status;
CREATE TABLE login_percobaan (jenis ENUM('akun','identitas','ip'), kunci CHAR(64) /* SHA-256 */, gagal SMALLINT UNSIGNED,
  mulai_pada DATETIME, terkunci_sampai DATETIME NULL, updated_at …, PRIMARY KEY (jenis, kunci), KEY (updated_at));
```

- **Hanya menambah.** Akun yang sudah ada mendapat nilai bawaan 0, jadi password dan perilakunya tidak berubah. Tidak ada FK, trigger, view, atau data lama yang berubah.
- **Uji di database sementara** (pulih dari backup):
  - isi semua tabel lama identik;
  - rollback → identik dengan sebelum 003;
  - 003 diterapkan ulang → berhasil;
  - `schema.sql` (instalasi baru) → struktur identik dengan database hasil 003.
- **Diterapkan ke `dellearn_db`** pada 11 Desember 2026, setelah backup `dellearn_db-backup-sebelum-6f-20261211.sql` (SHA-256 `A4FE2900ED5C33902035613F7A04616EB31CACB830A0159DE1D09D49DF0ACF76`, terverifikasi lewat uji pulih). Alasannya: kode 6f membaca kolom dan tabel ini, sehingga tanpa 003 login di database utama gagal.
- **Struktur sekarang:** 28 tabel, 2 view, 10 trigger, 56 FK, 114 index, 24 CHECK.
- **Rollback:** jalankan file `_rollback.sql` **setelah** kode dikembalikan ke versi sebelum 6f. Bila akun massal sudah dibuat, baca peringatan di file itu.

## 12. Mekanisme

### 12.1 Wajib ganti password

1. Akun baru dari `buat_akun.php` / `buat_akun_massal.php` dibuat dengan `wajib_ganti_password = 1`.
2. **Login.** Login berhasil seperti biasa: session baru dan CSRF baru. Respons `user.wajibGantiPassword = true`, lalu frontend membuka `pages/ganti-password.html`.
3. **Server memblokir.** Penjaganya ada di `AuthMiddleware`, jadi berlaku untuk semua rute login/role. Selain `GET /auth/me`, `POST /auth/logout`, dan `POST /auth/ganti-password`, semua API menjawab **403** dengan `errors.wajibGantiPassword`. Frontend juga mengalihkan setiap halaman ke ganti password, tetapi keamanannya tetap di server.
4. **`POST /auth/ganti-password`** menerima `{passwordLama, passwordBaru, konfirmasiPassword}` dan wajib CSRF. Aturan password baru:
   - 8–72 byte;
   - memuat huruf dan angka;
   - tanpa spasi di awal/akhir dan tanpa karakter kontrol;
   - berbeda dari password lama;
   - tidak memuat bagian lokal email atau username (≥ 4 karakter);
   - bukan password umum.
5. **Password lama salah** dihitung oleh pembatas login seperti login gagal.
6. **Berhasil:**
   - hash bcrypt baru disimpan dan penanda menjadi 0;
   - ID session dan token CSRF diganti, sehingga session lama tidak berlaku;
   - frontend membuka dashboard sesuai role.
7. Password tidak pernah disimpan atau dikirim balik dalam teks biasa.

### 12.2 Batas percobaan login (T-1)

- Setiap login gagal (401) dicatat pada dua penghitung:
  - **akun:** ID akun bila identitas terdaftar. Email dan username akun yang sama berbagi penghitung; identitas tidak terdaftar memakai penghitung "identitas" (huruf kecil + trim);
  - **IP:** `REMOTE_ADDR`.
- **Batas:**
  - per akun/identitas: **5 gagal dalam 15 menit → terkunci 15 menit**;
  - per IP: **50 gagal dalam 15 menit → terkunci 15 menit**. Batas IP sengaja longgar karena satu sekolah bisa memakai satu IP.
- **Selama terkunci:**
  - jawabannya **429** dengan header `Retry-After` dan pesan "Terlalu banyak percobaan masuk yang gagal. Coba lagi dalam N menit.";
  - status kunci diperiksa **sebelum** password diperiksa, jadi password benar pun ditolak sampai waktu tunggu habis.
- **Tidak membocorkan email.**
  - Akun terdaftar dan tidak terdaftar mendapat pesan 401 yang sama, batas yang sama, dan pesan 429 yang sama.
  - Jumlah dan jenis kueri juga sama, sehingga uji waktu respons tetap lulus.
- **Tidak bisa diakali.**
  - Variasi huruf besar/kecil dan spasi tidak membuat penghitung baru.
  - Berganti dari email ke username tidak membuat penghitung baru.
  - Header `X-Forwarded-For` / `X-Real-IP` diabaikan.
- **Pengguna yang berhasil login tidak tetap diblokir.**
  - Login berhasil menghapus penghitung akunnya.
  - Penghitung IP tidak dihapus (agar penyerang yang punya satu akun sah tidak bisa mengosongkannya), tetapi kedaluwarsa sendiri.
- **Penyimpanan.** Hanya SHA-256 (tanpa email, username, IP, atau password). Baris yang tidak dipakai lebih dari 1 hari dibersihkan sesekali (peluang 1/50 pada setiap login gagal). Tabel ini boleh dikosongkan kapan saja.
- **Risiko yang diterima:**
  - orang lain bisa sengaja mengunci sebuah akun selama 15 menit dengan 5 tebakan salah;
  - satu IP bersama bisa terkunci bila ada 50 kegagalan dalam 15 menit.

  Keduanya pulih sendiri. Batas dapat diubah lewat environment tanpa mengubah kode.

## 13. Script `database/seeds/buat_akun_massal.php`

| Mode | Perintah | Sifat |
| --- | --- | --- |
| PERIKSA (bawaan) | `php database\seeds\buat_akun_massal.php` | Baca-saja. Rencana 90 akun, bentrok, keadaan (KOSONG/LENGKAP/SEBAGIAN) |
| EXECUTE | `… --execute` (opsional `--admin-nama="Administrator DelLearn"` sebagai konfirmasi; nama lain ditolak) | Satu transaksi untuk 90 akun |
| VERIFIKASI | `… --verifikasi` | Baca-saja. 90 akun terhubung benar, jumlah yang masih wajib ganti / masih memakai password awal |

**Pengaman:**

- **Database utama dikunci.** `EKSEKUSI_DB_UTAMA_DIIZINKAN = false`, sehingga `--execute` ke `dellearn_db` ditolak **sebelum** koneksi database dibuka. Sejak validasi akhir (§17) pemeriksaannya tidak peka huruf besar/kecil dan diulang dengan `SELECT DATABASE()` setelah koneksi.
- **Hal yang membatalkan eksekusi** (dilaporkan dengan ID, tidak ada akun yang dibuat):
  - bentrok email/username, baik di dalam rencana maupun dengan akun yang ada;
  - nama non-ASCII (tidak ditebak transliterasinya);
  - password pola di luar 8–72 karakter;
  - jumlah profil ≠ 85/4;
  - keadaan sebagian.
- **Pemeriksaan sebelum COMMIT:**
  - 90 akun;
  - email, username, nama, dan role sesuai;
  - status Aktif dan `wajib_ganti_password = 1`;
  - hash bcrypt cocok;
  - setiap profil terhubung ke ID yang benar;
  - **isi profil peserta/pengajar, termasuk `updated_at`, identik**. Profil dihubungkan dengan `updated_at = updated_at`.

  Bila ada yang tidak sesuai, seluruh transaksi di-ROLLBACK.
- **Dijalankan ulang.** Bila sudah LENGKAP, tidak ada yang dibuat (exit 0); keadaan sebagian ditolak.
- **Kerahasiaan.**
  - Password dan email tidak pernah dicetak, termasuk pesan galat PDO yang bisa memuat nilai baris.
  - Tidak ada file kredensial: password mengikuti pola yang sudah Anda ketahui, jadi file seperti itu tidak diperlukan.
- `GET_LOCK` mencegah dua proses berjalan bersamaan.
- **Nama tampilan Admin** ditetapkan pemilik: `ADMIN_NAMA = 'Administrator DelLearn'` (§17). `--admin-nama` kini hanya konfirmasi; nilai yang berbeda ditolak (exit 2).

## 14. Hasil pengujian (database sementara)

Database sementara `uji_6f_akun` dipulihkan dari backup sebelum 6f, lalu diberi 003. Script massal benar-benar membuat 90 akun di sana. Pengujian lain memakai `uji_6f_premig`, salinan sebelum migrasi. User aplikasi diberi hak DML sementara khusus database uji, lalu hak itu dicabut. Kedua database uji sudah dihapus. `.env` tidak diubah; database dipilih lewat environment `DB_NAME`.

| Uji | Hasil | Isi |
| --- | --- | --- |
| Script massal | **35/35** | PERIKSA baca-saja. Penolakan database utama, tanpa `--admin-nama`, dan argumen salah. Bentrok nama kembar, email sudah dipakai, nama beraksen, password pola < 8 → dibatalkan. Gagal di akun ke-60 → ROLLBACK total. EXECUTE: 90 akun (1/4/85), semua wajib ganti, bcrypt, terhubung benar, `seftiadella@dellearn.id` untuk "Seftia Della", **profil identik termasuk `updated_at`**. Jalan ulang tanpa efek (AUTO_INCREMENT tetap). Keadaan sebagian ditolak. 0 email/password/hash di keluaran. 0 password di file proyek |
| Ganti password + batas login (HTTP) | **62/62** | Login pertama → `wajibGantiPassword`. 8 GET + POST fitur → 403 untuk peserta, Admin (`admin`/username), dan pengajar (kode). 12 aturan validasi. Berhasil → penanda 0, hash baru, session & CSRF baru, session lama ditolak, password lama ditolak. Akun lama (penanda 0) tidak terdampak. Batas: normal, 3/5 gagal → 429 + Retry-After (password benar pun ditolak), variasi huruf/spasi/username tetap terkunci, identitas tidak terdaftar berperilaku sama, akun lain tidak terdampak, login berhasil mengosongkan penghitung, password lama salah di ganti password ikut dihitung, pulih setelah masa tunggu (±62 dtk), batas IP, `X-Forwarded-For` palsu tidak berpengaruh, tabel hanya berisi SHA-256 |
| Frontend (Chrome headless) | **23/23** | Login pertama → halaman ganti password. Dashboard/halaman lain/login dialihkan. Pesan per kolom (klien & server). Lihat password. Berhasil → dashboard. Login ulang langsung ke dashboard. Pengajar (kode) → ganti password → Keluar. Pesan 429 di halaman login. 0 galat JavaScript |
| Struktur | lulus | 003 menambah saja; rollback identik; `schema.sql` = hasil 003 |

## 15. Regresi

**Database utama** (`dellearn_db` setelah 003; data migrasi; lewat Apache). Penghitung `login_percobaan` dikosongkan sebelum setiap suite karena semua suite login dari 127.0.0.1.

| Suite | Hasil |
| --- | --- |
| uji_database 65, cek_koneksi (28 tabel / 2 view), uji_api 39, uji_auth 65, uji_keamanan 73, uji_master 158, uji_materi 104, uji_evaluasi 162, uji_tugas 83 | **semua lulus** |
| uji_laporan | 78/79 |
| m8t2 54, m8t4 95, m8t5 109, cek_lokal 7, uji_validasi_fe 36, uji_sumber 28 | **semua lulus** |
| m8t3 | 79/87 |
| uji_validasi | 80/82 |

**11 kegagalan berasal dari asumsi uji "database kosong", bukan dari 6f.** Uji-uji itu ditulis sebelum migrasi dan menganggap tidak ada kelas, pengajar, atau TO lain:

- uji_laporan: TO PTS kelas 1 hasil migrasi (23-10-2026, Terjadwal) menjadi "TO terdekat";
- m8t3: kelas dan pengajar hasil migrasi tampil, padahal uji mengharapkan "tanpa data bawaan";
- uji_validasi: nama "Andi Saputra" sudah dipakai pengajar hasil migrasi, sehingga ditolak sebagai nama ganda.

Buktinya: dengan **kode 6f yang sama** pada salinan **sebelum migrasi** (+ 003) hasilnya uji_laporan **79/79**, m8t3 **145/145**, uji_validasi **82/82**. Suite backend lain juga lulus semua. Satu-satunya pengecualian adalah pengecekan "nama database = dellearn_db", yang memang hanya berlaku di database utama.

Uji-uji tersebut perlu disesuaikan dengan data nyata di tahap tersendiri. Tidak diubah sekarang karena di luar lingkup 6f. **Sudah diperbaiki pada validasi akhir (§17.1).**

**Setelah regresi:**

- isi semua tabel `dellearn_db` identik dengan sebelum regresi; yang maju hanya AUTO_INCREMENT (sifat InnoDB; `users` 1.354 → 1.507);
- `users` = 0 dan 0 data uji tersisa;
- `login_percobaan` kosong;
- `updated_at` profil tetap (maks. 11-12-2026 15:24:14);
- 10 file `uploads/migrasi` utuh.

## 16. Kesiapan & yang menunggu keputusan

Script massal **siap**. Sudah diuji penuh pada salinan yang isinya sama dengan `dellearn_db`, dan hasil PERIKSA: 90 akun, 0 bentrok. Script **belum dijalankan pada `dellearn_db`**, termasuk mode PERIKSA.

**Perlu dari Anda sebelum eksekusi:**

1. **Persetujuan** membuat 90 akun di `dellearn_db`.
2. ~~Nama tampilan Admin~~ — sudah ditetapkan: "Administrator DelLearn" (§17).
3. **Konfirmasi pengajar #2:** email login mengikuti pola nama lengkap (§9, §17.4).

**Risiko pola password yang perlu Anda ketahui:**

- Password awal yang mengikuti pola dapat ditebak oleh siapa pun yang mengetahui polanya.
- Batas login tidak menahan tebakan yang langsung benar. Orang lain bisa login lebih dulu dan **mengganti password akun itu** sebelum pemiliknya, sehingga pemilik terkunci dari akunnya sendiri.

Saran:

- buat akun sedekat mungkin dengan waktu pembagian;
- minta semua pengguna langsung login dan mengganti password;
- pantau dengan `buat_akun_massal.php --verifikasi`: jumlah "masih_password_awal" harus turun ke 0.

Akun yang telanjur diambil alih saat ini hanya bisa dipulihkan Admin lewat CLI/database. Belum ada fitur reset password oleh Admin.

**Langkah eksekusi setelah disetujui:**

1. Backup `dellearn_db` + uji pulih.
2. PERIKSA di `dellearn_db`.
3. Ubah `EKSEKUSI_DB_UTAMA_DIIZINKAN` menjadi `true` → EXECUTE sekali → kembalikan ke `false`.
4. VERIFIKASI.
5. Bandingkan snapshot profil.
6. Uji login seperlunya (mengisi `login_terakhir`).

# Validasi akhir Tahap 6f — perbaikan regresi & preflight akun (11-12-2026)

## 17. Ringkasan

Tidak ada akun yang dibuat. Mode EXECUTE tidak dijalankan. Data migrasi tidak diubah. Mode PERIKSA (baca-saja) sudah dijalankan pada `dellearn_db`.

### 17.1 Perbaikan regresi (penyebab sebenarnya)

| Suite | Penyebab | Perbaikan |
| --- | --- | --- |
| `uji_laporan` (repo) | TO PTS hasil migrasi berstatus Terjadwal bertanggal 23-10-2026. Dashboard memilih TO terdekat yang belum Selesai, jadi TO migrasi itu yang terpilih, bukan TO uji | TO uji sendiri (`UJI TO PTS Laporan 2`) dimajukan ke 1 hari sebelum TO PTS belum-Selesai paling awal yang ada. Assertion tetap utuh: id TO uji, nama kelas uji, dan `lain` = jumlah − 1 |
| `uji_validasi` (scratchpad) | Nama uji "  Andi   Saputra  " sama dengan pengajar migrasi #1, sehingga ditolak sebagai nama ganda | Diganti nama UJI unik "  Andra   Ujisaputra  " dengan pola spasi ganda yang sama |
| `m8t3_*` (scratchpad) | Uji "tanpa data bawaan" dirumuskan sebagai "nama X tidak tampil". Data migrasi kebetulan bernama sama dengan data bawaan lama | Diperketat menjadi **"tampilan = isi database"**. Nama/ID kelas, pilihan pengajar & kelas, tabel dashboard, kartu TO (dihitung ulang dari DB), dan kartu modul (dihitung ulang dari DB) |
| `m8t3_peserta`/`m8t3_umum` | Tabel berhalaman 10 baris. Dengan 85 peserta, baris uji ada di halaman lain → `null.click()` menghentikan sisa suite (58 pemeriksaan tak berjalan) | Cari baris uji lewat kotak pencarian sebelum diklik. Saringan dikembalikan sebelum ekspor CSV |

Tidak ada assertion yang dihapus atau dilewati. Pemeriksaan kartu TO di m8t3 dipecah dua, sehingga m8t3 kini **146** pemeriksaan (sebelumnya 145).

### 17.2 Regresi lengkap pada `dellearn_db`

Semua suite dijalankan berurutan. Penghitung login dikosongkan di antara suite.

| Suite | Hasil |
| --- | --- |
| uji_database 65, cek_koneksi, uji_api 39, uji_auth 65, uji_keamanan 73, uji_master 158, uji_materi 104, uji_evaluasi 162, uji_tugas 83, uji_laporan 79 | **828/828** |
| m8t2 54, m8t3 146, m8t4 95, m8t5 109, cek_lokal 7, uji_validasi_fe 36 | **447/447** |
| uji_validasi 82, uji_sumber 28 | **110/110** |

### 17.3 Validasi fitur akun di `dellearn_db` (tanpa akun 90)

Fixture sementara dibuat lewat `m8t6f_final_data.php`: 12 akun `@uji.invalid` dengan penanda wajib ganti = 1, serta 9 profil peserta dan 1 profil pengajar UJI. Isi ujinya sama dengan uji 6f sebelumnya.

| Uji | Hasil |
| --- | --- |
| HTTP: wajib ganti password + batas login | **63/63** (62 + pemeriksaan pembersihan) |
| Browser: alur ganti password + pesan 429 | **25/25** (23 + fixture + pembersihan) |

Pembersihan hanya menghapus baris milik uji: 22 baris data uji, dan di `login_percobaan` hanya kunci akun/identitas uji serta IP 127.0.0.1.

Keadaan sesudahnya:

- `users` = 0, `login_percobaan` = 0, 0 file session tersisa;
- snapshot isi seluruh tabel identik dengan sebelum validasi; yang berubah hanya AUTO_INCREMENT;
- 10 file `uploads/migrasi` utuh.

### 17.4 Audit pemetaan 90 akun

- **0 kendala nama:** 0 nama non-ASCII, 0 nama dengan karakter selain huruf/spasi, 0 spasi ganda.
- **0 bentrokan:** 0 duplikat email setelah normalisasi, 0 pasangan beda 1 huruf, 0 bentrok username, 0 email login yang sama dengan email profil orang lain.
- **Username:** `admin`, `pgj-001`…`pgj-004`, dan NIS 8 digit (85). Semua memenuhi aturan ID Pengguna.
- **Password awal pola:** 8–19 karakter.
- **Email login berbeda dari email profil:** 85 peserta beda domain (`@email.com` → `@dellearn.id`), bagian lokal sama setelah titik dibuang. Satu-satunya yang bagian lokalnya berbeda adalah **pengajar #2 "Rina Wulandari"**: profil `rina.w@dellearn.id` → login `rinawulandari@dellearn.id`. Email profil tidak diubah.

### 17.5 Audit `buat_akun_massal.php`

Perubahan:

- `ADMIN_NAMA = 'Administrator DelLearn'`;
- pengaman database utama tidak peka huruf besar/kecil (MariaDB Windows) dan diulang setelah koneksi lewat `SELECT DATABASE()`.

Hasil uji:

- `--execute` dengan `DB_NAME` = `dellearn_db`, `DELLEARN_DB`, `DellEarn_Db`, ` dellearn_db ` → semuanya **ditolak (exit 3)**. Diuji dengan kredensial palsu, sehingga koneksi mustahil.
- PERIKSA: `Rencana: 90 akun (admin 1, pengajar 4, peserta 85) | users sekarang: 0 | profil sudah terhubung: 0 | keadaan: KOSONG`, email & username unik, CATATAN pengajar #2, **SIAP (belum ada yang ditulis)**.
- `--admin-nama` berbeda → exit 2.
- `users` dan `updated_at` profil sama sebelum dan sesudah.

### 17.6 Keamanan kredensial database

- **Hak akses:** `dellearn_app` (`localhost` & `127.0.0.1`) hanya punya SELECT/INSERT/UPDATE/DELETE pada `dellearn_db`. Tidak ada hak global, GRANT, FILE, atau DDL.
- **Akses HTTP:** `backend/.env`, backup SQL, `database/`, `backend/`, dan `.git` → 403. `backend/.env` dan `database/migrations/ekspor/` ada di `.gitignore`.
- **Hash yang terlihat:** hash `dellearn_app` sempat tampil di keluaran `SHOW GRANTS` sesi sebelumnya. Hash itu tersimpan di riwayat percakapan, jadi **disarankan rotasi password**.
- **Temuan lain, perlu keputusan:**
  - root MariaDB tanpa password;
  - MariaDB mendengarkan di semua antarmuka (`bind_address` NULL, port 3306);
  - `docs/*.md` dapat dibaca lewat HTTP (200), termasuk dokumen ini (saat itu masih memuat pola password awal; kini sudah dihapus dari dokumentasi).

## 18. Finalisasi keamanan, pemetaan akun, dan status TO PTS (11-12-2026)

Keputusan pemilik:

- email login Rina Wulandari `rinawulandari@dellearn.id`;
- lima TO PTS diperbarui sesuai kondisi;
- keamanan dasar untuk penggunaan lokal;
- pola password awal tetap.

**Belum ada akun yang dibuat**, dan mode EXECUTE tidak dijalankan.

Backup sebelum perubahan: `ekspor/dellearn_db-backup-sebelum-6f-final-20261211.sql`, SHA-256 `A0D28611…1DB1FA96`. Backup ini sudah diuji pulih: isi identik; definisi view hanya berbeda pada nama skema.

### 18.1 Email login Rina

`EMAIL_LOGIN_DISETUJUI['pengajar#2']` di `buat_akun_massal.php`:

- email login `rinawulandari@dellearn.id`, username `pgj-002`, email profil `rina.w@dellearn.id` (tidak diubah);
- bila data profil tidak lagi cocok dengan pemetaan ini, eksekusi dibatalkan;
- pengajar/peserta lain yang email profilnya tidak sesuai pola kini menjadi MASALAH, tidak sekadar catatan.

Hasil PERIKSA:

- 90 akun (1/4/85), users 0, keadaan KOSONG;
- duplikat email 0, duplikat username 0, bentrok 0;
- Admin "Administrator DelLearn" / `admin`;
- CATATAN pengajar #2 berbunyi "DISETUJUI pemilik";
- **SIAP (belum ada yang ditulis)**.

### 18.2 Lima TO PTS (23-10-2026)

Hasil pemeriksaan:

- tanggal 23-10-2026 (08.00 / 10.30) sudah lewat;
- cakupan Pertemuan 1–6, terakhir 10–14 Okt 2026;
- relasi kelas 1–5 benar;
- 0 percobaan (tidak ada riwayat pengerjaan);
- status yang dikenali aplikasi untuk TO: Draft / Terjadwal / **Selesai**. Selesai = pengerjaan ditutup, TO tetap terlihat.

Hanya kolom status yang diubah, dengan SQL dalam satu transaksi, tidak lewat API PUT. Alasannya, PUT memasang ulang soal bank untuk TO yang belum disusun.

| ID | TO | Sebelum | Sesudah |
| --- | --- | --- | --- |
| 1110 | TO PTS Matematika | Terjadwal | Selesai |
| 1111 | TO PTS Bahasa Inggris | Terjadwal | Selesai |
| 1112 | TO PTS IPA | Terjadwal | Selesai |
| 1113 | TO PTS IPS | Terjadwal | Selesai |
| 1114 | TO PTS Bahasa Indonesia | Terjadwal | Selesai |

Dampak:

- `updated_at` kelima TO menjadi 2026-12-11 19:08:38; `sumber` tetap `data_awal`.
- Sidik `v_rekap_nilai`, `percobaan`, `nilai`, dan TO PAS 1115–1119 (18-12-2026, Terjadwal) identik sebelum dan sesudah.
- Dashboard Admin (via Apache): TO mendatang hanya kartu PAS 1115 (+4 lainnya), tanpa kartu PTS.

### 18.3 Folder `docs/`

`docs/.htaccess` berisi `Require all denied`.

- `/docs/`, `/docs/PROGRESS.md`, `/docs/M8-ACCOUNT-CREATION-AUDIT.md`, `/DOCS/…`, dan `/docs/./…` → 403.
- Aplikasi tetap 200. Berkas tetap tersedia lokal.

### 18.4 Kredensial dan MariaDB

- **Rotasi `dellearn_app`.** Kedua host memakai password acak 32 karakter alfanumerik (`password_last_changed` 2026-12-11 19:09:57).
  - Dijalankan lewat skrip yang mengirim `ALTER USER` melalui stdin, lalu mengganti hanya baris `DB_PASS` di `.env`. Baris lain dan encoding tidak berubah.
  - Skrip menguji koneksi dan akan memulihkan otomatis bila gagal.
  - Tidak ada password, hash, atau isi `.env` yang dicetak.
  - Hasil: cek_koneksi BERHASIL (`dellearn_app@localhost`), `/health` 200.
- **root.** **Tidak diubah.** phpMyAdmin XAMPP masuk otomatis sebagai root tanpa password (`auth_type = config`). Server juga menampung 6 database proyek lain yang kemungkinan memakai root tanpa password. Mengganti password root akan memutus keduanya. Akun root hanya untuk host `localhost` / `127.0.0.1` / `::1`; tidak ada root jarak jauh atau user anonim.
- **bind-address.** Diaktifkan menjadi `bind-address="127.0.0.1"`, dari baris bawaan yang sebelumnya dikomentari.
  - Backup: `C:\xampp\mysql\bin\my.ini.bak-dellearn-20261211`.
  - MariaDB kini hanya mendengarkan di 127.0.0.1:3306.
  - Aplikasi, CLI root, dan phpMyAdmin tetap terhubung.
- **Insiden saat restart pertama, sudah dipulihkan.**
  - Penyebab: log Aria bawaan XAMPP rusak laten. `aria_log.00000001` bertanggal 2019, sehingga "last_log_page < checkpoint page" dan MariaDB tidak mau start, dengan maupun tanpa `bind-address`.
  - Pemulihan:
    1. Seluruh folder data disalin ke `C:\xampp\mysql\data-backup-dellearn-20261211-1915` (246 file).
    2. `aria_log_control` dan `aria_log.00000001` dipindahkan (tidak dihapus) ke `C:\xampp\mysql\aria-log-rusak-20261211`.
    3. MariaDB membuat log baru.
    4. `REPAIR TABLE` dijalankan untuk 5 tabel sistem Aria: `mysql.proc`, `db`, `proxies_priv`, `tables_priv`, dan `time_zone_transition` (kosong, `USE_FRM`).
  - Hasil: `mysqlcheck --all-databases` semua OK. Hak `dellearn_app` utuh. Isi `dellearn_db` identik (tabel InnoDB tidak terdampak).

### 18.5 Pengujian sesudah perubahan

**Akses HTTP:** `.env`, backup SQL, `database/`, `backend/`, `backend/storage/*`, `docs/`, dan `.git/` → 403. `index.html`, `login.html`, `ganti-password.html`, dan `/health` → 200.

| Suite | Hasil |
| --- | --- |
| Backend M1–M7: uji_database 65, cek_koneksi, uji_api 39, uji_auth 65, uji_keamanan 73, uji_master 158, uji_materi 104, uji_evaluasi 162, uji_tugas 83, uji_laporan 79 | **828/828** |
| M8: m8t2 54, m8t3 146, m8t4 95, m8t5 109, cek_lokal 7 | **411/411** |
| Validasi & sumber: uji_validasi_fe 36, uji_validasi 82, uji_sumber 28 | **146/146** |
| Akun (fixture `@uji.invalid`): HTTP 63, browser 25, TO mendatang 5 | **93/93** |

**Keadaan akhir:**

- users 0, `login_percobaan` 0, profil terhubung 0;
- email profil Rina tetap;
- `updated_at` profil tetap;
- 10 berkas migrasi utuh, 0 file session;
- snapshot: selain AUTO_INCREMENT, hanya `evaluasi` yang berubah (lima status TO di atas).

# Eksekusi pembuatan 90 akun (11-12-2026)

## 19. Hasil

**Dijalankan satu kali atas persetujuan ekspres pemilik, pada 11-12-2026 pukul 19.42.38–19.42.47 WIB, dengan hasil exit 0.**

Mekanisme:

- `EKSEKUSI_DB_UTAMA_DIIZINKAN` diubah menjadi `true` hanya selama satu perintah `--execute --admin-nama="Administrator DelLearn"`, lalu langsung dikembalikan ke `false`;
- semua akun dibuat dalam satu transaksi;
- tidak ada file daftar password yang dibuat.

### 19.1 Pemeriksaan sebelum eksekusi

- users 0; 85 peserta dan 4 pengajar; profil terhubung 0; `login_percobaan` 0.
- PERIKSA: 90 akun (1/4/85), duplikat email 0, duplikat username 0, bentrok 0.
- Pemetaan Rina "DISETUJUI pemilik"; Admin "Administrator DelLearn".
- Kode pengajar tersimpan huruf besar (`PGJ-002`), sedangkan username disimpan huruf kecil (`pgj-002`). Login tidak peka huruf besar/kecil karena identitas di-lowercase di `AuthController`, jadi `PGJ-002` tetap bisa dipakai (diuji).

### 19.2 Backup

- Nama: `database/migrations/ekspor/dellearn_db-backup-sebelum-pembuatan-90-akun-20261211.sql`
- Ukuran: 781.986 byte
- SHA-256: `913BD14D2D47EE718A2E13C8C7EEEF3A8412F1C0D64229FDD28D4C49D9F0B701`
- Uji pulih ke `uji_pulih_90`: seluruh isi tabel identik dengan database sebelum eksekusi. Definisi view hanya berbeda pada nama skema (2/2 sama setelah disamakan). Database sementara sudah dihapus.
- Backup sebelumnya tidak dihapus.

### 19.3 Verifikasi setelah eksekusi (baca-saja)

| Pemeriksaan | Hasil |
| --- | --- |
| Total akun | 90 |
| Admin / Pengajar / Peserta | 1 / 4 / 85 |
| Peserta terhubung | 85 |
| Pengajar terhubung | 4 |
| Wajib ganti password | 90 |
| Username duplikat / email duplikat | 0 / 0 |
| Hash bcrypt (`$2y$`) | 90 |
| Password awal pola cocok (diperiksa di memori) | 90 |
| Password teks biasa | 0 |
| Akun tanpa relasi profil (selain Admin) | 0 |

Pemeriksaan lain:

- Setiap akun peserta/pengajar sesuai profilnya: role, username (NIS / kode huruf kecil), email pola, dan nama sama dengan profil.
- Admin: `admin` / `admin@dellearn.id`, tidak terhubung ke profil.
- Rina: login `rinawulandari@dellearn.id` / `pgj-002`; email profil `rina.w@dellearn.id` tidak berubah.
- Seftia Della: `seftiadella@dellearn.id`.
- Mode `--verifikasi`: LENGKAP. PERIKSA ulang: "semua akun sudah dibuat sebelumnya; --execute tidak akan mengubah apa pun".
- Isi profil peserta & pengajar di luar `user_id` (termasuk email dan `updated_at`) identik dengan sebelum eksekusi.
- Snapshot sebelum → sesudah: hanya `users` (0 → 90) dan kolom tautan `user_id` di `peserta`/`pengajar` yang berubah. Tabel lain identik.

### 19.4 Pengujian login

**Akun sungguhan (Admin, Rina, Seftia Della), lewat Apache, password awal TIDAK diganti — 30/30.**

- Login dengan email dan dengan username → 200, role benar, `wajibGantiPassword` true. Untuk Rina juga diuji dengan kode huruf besar `PGJ-002`.
- `/auth/me` boleh; 5 API fitur utama → 403 wajib ganti.
- Ganti password tanpa CSRF → 403.
- Logout → 200, setelah itu `/auth/me` → 401.
- Password dan penanda wajib ganti tidak berubah.
- `login_terakhir` dan `updated_at` ketiga akun dikembalikan seperti semula.

**Alur ganti password dan rate limit (akun sementara `@uji.invalid`): HTTP 63/63, browser 25/25.**

### 19.5 Pemeriksaan frontend (Chrome headless, lewat Apache) — 32/32

- **Login:** form tampil tanpa akun bawaan.
- **Akun sungguhan:** login masuk ke Ganti Password (3 kolom, Simpan, Keluar). Membuka dashboard role dialihkan kembali ke Ganti Password. Keluar mengakhiri session.
- **Dashboard Admin** (akun uji Admin, data nyata):
  - jumlah kelas dan pengajar aktif = database;
  - TO mendatang = TO PAS Matematika (+4), tanpa TO PTS;
  - Data Peserta / Data Pengajar termuat.
- **Dashboard Pengajar dan Dashboard Peserta** (akun uji):
  - setelah ganti password masuk ke dashboard role, tanpa pesan gagal muat;
  - dashboard role lain dialihkan;
  - login ulang dengan password baru langsung ke dashboard.
- 0 galat JavaScript.

### 19.6 Regresi (dengan 90 akun ada)

| Kelompok | Hasil |
| --- | --- |
| Backend M1–M7 | 828/828 |
| M8 Tahap 2–5 + cek_lokal | 411/411 |
| Validasi frontend/backend + sumber | 146/146 |
| Akun & frontend tahap ini | 150/150 |

Semua penghapusan `users` di skrip uji dibatasi ke `@uji.invalid` (diperiksa sebelum dijalankan).

**Keadaan sesudah semua uji:**

- isi seluruh tabel identik dengan kondisi tepat setelah eksekusi;
- 90 akun, 0 pernah login, 0 akun uji;
- `login_percobaan` 0, 0 file session;
- TO PTS 1110–1114 Selesai; TO PAS 1115–1119 Terjadwal.

### 19.7 Masalah

Tidak ada kegagalan.

### 19.8 File yang berubah pada tahap ini

- `docs/M8-ACCOUNT-CREATION-AUDIT.md` (§19)
- `docs/PROGRESS.md`

`buat_akun_massal.php` hanya diubah sementara (konstanta) dan sudah dikembalikan; isinya identik dengan sebelum eksekusi.

Data: tabel `users` (+90) dan `peserta.user_id`/`pengajar.user_id`.
