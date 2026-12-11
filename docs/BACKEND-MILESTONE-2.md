# BACKEND MILESTONE 2 — Fondasi API & Autentikasi

Dikerjakan 10 Desember 2026. Lanjutan dari Milestone 1 ([BACKEND-PLAN.md](BACKEND-PLAN.md), [DATABASE-DESIGN.md](DATABASE-DESIGN.md)).

**Ringkasnya:** backend sekarang punya pintu API tunggal, format respons JSON yang seragam, login/logout dengan session PHP, perlindungan CSRF, dan pemeriksaan akses per role (Admin, Pengajar, Peserta) yang dilakukan di server. Tabel database tidak diubah, dan frontend tidak diubah — halaman DelLearn masih memakai login lama (localStorage) sampai tahap integrasi.

---

## 1. Apa saja yang dibuat

| Bagian | Fungsi |
| --- | --- |
| Front controller `public/index.php` | Semua request API masuk lewat satu file: memuat daftar endpoint (`src/routes.php`), penanganan error terpusat |
| Router | Mencocokkan method + alamat → 404 bila alamat tidak ada, 405 bila method salah |
| Request / Response | Membaca body JSON dengan aman (batas 1 MB, format diperiksa) dan menulis respons JSON dengan format tetap + header keamanan |
| Session | Pengaturan session aman (HttpOnly, SameSite=Lax, strict mode, batas waktu tidak aktif) |
| Autentikasi | Login (`password_verify`), logout, identitas pengguna (`/auth/me`) |
| CSRF | Token acak per session, wajib untuk POST/PUT/PATCH/DELETE |
| Middleware | Wajib login, hanya role tertentu, dan cek token CSRF |
| Pemeriksaan akses | Aturan "boleh melihat kelas/peserta ini?" per role — dipakai ulang endpoint data mulai M3 |
| Pengujian | `uji_api.php` (43 uji), `uji_auth.php` (65 uji), `uji_keamanan.php` (73 uji) |
| Perlindungan folder | `.htaccess`: hanya `backend/public/` yang bisa dibuka lewat browser; `database/`, `.git/`, `.claude/`, dan semua dotfile ditutup |

## 2. Struktur folder backend

```text
backend/
├── .env                  kredensial lokal (TIDAK ikut Git)
├── .env.example          contoh konfigurasi tanpa password
├── .htaccess             TOLAK SEMUA isi backend/ (dibuka kembali hanya untuk public/)
├── config/
│   ├── .htaccess         tolak semua akses (lapisan tambahan)
│   └── database.php      koneksi PDO: db(), db_transaksi(), dellearn_config()
├── public/
│   ├── .htaccess         "Require all granted" + semua alamat → index.php
│   └── index.php         front controller (memuat src/routes.php, penanganan error)
├── src/
│   ├── bootstrap.php     autoload kelas, pengaturan error, zona waktu
│   ├── routes.php        DAFTAR SEMUA ENDPOINT (publik / login / role)
│   ├── Layanan.php       pembuat controller/service secara malas (DB hanya dibuka bila perlu)
│   ├── Core/             Router (perlindungan bawaan), Request, Response, Session, HttpException
│   ├── Controllers/      AuthController, AksesController, SistemController
│   ├── Services/         AuthService, CsrfService, AksesService
│   ├── Repositories/     UserRepository, AksesRepository   (semua SQL di sini)
│   └── Middleware/       AuthMiddleware, RoleMiddleware, CsrfMiddleware
├── storage/sessions/     file session login DelLearn (dibuat otomatis; TIDAK ikut Git)
└── tests/
    ├── _klien.php        alat bantu uji (klien HTTP + server uji + pembersih session uji)
    ├── cek_koneksi.php
    ├── uji_api.php
    ├── uji_auth.php
    └── uji_keamanan.php  akses file lewat Apache, timing login, idle timeout, GC session
```

Di root project juga ada `.htaccess` yang menolak semua path bersegmen titik (`.git/`, `.claude/`, `.env`, `.gitignore`, …) bila project disajikan Apache.

Pembagian tugas: **Controller** memeriksa input dan menyusun respons, **Service** berisi aturan (login, akses), **Repository** berisi query SQL (selalu prepared statement), dan **Middleware** menjaga pintu (login, role, CSRF) sebelum controller dijalankan. Logika login hanya ada di `AuthService`, tidak diulang di tempat lain.

## 3. Cara kerja API

1. Browser mengirim request ke `…/backend/public/<alamat>`. Apache (lewat `.htaccess`) atau server PHP meneruskannya ke `index.php`.
2. Router mencari endpoint yang cocok, menjalankan perlindungannya secara otomatis (CSRF untuk method pengubah data → wajib login → role), lalu controller.

**Pola deklarasi rute** (`src/routes.php`) — setiap rute WAJIB memilih salah satu; tidak ada cara mendaftarkan rute tanpa tingkat akses:

```php
$r->publik('GET', '/health', fn (Request $q) => ...);                    // terbuka (harus dipilih secara sadar)
$r->login('GET', '/auth/me', fn (Request $q) => ...);                    // wajib login
$r->role(['admin'], 'GET', '/sistem/status', fn (Request $q) => ...);    // wajib login + role (dicek di server)
```

- POST/PUT/PATCH/DELETE **otomatis** diperiksa CSRF, termasuk rute publik (login). Tidak ada opsi untuk mematikannya per rute.
- GET tidak diberi CSRF, sehingga handler GET **tidak boleh** mengubah data (aturan penulisan kode M3+).
- Router menolak method yang tidak didukung, role yang tidak dikenal, dan rute ganda.
- `uji_api.php` memeriksa bahwa rute publik **persis** sama dengan daftar izin (`GET /health`, `GET /auth/csrf`, `POST /auth/login`). Rute publik baru harus ditambahkan ke daftar itu secara sadar; bila tidak, uji gagal.
- Untuk data per kelas/peserta, rute `login`/`role` tetap memanggil `AksesService` di controller (role saja tidak cukup).
3. Semua jawaban berupa JSON:

```json
{ "ok": true, "data": { ... } }
{ "ok": false, "pesan": "Pesan kesalahan", "errors": { "email": "Email / ID Pengguna wajib diisi." } }
```

| Kode | Arti |
| --- | --- |
| 200 | Berhasil |
| 400 | JSON rusak / bukan objek |
| 401 | Belum login, atau email/password salah |
| 403 | Tidak punya akses, akun nonaktif, atau token CSRF salah |
| 404 | Alamat atau data tidak ditemukan |
| 405 | Method tidak sesuai (header `Allow` menyebut method yang benar) |
| 413 | Body lebih dari 1 MB |
| 415 | Body bukan `application/json` |
| 422 | Isian tidak valid (`errors` berisi pesan per kolom) |
| 500 / 503 | Kesalahan server / database tidak tersedia — **hanya pesan umum**; rincian ditulis ke log server, tidak pernah ke pengguna |

Setiap respons membawa header keamanan (`Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Content-Security-Policy`) dan tidak menampilkan versi PHP. **CORS tidak diaktifkan**: frontend dan API harus berada di alamat (origin) yang sama, misalnya `http://localhost/dellearn/…`. Ini lebih aman dan tidak memerlukan konfigurasi tambahan.

## 4. Login dan logout

```text
1. GET  /auth/csrf     → { csrfToken }                    (membuat session tamu)
2. POST /auth/login    header X-CSRF-Token: <token>
                       body { "email": "...", "password": "..." }
                       → { user, csrfToken (BARU) }
3. Request berikutnya memakai cookie session + token baru.
4. POST /auth/logout   header X-CSRF-Token: <token>       → session dihapus
```

- `email` boleh berisi email atau **ID Pengguna** (`username`), sama seperti form login lama ("Email / ID Pengguna"). Huruf besar/kecil tidak dibedakan.
- Password dicek dengan `password_verify()`. Email tidak terdaftar dan password salah mendapat **pesan yang sama** ("Email atau password salah."). Bila akun tidak ditemukan, server tetap menjalankan **satu** `password_verify()` terhadap hash bcrypt pembanding yang dibuat sekali (`AuthService::HASH_PEMBANDING`), sehingga kedua jalur menjalankan proses yang sama — tanpa jeda buatan. Hasil ukur (30 sampel per kelompok, berselang-seling): sebelum perbaikan selisih median 48,6 ms (Welch t = −12,3, jelas terbedakan); sesudah perbaikan selisih median 0,0–0,5 ms, setara derau pengukuran (|t| < 1). **Keterbatasan:** waktu respons tidak dapat dijamin identik mutlak (beban sistem, cache, jaringan); uji hanya menunjukkan tidak ada perbedaan sistematis yang terlihat pada 30 sampel di mesin lokal. Bila versi PHP dinaikkan dan biaya bcrypt bawaan berubah, uji `uji_keamanan.php` bagian B gagal sebagai pengingat untuk membuat ulang hash pembanding.
- `loginTerakhir` di respons **login** berisi waktu login *sebelumnya* (kosong pada login pertama); di `/auth/me` berisi waktu login sekarang.
- Akun yang **Nonaktif** ditolak (403) — pesan ini hanya muncul bila password-nya benar. Akun yang dihapus (`deleted_at`) dianggap tidak ada.
- Akun Pengajar/Peserta wajib terhubung ke data `pengajar`/`peserta` (`user_id`). Tanpa itu login ditolak, karena batas kelasnya tidak dapat ditentukan.
- Data pengguna yang dikirim: `id, nama, email, username, role, pengajarId, pesertaId, loginTerakhir` — **tanpa password atau hash**.
- Field tambahan seperti `"role": "admin"` di body login **diabaikan**; role selalu dibaca dari database.

## 5. Cara kerja session

- Cookie bernama `DELLEARNSESSID`: **HttpOnly** (tidak bisa dibaca JavaScript), **SameSite=Lax**, **Secure** otomatis bila memakai HTTPS, dan hilang saat browser ditutup.
- **Strict mode**: ID session karangan atau yang sudah tidak berlaku ditolak.
- Setelah login berhasil, `session_regenerate_id(true)` membuat **ID session baru** dan menghapus yang lama (mencegah *session fixation*).
- Isi session hanya `user_id`, waktu login/aktivitas, dan token CSRF — **tidak ada password**.
- **Setiap request**, akun dibaca ulang dari database. Bila Admin menonaktifkan/menghapus akun, atau pengampu kelas diganti, perubahannya langsung berlaku tanpa menunggu logout.
- **Masa berlaku vs garbage collection** — dua hal berbeda:
  - *Masa berlaku* adalah aturan aplikasi: session **ditolak** bila tidak ada aktivitas selama `SESSION_IDLE_MINUTES` (bawaan 120 menit). Dicek di setiap request, jadi tepat waktu. Diuji dengan batas 1 menit: tidak aktif ±72 detik → 401; dipakai tiap 23 detik → tetap login.
  - *Garbage collection (GC)* adalah pembersihan PHP: sesekali PHP **menghapus file** session yang tidak diubah lebih lama dari `session.gc_maxlifetime`. Ini bersih-bersih, bukan aturan keamanan. Bila nilainya lebih kecil dari masa berlaku, session yang masih sah bisa hilang lebih awal secara acak.
  - Perbaikan T-4: DelLearn menyimpan file session di folder sendiri `backend/storage/sessions` (atur lewat `SESSION_PATH`), dengan `gc_maxlifetime` = batas idle + 10 menit (7800 detik). Folder bersama XAMPP (`C:\xampp\tmp`) juga dibersihkan aplikasi lain dengan batas 24 menit — sebelum perbaikan, GC aplikasi lain terbukti menghapus session login DelLearn. `php.ini` tidak diubah.
- Logout mengosongkan session, menghapus cookie (atribut sama dengan saat dibuat), dan menghancurkan file session di server. Cookie lama tidak bisa dipakai lagi.
- `localStorage` **bukan** sumber kebenaran login untuk backend.

## 6. Cara kerja CSRF

CSRF adalah serangan ketika situs lain "menyuruh" browser Anda mengirim request ke DelLearn memakai cookie login Anda. Pencegahannya:

1. Server membuat token acak 256 bit (`random_bytes`) dan menyimpannya di session.
2. Frontend mengambil token dari `GET /auth/csrf` (sebelum login) atau dari respons `login` / `me`.
3. Setiap **POST, PUT, PATCH, DELETE** wajib mengirim header `X-CSRF-Token` — diterapkan **otomatis oleh router** untuk semua rute (§3), bukan dipasang manual per rute. Server membandingkannya dengan `hash_equals()`. Token kosong, salah, milik session lain, atau token lama → **403**.
4. Token diganti saat login, dan hilang saat logout.
5. **GET tidak pernah mengubah data** (contoh: `GET /auth/logout` → 405).

## 7. Pembagian akses

Pemeriksaan dilakukan **di server**, bukan dengan menyembunyikan menu.

| Role | Kelas | Data peserta | Endpoint Admin |
| --- | --- | --- | --- |
| **Admin** | semua kelas | semua peserta | boleh |
| **Pengajar** | hanya kelas dengan `kelas.pengajar_id` = dirinya | hanya peserta yang **aktif** di kelas yang ia ampu | 403 |
| **Peserta** | hanya kelas tempat ia terdaftar **aktif** (`kelas_peserta`, bukan kelas lama yang sudah ditinggalkan) | hanya dirinya sendiri | 403 |
| Belum login | — | — | 401 untuk semua endpoint terlindungi |

Untuk Pengajar dan Peserta, data milik orang lain dan data yang tidak ada **sama-sama dijawab 403**, sehingga keberadaan data orang lain tidak bisa ditebak. Admin mendapat 404 untuk data yang tidak ada.

Endpoint data di M3 dan seterusnya cukup memanggil `AksesService::pastikanKelas()` / `pastikanPeserta()` dan memasang `RoleMiddleware::hanya(...)`.

## 8. Daftar endpoint

| Method | Alamat | Akses | Keterangan |
| --- | --- | --- | --- |
| GET | `/health` | publik | `{status: "ok"}` bila API **dan** database siap — benar-benar menjalankan `SELECT 1` ke database; 503 bila database mati |
| GET | `/auth/csrf` | publik | token CSRF untuk session ini |
| POST | `/auth/login` | publik + CSRF | login |
| POST | `/auth/logout` | login + CSRF | logout |
| GET | `/auth/me` | login | pengguna yang sedang login + token CSRF |
| GET | `/akses/kelas/{id}` | login | `{boleh, peran: admin/pengampu/anggota}` atau 403/404 |
| GET | `/akses/peserta/{id}` | login | `{boleh, hubungan: admin/pengajar/diri_sendiri}` atau 403/404 |
| GET | `/sistem/status` | **Admin** | versi API/PHP, status & versi database |

Endpoint `/akses/*` sengaja hanya memberi **keputusan akses** (tanpa data kelas/peserta). Gunanya agar aturan role dapat diuji sekarang dan dipakai frontend untuk menjaga halaman nanti. Endpoint data (CRUD) adalah pekerjaan M3.

## 9. Menjalankan backend di XAMPP

Project berada di luar `C:\xampp\htdocs`, jadi Apache perlu diberi **Alias**.

**Status (10 Desember 2026):** blok Alias pada langkah 1 **sudah ditambahkan** ke `C:\xampp\apache\conf\extra\httpd-xampp.conf` atas persetujuan pemilik (cadangan file asli: `httpd-xampp.conf.bak-dellearn`; `httpd -t` → Syntax OK), Apache XAMPP dijalankan, dan seluruh uji lulus lewat Apache XAMPP sungguhan — lihat §15. Langkah di bawah tetap dicatat untuk memasang ulang di komputer lain.

**Langkah 1 — Tambahkan Alias.** Tutup Apache bila sedang berjalan. Buat cadangan file `C:\xampp\apache\conf\extra\httpd-xampp.conf` (mis. salin menjadi `httpd-xampp.conf.bak`), lalu buka dengan Notepad sebagai Administrator dan tambahkan di **paling bawah**:

```apache
# ---- DelLearn ----
Alias /dellearn "C:/Pemrograman Web 2/LMS-Admin-Panel"
<Directory "C:/Pemrograman Web 2/LMS-Admin-Panel">
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require local
</Directory>
```

- Path memakai garis miring `/` dan tanda kutip (ada spasi di "Pemrograman Web 2").
- `Require local` = hanya dapat dibuka dari komputer ini.
- `AllowOverride All` **wajib**: seluruh perlindungan folder (`.git/`, `.claude/`, `.env`, `backend/` selain `public/`, `database/`) ada di file `.htaccess` project. Tanpa baris ini, folder sensitif **terbuka**.
- Opsional (lapisan tambahan bila suatu saat `.htaccess` tidak terbaca), tambahkan juga:

  ```apache
  <LocationMatch "^/dellearn/(.*/)?\.">
      Require all denied
  </LocationMatch>
  ```

  (Hanya menolak segmen path yang **diawali** titik, mis. `/.git/`, `/backend/.env`; `index.html` tetap terbuka. Pola regex-nya sudah diperiksa, tetapi blok opsional ini **belum** diuji di Apache.)

**Langkah 2 — Jalankan Apache.** Buka XAMPP Control Panel → klik **Start** pada baris Apache (dan MySQL bila belum hijau). Bila Apache gagal start, klik **Logs → Apache (error.log)**: pesan paling bawah biasanya menyebut baris konfigurasi yang salah. Bila MySQL sudah berjalan di latar belakang (dijalankan Claude saat M1), tombol MySQL mungkin tidak hijau; itu normal — cek dengan langkah 3.

**Langkah 3 — Buka endpoint health:** `http://localhost/dellearn/backend/public/health` → harus `{"ok":true,"data":{"status":"ok"}}`. Bila `503` → MySQL belum berjalan. Bila `404` halaman Apache (HTML) → Alias belum terbaca atau `AllowOverride All` belum ada.

**Langkah 4 — Pastikan frontend tetap bisa dibuka:** `http://localhost/dellearn/` (Dashboard) dan `http://localhost/dellearn/pages/login.html` tampil normal. Frontend masih memakai login lama (localStorage); data localStorage untuk alamat `http://localhost` terpisah dari data saat dibuka lewat `file:///`, jadi tampilan awal memakai data bawaan — data lama di `file:///` tidak hilang.

**Langkah 5 — Pastikan folder sensitif tertutup.** Semua alamat ini harus menampilkan **403 Forbidden**:

| Alamat | Isi yang dilindungi |
| --- | --- |
| `http://localhost/dellearn/backend/.env` | password database |
| `http://localhost/dellearn/backend/config/database.php` | konfigurasi |
| `http://localhost/dellearn/backend/src/bootstrap.php` | kode backend |
| `http://localhost/dellearn/backend/tests/uji_auth.php` | skrip uji |
| `http://localhost/dellearn/database/schema.sql` | struktur DB |
| `http://localhost/dellearn/database/seeds/002_bank_soal.sql` | kunci jawaban bank soal |
| `http://localhost/dellearn/.git/config` | repository Git |
| `http://localhost/dellearn/.claude/settings.local.json` | pengaturan lokal |
| `http://localhost/dellearn/backend/src/bootstrap.php/backend/public` | uji PATH_INFO (T-2) |
| `http://localhost/dellearn/Backend/Src/bootstrap.php/backend/public` | uji huruf besar + PATH_INFO |

Cara tercepat memeriksa semuanya sekaligus (±3 menit: 62 variasi alamat, timing login, idle timeout, dan GC session):

```bat
C:\xampp\php\php.exe backend\tests\uji_keamanan.php --apache=http://localhost/dellearn
```

Hasil yang diharapkan: `HASIL: 73 lulus, 0 gagal`. Bila bagian A gagal → periksa `AllowOverride All` pada langkah 1.

Anjuran tambahan (opsional, `C:\xampp\php\php.ini`): `display_errors=Off` dan `expose_php=Off`, lalu restart Apache. Backend sudah mematikan tampilan error saat berjalan, tetapi kesalahan sintaks pada file pertama tetap akan tampil bila `display_errors=On`.

Tanpa Apache (untuk mencoba cepat), gunakan server bawaan PHP dari folder project:

```bat
C:\xampp\php\php.exe -S 127.0.0.1:8090 -t backend/public backend/public/index.php
```

lalu buka `http://127.0.0.1:8090/health`.

**Membuat akun** (belum ada akun di database; tidak ada akun yang dibuat otomatis):

```bat
C:\xampp\php\php.exe database\seeds\buat_akun.php --role=admin --email=admin@dellearn.id --nama="Administrator DelLearn" --username=admin
```

Password diketik saat diminta (minimal 8 karakter) dan disimpan sebagai hash. Catatan: di Windows, ketikan password tetap terlihat di layar. Sebagai gantinya, password bisa diisi lewat variabel `DELLEARN_PASSWORD` di jendela terminal itu saja. Akun **Pengajar/Peserta** baru bisa dibuat setelah data `pengajar`/`peserta` ada di database (lewat CRUD M3 atau migrasi yang sudah disetujui), karena akun wajib terhubung ke datanya (`--pengajar-id` / `--peserta-id`).

**Mencoba API dengan PowerShell** (setelah akun admin dibuat):

```powershell
$api = 'http://localhost/dellearn/backend/public'
$s = New-Object Microsoft.PowerShell.Commands.WebRequestSession
$t = (Invoke-RestMethod "$api/auth/csrf" -WebSession $s).data.csrfToken
$login = Invoke-RestMethod "$api/auth/login" -Method Post -WebSession $s -ContentType 'application/json' `
    -Headers @{ 'X-CSRF-Token' = $t } -Body (@{ email = 'admin@dellearn.id'; password = Read-Host 'Password' } | ConvertTo-Json)
Invoke-RestMethod "$api/auth/me" -WebSession $s
Invoke-RestMethod "$api/sistem/status" -WebSession $s
Invoke-RestMethod "$api/auth/logout" -Method Post -WebSession $s -Headers @{ 'X-CSRF-Token' = $login.data.csrfToken }
```

## 10. Menjalankan pengujian

```bat
C:\xampp\php\php.exe backend\tests\cek_koneksi.php
C:\xampp\php\php.exe backend\tests\uji_api.php
C:\xampp\php\php.exe backend\tests\uji_auth.php
C:\xampp\php\php.exe database\tests\uji_database.php
C:\xampp\php\php.exe backend\tests\uji_keamanan.php --apache=http://localhost/dellearn
```

- Tanpa argumen, `uji_api.php`, `uji_auth.php`, dan `uji_keamanan.php` (bagian B–D) menyalakan **server PHP bawaan sementara** (port 8091–8099) lalu mematikannya kembali.
- Untuk menguji lewat Apache, tambahkan `--url=http://localhost/dellearn/backend/public` (uji_api/uji_auth).
- `uji_keamanan.php`: bagian A (akses file) **memerlukan** `--apache=URL-root-project`; tanpa itu bagian A dilaporkan **DILEWATI** (bukan lulus). `--bagian=BD` menjalankan sebagian saja. Bagian C menunggu ±72 detik.
- File session yang dibuat selama uji dihapus otomatis di akhir.
- `uji_auth.php` membuat **data uji sementara** (akun, pengajar, peserta, kelas dengan email `@uji.invalid` dan nama berawalan "UJI", password acak yang tidak disimpan di mana pun), lalu **menghapusnya di akhir**, juga bila uji gagal di tengah jalan. Data lain tidak disentuh. Nilai AUTO_INCREMENT tabel terkait maju (sifat InnoDB, tidak memengaruhi data).

## 11. Hasil pengujian (10 Desember 2026)

**Putaran final setelah hardening (§14):**

| Uji | Server PHP bawaan | Apache 2.4 (instance uji sementara) |
| --- | --- | --- |
| `cek_koneksi.php` | KONEKSI BERHASIL | — |
| `uji_api.php` | **43 lulus, 0 gagal** | **39 lulus, 0 gagal** (4 uji "database mati" hanya di server bawaan) |
| `uji_auth.php` | **65 lulus, 0 gagal** | **65 lulus, 0 gagal** |
| `database/tests/uji_database.php` (regresi M1) | **65 lulus, 0 gagal** | — |
| `uji_keamanan.php` (A lewat Apache; B–D server bawaan) | — | **73 lulus, 0 gagal** |

Riwayat sebelum hardening: `uji_api` 32/32, `uji_auth` 65/65, `uji_keamanan` (baru dibuat, dijalankan pada kode lama) **51 lulus, 22 gagal** — lihat §14.

Catatan: "Apache" di tabel ini adalah instance Apache sementara (konfigurasi setara dengan langkah §9), **bukan** Apache XAMPP — pemeriksaan di XAMPP dilakukan pemilik mengikuti §9.

Yang diuji antara lain:
- **API:** endpoint tersedia, 404, 405 + `Allow`, JSON rusak (400), bukan JSON (415), body terlalu besar (413), tipe data salah (422), header keamanan, tanpa `X-Powered-By`, tanpa CORS. Saat database mati: 503 dengan pesan umum tanpa SQLSTATE, nama user DB, path file, atau stack trace.
- **Login:** akun valid; password salah; email tidak terdaftar (pesan sama); input kosong; format salah; percobaan SQL injection; akun Nonaktif; akun terhapus; akun pengajar tanpa profil; login dengan username; email huruf besar.
- **Session:** session terbentuk; ID berubah setelah login; ID lama tidak berlaku; cookie HttpOnly + SameSite=Lax; `/auth/me` sebelum (401) dan sesudah login; ID karangan ditolak; logout menghapus cookie; session dan token lama tidak dapat dipakai lagi; akun yang dinonaktifkan saat masih login langsung ditolak.
- **CSRF:** tanpa token, token salah, token session lain, token sebelum login, dan token yang diubah → 403; token benar → 200; GET tidak dapat logout.
- **Role:** tamu 401; Admin boleh semua (404 untuk data yang tidak ada); Pengajar hanya kelas sendiri dan peserta di kelasnya; Peserta hanya kelas aktif dan dirinya sendiri; Pengajar & Peserta ditolak di endpoint Admin; `role` di body dan header palsu tidak menaikkan akses; pergantian pengampu kelas langsung berlaku.
- **Router (hardening):** rute publik persis sesuai daftar izin; semua method pengubah data ber-CSRF; setiap rute punya tingkat akses; `/sistem/status` khusus admin; logout = login + CSRF; method/role tidak sah dan rute ganda ditolak; tidak ada cara mendaftarkan rute tanpa tingkat akses; POST tanpa token → 403 lewat HTTP.
- **Keamanan lanjutan (hardening):** 62 variasi alamat lewat Apache (PATH_INFO, huruf besar, `../`, `%2e%2e`, `%2f`, `//`, `./`, `.git`, `.claude`, dotfile, `database/`), timing login 30 sampel/kelompok, idle timeout, GC session (folder & batas sendiri; GC aplikasi lain tidak menghapus session DelLearn).

Masalah yang ditemukan dan diperbaiki selama pengujian awal M2 (sebelum review; perbaikan hasil review ada di §14):
1. Header `X-Powered-By` membocorkan versi PHP → dihapus di setiap respons.
2. `/auth/csrf` ikut membuka koneksi database (gagal saat DB mati) → kini tanpa database.
3. Koneksi database dibuka untuk setiap request, termasuk alamat yang salah → kini hanya bila endpoint memerlukannya.
4. Dua ekspektasi di skrip uji sendiri yang keliru (bukan bug API) → diperbaiki.

## 12. Yang belum dikerjakan

- **Integrasi frontend:** halaman DelLearn masih memakai login simulasi (`AKUN_DEMO` + localStorage). Sesuai batasan M2, `script.js` dan HTML tidak diubah.
- **Endpoint data / CRUD** (kelas, peserta, pengajar, pertemuan, dll.) → Milestone 3.
- **Akun nyata:** belum ada di database. Admin dibuat manual dengan `buat_akun.php`. Akun Pengajar/Peserta menunggu data profil (M3 atau migrasi).
- **Batas percobaan login (anti brute-force):** belum ada. Perlu tempat penyimpanan hitungan percobaan per IP/akun, yang membutuhkan tabel baru (perubahan struktur) → diusulkan untuk disetujui di milestone berikutnya.
- **Ganti password / lupa password:** belum ada.
- **HTTPS:** cookie otomatis Secure bila HTTPS dipakai, tetapi XAMPP lokal berjalan di HTTP.

## 13. Hasil review akhir (10 Desember 2026)

Review ulang kode + uji tambahan (sesi kedaluwarsa, pengukuran waktu login). Kode **belum** diubah — temuan menunggu persetujuan pemilik.

| ID | Risiko | Temuan | Usulan perbaikan |
| --- | --- | --- | --- |
| T-1 | Sedang (Tinggi bila online) | Belum ada batas percobaan login → password dapat ditebak berulang | Tabel/penyimpanan hitungan gagal per IP + akun (perlu persetujuan perubahan struktur) |
| T-2 | Sedang (Kritis mulai M4 upload) | `backend/.htaccess` memakai `<If REQUEST_URI>`; alamat seperti `…/backend/src/bootstrap.php/backend/public` (PATH_INFO) lolos aturan itu sehingga file PHP di luar `public/` dapat **dijalankan** | **DIPERBAIKI & DIUJI (§14)** — terbukti 5 varian terbuka sebelum perbaikan, 0 sesudah |
| T-3 | Sedang | Waktu respons login membedakan email terdaftar vs tidak terdaftar | **DIPERBAIKI & DIUJI (§14)** — selisih median 48,6 ms → ≤ 0,5 ms |
| T-4 | Rendah | `session.gc_maxlifetime` 24 menit < batas sesi 120 menit → sesi bisa berakhir lebih awal secara acak | **DIPERBAIKI & DIUJI (§14)** — folder session sendiri + batas GC 7800 dtk |
| T-5 | Rendah | CSRF & wajib login dipasang per rute; rute POST baru di M3 bisa lupa dipasangi | **DIPERBAIKI & DIUJI (§14)** — router dengan perlindungan bawaan, CSRF otomatis tanpa pengecualian |
| T-6 | Rendah | Alias ke root project ikut menyajikan `.git/` dan `.claude/` | **DIPERBAIKI & DIUJI di Apache sementara (§14)** — `.htaccess` root; tetap butuh `AllowOverride All` di Alias pemilik |
| T-7 | Rendah | `display_errors=On` di php.ini XAMPP: kesalahan sintaks file awal dapat menampilkan path | Matikan di php.ini (§9) |
| T-8 | Rendah | Cookie session `path=/` dan semua aplikasi di `http://localhost` satu origin → aplikasi lain di htdocs dapat memanggil API DelLearn | Diterima untuk lokal; produksi memakai domain/virtual host sendiri |
| T-9 | Info | Profil Pengajar/Peserta berstatus "Tidak Aktif" tetap dapat login (yang diperiksa hanya `users.status`) | Keputusan pemilik: ikut memblokir atau tidak |
| T-10 | Info | `loginTerakhir` di respons login = waktu login sebelumnya | Dokumentasi (sudah dicatat §4) |

Tidak ditemukan: SQL injection (semua query prepared; satu nama kolom dipilih dari dua nilai tetap), kebocoran password/hash di respons, session fixation, session yang masih berlaku setelah logout, CSRF yang dapat dilewati pada endpoint yang ada, manipulasi role lewat request (role selalu dari DB), akses lintas kelas/peserta, error yang membocorkan detail internal, endpoint terbuka yang tidak disengaja.

Temuan yang **masih terbuka** setelah hardening: T-1 (perlu tabel baru → persetujuan), T-7 (php.ini, manual), T-8 (diterima untuk lokal), T-9 (keputusan pemilik), T-10 (dokumentasi).

Hal yang **wajib** diterapkan saat CRUD M3: setiap endpoint data memakai `AksesService` (bukan hanya role); query daftar memfilter berdasarkan kelas yang boleh dilihat (bukan mengambil semua lalu menyaring); akses ke data **riwayat** (nilai/hasil peserta yang sudah pindah kelas) diputuskan dari `kelas_id` pada data itu, bukan kelas peserta saat ini; validasi bahwa ID anak (pertemuan, modul, soal) memang milik kelas yang diperiksa.

## 14. Hardening keamanan (10 Desember 2026)

Perbaikan terbatas atas temuan review T-2 sampai T-6. Struktur tabel, data database, kredensial, frontend, konfigurasi XAMPP, dan `php.ini` **tidak diubah**. Setiap temuan dibuktikan dulu pada kode lama dengan uji baru `uji_keamanan.php`, lalu diperbaiki dan diuji ulang.

| Temuan | Perbaikan | Bukti sebelum | Bukti sesudah |
| --- | --- | --- | --- |
| **T-2** PATH_INFO | `backend/.htaccess` = `Require all denied` (berbasis folder, bukan pola URL); `backend/public/.htaccess` = `Require all granted`; dotfile tetap ditolak | 5 alamat **dijalankan** (200): `…/src/bootstrap.php/backend/public`, `…/backend/public/health`, `…/Core/Router.php/backend/public/`, `…/x/backend/public/index.php`, dan varian huruf besar `/Backend/Src/…` (Windows tidak membedakan huruf besar) | Semua 403; total 62 variasi alamat (PATH_INFO, huruf besar, `../`, `%2e%2e`, `%2f`, `//`, `./`, `%73rc`) tertutup; API `public/` tetap 200/401/404 JSON |
| **T-3** timing login | `AuthService::HASH_PEMBANDING`: hash bcrypt valid dibuat sekali (cost 10 = bawaan PHP 8.1); akun tidak ada → satu `password_verify()`; tanpa jeda buatan | 30 sampel: password salah median 84,8 ms vs email tak terdaftar 133,4 ms; selisih 48,6 ms; Welch t = −12,3 | Selisih median 0,0 ms (run 1), 0,5 ms (run 2), 0,4 ms (final); \|t\| < 1; setara derau kelompok sejenis |
| **T-4** GC session | `Session.php`: folder session sendiri `backend/storage/sessions` (`SESSION_PATH`) + `gc_maxlifetime` = idle + 10 menit (7800 dtk) | gc 1440 dtk < idle 7200 dtk; session di `C:\xampp\tmp`; GC aplikasi lain (batas 1 dtk) **menghapus** session login DelLearn → `/auth/me` 401 | gc 7800 dtk; folder sendiri; GC aplikasi lain tidak berpengaruh (200); GC DelLearn tidak menghapus session aktif; idle timeout tetap 401 setelah batas |
| **T-5** router | `Router`: hanya `publik()` / `login()` / `role()`; CSRF otomatis untuk POST/PUT/PATCH/DELETE (tanpa pengecualian); urutan CSRF → login → role; daftar rute di `src/routes.php`; `src/Layanan.php` pembuat objek malas | CSRF & login dipasang manual per rute | 11 uji baru (`uji_api` §7–8): rute publik persis daftar izin, tidak ada rute tanpa akses, CSRF otomatis, rute/method/role tidak sah ditolak |
| **T-6** `.git`/`.claude` | `.htaccess` di root project: tolak semua path bersegmen titik (sudah di-decode, jadi `%2egit` ikut tertutup) | `.git/config`, `.git/index`, `.claude/settings.local.json`, `.gitignore`, `.GIT/config`, `%2egit/config` → **200** (dapat diunduh) | Semua 403; frontend & `export-localstorage.html` tetap 200 |

**File baru:** `.htaccess` (root project), `backend/src/routes.php`, `backend/src/Layanan.php`, `backend/tests/uji_keamanan.php`.
**File diubah:** `backend/.htaccess`, `backend/public/.htaccess`, `backend/public/index.php`, `backend/src/Core/Router.php`, `backend/src/Core/Session.php`, `backend/src/Services/AuthService.php`, `backend/config/database.php` (bawaan `SESSION_PATH`), `backend/.env.example`, `backend/tests/_klien.php`, `backend/tests/uji_api.php`, `backend/tests/uji_auth.php`, `.gitignore` (`backend/storage/sessions/`), dokumentasi.

**Masalah di skrip uji sendiri yang ditemukan & diperbaiki** (bukan bug backend): `shell_exec` merusak kode PHP inline di Windows (diganti `proc_open` tanpa shell); ID session di cookie ter-URL-encode (`%2C`) sehingga pembersih & pemeriksaan file session meleset (kini `rawurldecode`); satu pemeriksaan CLI membuka session tanpa menutupnya.

**Masih diperlukan secara manual (pemilik):** langkah §9 (Alias + `AllowOverride All` — tanpanya semua perlindungan `.htaccess` tidak berlaku), lalu jalankan `uji_keamanan.php --apache=http://localhost/dellearn` untuk memastikan hasil yang sama di Apache XAMPP sendiri. Opsional: `display_errors=Off` dan `expose_php=Off` di php.ini (T-7).

**Risiko tersisa:** T-1 (belum ada batas percobaan login), T-7, T-8, T-9 — lihat §13. (Pengujian di Apache XAMPP sungguhan dilakukan kemudian — §15.)

## 15. Pengujian akhir di Apache XAMPP sungguhan (10 Desember 2026)

Lingkungan: Apache 2.4 XAMPP (`C:\xampp\apache\bin\httpd.exe`, konfigurasi bawaan XAMPP + blok Alias §9), mod_php 8.1.25 dengan `php.ini` XAMPP (`display_errors=On`, `expose_php=On` — tidak diubah), MariaDB 10.4.32. Alamat: `http://localhost/dellearn`.

| Pengujian | Lewat | Hasil |
| --- | --- | --- |
| `/backend/public/health`, `/` (Dashboard), `/pages/login.html` | Apache XAMPP | PASS — ketiganya 200 (health: `{"ok":true,"data":{"status":"ok"}}`) |
| `uji_keamanan.php --apache=http://localhost/dellearn` | A: Apache XAMPP; B–D: server PHP bawaan | PASS — 73/73 |
| `uji_api.php --url=…/backend/public` | Apache XAMPP | PASS — 39/39 |
| `uji_auth.php --url=…/backend/public` | Apache XAMPP | PASS — 65/65 |
| Timing login, lokasi & GC session, logout, header keamanan (pemeriksaan tambahan agar B/D juga terbukti di mod_php) | Apache XAMPP | PASS — 7/7 (selisih median timing 0,3–0,5 ms; session di `backend/storage/sessions`; GC folder bersama tidak berpengaruh; tanpa `X-Powered-By` walau `expose_php=On`) |
| `uji_api.php` (termasuk uji "database mati") | server PHP bawaan | PASS — 43/43 |
| `cek_koneksi.php`, `uji_database.php` | CLI | PASS — koneksi berhasil, 65/65 |
| Error PHP / `[DelLearn]` di `C:\xampp\apache\logs\error.log` selama uji | — | Tidak ada |

Catatan jujur: idle timeout diuji dengan batas 1 menit pada server PHP bawaan (mengubah batas di Apache XAMPP memerlukan perubahan konfigurasi); kodenya sama dengan yang dijalankan mod_php. Dua kesalahan di skrip uji sendiri ditemukan dan diperbaiki: hasil `is_file()` ter-cache PHP (`clearstatcache()`), bukan bug backend — logout di Apache XAMPP terbukti menghapus file session dan cookie lama ditolak 401.
