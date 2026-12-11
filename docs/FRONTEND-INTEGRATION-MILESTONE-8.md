# MILESTONE 8 — Integrasi Frontend & Migrasi Data

Dimulai 10 Desember 2026. Dokumen ini diisi bertahap per tahap M8.

| Tahap | Isi | Status |
| --- | --- | --- |
| 1 | Audit & pemetaan | Selesai — disetujui pemilik (K1 setuju; K2–K5 dibahas di Tahap 6) |
| 2 | Fondasi integrasi (API service, auth, session, CSRF, error) | Selesai — disetujui pemilik (54/0) |
| 3 | Fitur Admin | Selesai — disetujui pemilik; keputusan 3.6: **(a) kelas dikunci saat edit pertemuan** |
| 4 | Fitur Pengajar | Selesai — disetujui pemilik (browser 95/0, regresi 828/0) |
| 5 | Fitur Peserta | Selesai — disetujui pemilik (browser 109/0, regresi 828/0); "Lihat Jawaban" aktivitas tetap daftar jawaban dari server |
| 6 | Migrasi data | **Audit, backup, pemetaan, dry-run selesai — menunggu keputusan K2–K5 & persetujuan migrasi** (`docs/M8-MIGRATION-AUDIT.md`, `-MAPPING.md`, `-DRY-RUN.md`) |
| 6a | Audit validasi & persiapan migrasi (`data_awal`) | Selesai diuji Claude — menunggu persetujuan pemilik (lihat §Tahap 6a) |
| 6b | Rancangan kolom `sumber` (`docs/M8-MIGRATION-SOURCE-PLAN.md`) | Disetujui pemilik |
| 6c | Penerapan kolom `sumber` (perubahan 002) | Selesai — disetujui pemilik (`M8-MIGRATION-SOURCE-PLAN.md` §13) |
| 6d | Persiapan akhir migrasi (preflight) | Selesai diuji Claude — **siap dimigrasi**; audit 52/0, backup lulus uji pulih, dry-run lulus, normalisasi tepat 20, importer diperkuat (uji 29/0); migrasi sungguhan & akun **menunggu persetujuan eksplisit** (`docs/M8-MIGRATION-PREFLIGHT.md`) |
| 6e | Migrasi data sungguhan | **Berhasil (11 Desember 2026, 15.24)** — satu kali eksekusi: 2.044 record → 4.471 baris, 9.177 relasi, 10 file, 20 normalisasi tepat; importer dikunci kembali; akun belum dibuat (`docs/M8-MIGRATION-EXECUTION.md`) |
| 7 | Pengujian akhir & regresi | Belum |

---

## Tahap 1 — Audit & Pemetaan

Audit ini hanya membaca. Tidak ada kode, data browser, atau database yang diubah.

### 1.1 Frontend

| Bagian | Isi |
| --- | --- |
| Halaman | `index.html` (dashboard Admin), `layout.html`, 32 halaman di `pages/` |
| JavaScript | Satu file `assets/js/script.js`, 15.469 baris, 33 bagian (§1–§17 + inisialisasi) |
| CSS | `assets/css/style.css`, 4.187 baris |
| Inisialisasi | Pada `DOMContentLoaded`: `migrasiData()` (skema LocalStorage → v8) → `jagaHalaman()` (cek login & role dari LocalStorage) → `PAGE_INIT[data-page]()` |
| Pola data | **Sinkron.** Getter (`getAllKelas`, `getKoleksi(nama)`, …) membaca LocalStorage. Bila koleksi belum pernah disimpan, getter memakai data bawaan `DATA_AWAL`. Fungsi CRUD (`addKelas`, `updateTugas`, …) menulis LocalStorage dan mengembalikan `{ ok, pesan, errors }` atau objek |
| Login | Simulasi: 3 akun demo + password tertulis di `script.js` (`AKUN_DEMO`), session di LocalStorage `dellearn.auth.v1` |
| Penilaian | Dihitung di browser (`nilaiJawaban`, `nilaiAktivitas`), kunci jawaban ada di data browser |

Fitur yang **tidak ada** di frontend (jadi tidak perlu diintegrasikan):
- halaman Pengaturan;
- CRUD mata pelajaran: mapel berupa daftar tetap `MAPEL_OPTIONS`, dan backend hanya menyediakan `GET /mapel`;
- pembuatan akun login dari UI (frontend hanya punya 3 akun demo).

### 1.2 Inventaris penyimpanan browser

**LocalStorage**

| Kunci | Isi | Rencana |
| --- | --- | --- |
| `dellearn.kelas.v1` | kelas | migrasi → `kelas` |
| `dellearn.pengajar.v1` | pengajar | migrasi → `pengajar` |
| `dellearn.peserta.v1` | peserta (+ `kelasId`) | migrasi → `peserta` + `kelas_peserta` |
| `dellearn.pertemuan.v1` | pertemuan, `komponen[]`, `modeAkses` | migrasi → `pertemuan` |
| `dellearn.modul.v1` | modul (+ PDF/gambar data URL) | migrasi → `modul`, `modul_file`, `berkas` |
| `dellearn.evaluasi.v1` | pretest, aktivitas (8 tipe), latihan + soal | migrasi → `evaluasi`, `aktivitas_*`, `soal` |
| `dellearn.kuis.v2` | kuis + soal | migrasi → `evaluasi` (kuis), ID baru |
| `dellearn.to.v1` | TO PTS/PAS (+ soal bila disusun) | migrasi → `evaluasi` + `tryout`, ID baru |
| `dellearn.tugas.v2` | tugas + dokumentasi soal | migrasi → `tugas` (+ `berkas`) |
| `dellearn.nilai.v1` | nilai dasar | migrasi → `nilai` |
| `dellearn.hasil.v1` | hasil pengerjaan & pengumpulan tugas | migrasi → `percobaan`, `jawaban_*`, `pengumpulan_tugas`, `penilaian_tugas` |
| `dellearn.progresmodul.v1` | progres modul | migrasi → `progres_modul` |
| `dellearn.kuis.v1`, `tugas.v1`, `banksoal.v1` | koleksi lama, sudah dipindah aplikasi ke v2 | tidak dimigrasi, dilaporkan |
| `dellearn.schema.v1` | versi skema LocalStorage (8) | tidak dimigrasi |
| `dellearn.auth.v1` | session simulasi | tidak dimigrasi, tidak dipakai lagi |

**sessionStorage** (UI saja, tetap dipakai): `dellearn.flash`, `dellearn.akses`, `dellearn.navigation.v1`.

**IndexedDB** `dellearn.files`, store `files`:
- key = `fileId` (`f…`), value = `File`/`Blob`;
- isi file dokumentasi soal tugas & file jawaban peserta (≤ 10 MB);
- dirujuk dari `tugas.fileSoal.fileId` dan `hasil.lampiran.fileId`;
- migrasi → `berkas` + file di `backend/storage/uploads/migrasi/`, dengan `berkas.legacy_file_id` mencatat kunci lama.

Bila IndexedDB tidak tersedia, file kecil (≤ 900 KB) disimpan sebagai data URL di LocalStorage.

### 1.3 Backend

- 71 rute (`backend/src/routes.php`).
- Respons: `{ ok: true, data }` atau `{ ok: false, pesan, errors }`.
- Session cookie HttpOnly. CSRF wajib (`X-CSRF-Token`) untuk semua POST/PUT/DELETE; token dari `GET /auth/csrf` dan dari respons login.
- Bentuk JSON sengaja **sama dengan objek frontend** (`kelasId`, `pengajarId`, `pertemuanId`, `tingkat: "SMP Kelas 8"`, `file{ id, nama, ukuran, tipe, url }`, …).
- Pesan validasi diambil dari frontend.

### 1.4 Pemetaan fitur → endpoint

| Fitur frontend (halaman) | Sumber lama | Endpoint backend | Perubahan frontend |
| --- | --- | --- | --- |
| Login / logout / cek sesi (semua) | `AKUN_DEMO`, `dellearn.auth.v1` | `GET /auth/csrf`, `POST /auth/login`, `POST /auth/logout`, `GET /auth/me` | `login()`, `logout()`, `getCurrentUser()`, `jagaHalaman()` memakai server |
| Dashboard Admin (`index.html`) | kelas, peserta, pengajar, TO, modul | `GET /dashboard` (+ `GET /kelas`) | isi kartu & grafik dari respons |
| Data Kelas, Form Kelas | `kelas.v1` | `GET/POST /kelas`, `GET/PUT/DELETE /kelas/{id}`, `GET /mapel` | CRUD → API |
| Data Peserta (+ pindah kelas) | `peserta.v1` | `GET/POST /peserta`, `PUT/DELETE /peserta/{id}` | CRUD → API |
| Data Pengajar | `pengajar.v1` | `GET/POST /pengajar`, `GET/PUT/DELETE /pengajar/{id}` | CRUD → API |
| Pertemuan (+ override akses) | `pertemuan.v1` | `GET/POST /kelas/{id}/pertemuan`, `PUT/DELETE /pertemuan/{id}`, `PUT /pertemuan/{id}/akses` | CRUD → API |
| Modul (+ PDF/gambar) | `modul.v1` (data URL) | `GET/POST /modul`, `PUT/DELETE /modul/{id}`, `POST /berkas` (`modul_pdf`/`modul_gambar`), `GET /berkas/{id}` | upload dulu → `fileId`/`gambarId` |
| Pretest / Aktivitas / Latihan (`evaluasi.html`) | `evaluasi.v1` | `GET/POST /evaluasi`, `PUT/DELETE /evaluasi/{id}`, `PUT /evaluasi/{id}/urutan`, `POST /berkas` (`aktivitas_gambar`) | CRUD → API |
| Kuis | `kuis.v2` | `/evaluasi?jenis=kuis` (CRUD yang sama) | koleksi `kuis` dibaca dari evaluasi jenis kuis |
| TO PTS / PAS | `to.v1` | `GET/POST /tryout`, `GET/PUT/DELETE /tryout/{id}` | CRUD → API |
| Kelola Soal | soal di evaluasi/kuis/TO | `GET/PUT /evaluasi/{id}/soal` | simpan daftar soal → API |
| Tugas (+ dokumentasi soal) | `tugas.v2` + IndexedDB | `GET/POST /tugas`, `PUT/DELETE /tugas/{id}`, `POST /berkas` (`tugas_soal`) | file → backend |
| Pengumpulan & penilaian tugas | `hasil.v1` jenis tugas | `GET /tugas/{id}/pengumpulan`, `PUT /pengumpulan/{id}/nilai` | → API |
| Pemantauan (semua komponen) | `hasil.v1`, `progresmodul.v1` | `GET /evaluasi/{id}/pemantauan`, `GET /tugas/{id}/pengumpulan`, `GET /modul/{id}/progres`, `GET /percobaan/{id}` (detail) | → API |
| Detail Kelas / Hasil Peserta | semua koleksi | `GET /kelas/{id}`, `/kelas/{id}/peserta`, `/kelas/{id}/pertemuan`, `/rekap-nilai?kelasId=` | → API |
| Rekap Nilai | `getNilaiEfektif()` | `GET /rekap-nilai` (M7) | → API; ekspor CSV tetap di browser |
| Dashboard Pengajar / Peserta | banyak koleksi | `GET /dashboard` (M7) | → API |
| Kelas Saya, Pertemuan Saya (alur) | `alurPertemuan()` | `GET /kelas`, `/kelas/{id}/pertemuan`, `GET /pertemuan/{id}/alur` | kunci alur dari server |
| Modul Saya, Baca Modul, progres | `modul.v1`, `progresmodul.v1` | `GET /modul`, `GET /modul/{id}`, `PUT /modul/{id}/progres` | → API |
| Aktivitas/Latihan/Kuis/TO Saya | evaluasi, kuis, to, hasil | `GET /evaluasi?jenis=…`, `GET /tryout` (berisi `hasil` & `akses`) | → API |
| **Pengerjaan** (`kerjakan.html`, `aktivitas.html`) | nilai di browser | `POST /evaluasi/{id}/mulai`, `PUT /percobaan/{id}/jawaban`, `POST /percobaan/{id}/selesai`, `GET /percobaan/{id}` | **perubahan terbesar**: soal tanpa kunci; Menjodohkan/Ordering memakai token server; nilai & pembahasan dari server |
| Pratinjau pengerjaan (Admin/Pengajar) | evaluasi + kunci | `GET /evaluasi/{id}` (staf, lengkap) | tanpa menyimpan hasil |
| Tugas Saya (ketik/upload, kirim ulang) | `kumpulkanTugas()` + IndexedDB | `GET /tugas`, `POST /tugas/{id}/berkas`, `POST /tugas/{id}/kumpul` | file → backend |
| Nilai Saya + riwayat | `getNilaiEfektif()`, `hasil` | `GET /nilai-saya` (M7) | → API |

Semua fitur frontend punya padanan backend. **Tidak ada endpoint baru yang dibutuhkan.**

### 1.5 Rencana teknis integrasi

1. **Satu lapisan API.** File baru `assets/js/api.js` dimuat sebelum `script.js`; artinya satu baris `<script>` ditambahkan di setiap halaman. Lapisan ini mengatur:
   - base URL relatif (`…/backend/public`);
   - `credentials: 'same-origin'`;
   - token CSRF disimpan di memori dari `GET /auth/csrf`, `POST /auth/login`, atau `GET /auth/me` (ketiganya mengembalikan `csrfToken`). Bila ditolak 403 CSRF, token diambil ulang dan permintaan dicoba sekali lagi;
   - JSON;
   - pemetaan galat ke pola lama `{ ok, pesan, errors }`;
   - 401 → ke halaman login.
2. **Cache sinkron, bukan rewrite.** Sebelum `init()` halaman berjalan, data yang dibutuhkan halaman itu dimuat dari API ke memori (pengganti `koleksiMemory`). Getter lama tetap sinkron dan membaca cache, sehingga kode tampilan hampir tidak berubah.
3. **Fungsi simpan menjadi async.** Fungsi simpan/hapus memanggil API lalu memperbarui cache, dan handler form menunggu hasilnya. Pesan galat server (nama field sama) ditampilkan lewat `tampilkanErrorForm` yang sudah ada. Validasi browser tetap dipakai sebagai pemeriksaan awal, tetapi server yang menentukan.
4. **Status loading.** Halaman diberi tanda memuat saat data diambil. Tombol simpan dinonaktifkan selama permintaan berjalan. Galat jaringan ditampilkan lewat `tampilkanPesan`. Tambahan CSS minimal, tanpa perubahan desain.
5. **Pengerjaan.** Alur kerjakan & aktivitas memakai mulai → jawab (disimpan per soal) → selesai. Nilai dan pembahasan dari server. Timer dari `sisaDetik` server.
6. **File.** Upload baru langsung ke backend. Tampilan/unduh memakai URL `GET /berkas/{id}`. IndexedDB tidak dipakai lagi untuk file baru.
7. **Penyimpanan lama.** LocalStorage & IndexedDB **tidak dibaca untuk data, tidak ditulis, dan tidak dihapus**. `migrasiData()` tidak lagi dijalankan otomatis di browser; fungsinya tetap ada untuk alat ekspor. Data lama tetap utuh sebagai cadangan sampai migrasi divalidasi.
8. **Alamat aplikasi.** Setelah integrasi, aplikasi harus dibuka lewat `http://localhost/dellearn/`. Membuka file langsung (`file://`) tidak dapat memakai API.

### 1.6 Rencana migrasi

Alat migrasi sudah dibuat di M1 (`database/migrations/README.md`) dan teruji dengan data uji. Alurnya:

1. **Ekspor (oleh pemilik):** buka `http://<alamat yang sama dengan yang dipakai selama ini>/…/database/migrations/export-localstorage.html` di browser yang berisi data, lalu unduh JSON.
   - Alat ini hanya membaca dan tidak membuat database IndexedDB baru.
   - File JSON sekaligus menjadi **backup**.
2. **Lengkapi:** `lengkapi-ekspor.js` menjalankan `migrasiData()` dan `DATA_AWAL` aplikasi pada **salinan** data. Koleksi yang belum pernah disimpan diisi data bawaan dan ditandai "bawaan".
3. **Impor mode uji:** semua INSERT dijalankan lalu ROLLBACK. Laporan berisi jumlah baris per tabel, peringatan (data yatim, duplikat, waktu tidak konsisten, file tanpa isi), dan galat. **Laporan ini ditunjukkan ke pemilik sebelum apa pun disimpan.**
4. **`--execute`** atas persetujuan pemilik:
   - satu transaksi;
   - hanya berjalan bila tabel data kosong (hanya seed), sehingga migrasi ulang ditolak dan **tidak ada duplikasi atau penimpaan**.
5. **Validasi:**
   - jumlah per koleksi lama vs tabel;
   - relasi;
   - file (SHA-256);
   - rekap nilai API vs `getNilaiEfektif()` frontend untuk semua peserta.

Konsekuensi urutan:
- Importer menolak bila tabel `users` sudah berisi. Akun pengajar/peserta juga butuh baris profil hasil migrasi.
- Karena itu akun login **dibuat setelah migrasi** lewat `database/seeds/buat_akun.php`.
- Selama Tahap 2–5, pengujian memakai akun & data uji sementara (`@uji.invalid`) yang dihapus kembali, supaya database tetap kosong untuk migrasi.

### 1.7 Risiko & hal yang perlu diputuskan

| # | Hal | Usulan |
| --- | --- | --- |
| K1 | Akun demo di halaman login (tombol isi otomatis + password di `script.js`) | Password dihapus dari kode. Panel demo disembunyikan, karena akun nyata dibuat pemilik lewat `buat_akun.php` |
| K2 | Akun yang dibuat setelah migrasi | Pemilik menentukan akun yang dibuat (mis. Admin, Andi Saputra/pengajar #1, peserta #1) dan memilih password sendiri |
| K3 | Asal data browser (LocalStorage per alamat: `file://`, `localhost/dellearn`, Live Server, dll.) | Pemilik memberi tahu browser & alamat yang dipakai selama ini. Ekspor harus dari alamat itu |
| K4 | Nama peserta demo #1 "Seftia Della" (data bawaan frontend sejak P5) akan ikut masuk database | Dipertahankan apa adanya, kecuali pemilik ingin diganti |
| K5 | Koleksi yang tidak pernah disimpan (data bawaan) | Ikut dimigrasi sebagai data bawaan yang ditandai di laporan (perilaku alat M1) |
| R1 | Pengerjaan berubah besar (kunci di server, token Menjodohkan/Ordering) | Dikerjakan & diuji paling teliti (Tahap 5); pratinjau staf dipertahankan |
| R2 | Getter sinkron vs API async | Cache per halaman + fungsi simpan async (bukan rewrite) |
| R3 | Status berbasis tanggal (jadwal pertemuan) | Sekarang dari jam server, bukan jam browser. Aturan sama |
| R4 | ID kuis & TO berubah setelah migrasi (digabung ke tabel `evaluasi`) | Tidak berpengaruh, karena semua tautan dibentuk dari data API |
| R5 | Pengujian browser | Chrome headless + CDP (sudah dipakai sebelumnya). Browser Playwright terpasang, paket npm-nya belum |

---

## Tahap 2 — Fondasi Integrasi & Autentikasi

Dikerjakan 10 Desember 2026. Keputusan pemilik K1: password demo dihapus dari kode dan panel akun demo dihilangkan; login sepenuhnya lewat backend.

### 2.1 Perubahan file

| File | Perubahan |
| --- | --- |
| `assets/js/api.js` | **BARU.** Lapisan API tunggal `DelLearnApi`. Isinya:<br>• alamat API dihitung dari lokasi file (`…/backend/public`);<br>• cookie session same-origin;<br>• token CSRF di memori, diambil otomatis sebelum POST/PUT/DELETE pertama dan diambil ulang sekali bila ditolak;<br>• hasil selalu `{ ok, status, data, pesan, errors }` (galat jaringan / respons rusak pun berpesan jelas);<br>• 401 diteruskan ke `sesiBerakhir()`;<br>• `urlBerkas()` untuk unduhan berizin;<br>• memasang tanda `dl-memuat` |
| `assets/js/script.js` §10–11 | • `AKUN_DEMO` (termasuk password) dihapus;<br>• `getCurrentUser()` membaca `penggunaAktif` dari server;<br>• fungsi baru `muatSesi()` (`GET /auth/me`);<br>• `login()` async (`POST /auth/login`; galat `email` server dipetakan ke kolom `identitas`);<br>• `logout()` async (`POST /auth/logout`; bila gagal tidak dianggap keluar);<br>• fungsi baru `sesiBerakhir()` (401 → login + pesan);<br>• form login menolak klik ganda dan menampilkan pesan sesi berakhir / server mati;<br>• handler tombol demo dihapus |
| `assets/js/script.js` §9 (inisialisasi) | • `migrasiData()` **tidak lagi dijalankan otomatis** (data lama di browser tidak diubah);<br>• urutan baru: cek session server → `jagaHalaman()` → `init()`;<br>• server tidak dapat dihubungi → pesan + tombol **Coba Lagi** (halaman login tetap dapat dipakai);<br>• `pageshow` (tombol Back) memeriksa session ke server;<br>• tanda memuat selalu dilepas walau `init()` gagal |
| `assets/css/style.css` | • gaya panel demo dihapus;<br>• `html.dl-memuat .content` disembunyikan selama session diperiksa, dengan kotak "Memuat…" (tidak di halaman login);<br>• `.btn[aria-busy="true"]` untuk tombol yang menunggu server.<br>Tombol disabled lain tidak diubah tampilannya |
| `pages/login.html` | Panel akun demo dihapus. Catatan "simulasi" diganti "Akun dibuat oleh Admin DelLearn. Hubungi Admin bila belum memiliki akun atau lupa password." Desain lain sama |
| 34 file HTML (`index.html`, `layout.html`, `pages/*.html`) | + `<script src="…/assets/js/api.js"></script>` tepat sebelum `script.js` |

`dellearn.auth.v1` & `bacaSession()` tetap ada, tetapi hanya dibaca fungsi migrasi lama (`migrasiPesertaDemo`) untuk alat ekspor. Tidak ada endpoint, tabel, atau konfigurasi server yang diubah.

### 2.2 Kondisi sementara (sampai Tahap 3–5)

- **Login, session, role, dan proteksi halaman** sudah dari server.
- **Data halaman** masih dibaca dengan cara lama, yaitu data bawaan di memori bila LocalStorage kosong. Bagian ini dipindah ke API di Tahap 3–5.
- Database masih kosong (belum ada akun), jadi **belum ada yang dapat login** sampai akun dibuat setelah migrasi (Tahap 6).
- Jangan membuat akun dengan `buat_akun.php` sebelum migrasi: alat impor mensyaratkan tabel `users` kosong.

### 2.3 Pengujian

Uji browser nyata dilakukan di Chrome headless lewat CDP terhadap Apache XAMPP (`http://localhost/dellearn`), dengan profil browser sementara.
- Akun & data uji sementara (`@uji.invalid`, password acak) dibuat di awal lalu dihapus di akhir.
- File password sementara dan file session uji juga dihapus.
- Skrip uji berada di folder scratchpad (di luar repository).

| Bagian | Uji | Hasil |
| --- | --- | --- |
| A — Halaman login (panel & password demo hilang, form utuh) | 4 | lulus |
| B — Validasi kolom kosong, password salah, email tak terdaftar (pesan sama), format salah (galat server di kolom), tanpa session | 5 | lulus |
| C — Akses tanpa login (5 halaman → login) | 5 | lulus |
| D — Admin: login, klik ganda (1 permintaan), header, session tidak di localStorage, cookie HttpOnly, refresh, tolak halaman Peserta, 21 halaman tanpa galat JS, logout mengakhiri session server | 14 | lulus |
| E — Pengajar: login dengan username, menu, tolak halaman Admin & Peserta, 9 halaman tanpa galat JS, CSRF rusak diulang otomatis, POST tanpa token ditolak | 9 | lulus |
| F — Peserta: login, header, 3 halaman staf ditolak, 10 halaman tanpa galat JS, login page → dashboard | 8 | lulus |
| G — Akun dinonaktifkan saat halaman terbuka → 401 → login + pesan; akun tidak aktif tidak dapat login | 3 | lulus |
| H — Server tidak dapat dihubungi (diblokir lewat CDP): pesan + Coba Lagi; login tetap dapat dipakai; pulih kembali | 3 | lulus |
| I — LocalStorage tidak ditulis; IndexedDB `dellearn.files` tidak dibuat | 2 | lulus |
| Pembersihan data uji | 1 | lulus |
| **Total** | **53 + 1** | **54 lulus, 0 gagal** (dua kali run) |

Pemeriksaan tambahan:
- **Kontrol negatif:** galat JavaScript yang sengaja dilempar tertangkap oleh pengumpul galat uji, jadi hasil "tanpa galat JS" dapat dipercaya.
- **Tangkapan layar login** 1280 px & 375 px: desain sama, hanya panel demo yang hilang; tanpa overflow horizontal.
- **Regresi backend lewat Apache:** `uji_api` 39/0, `uji_auth` 65/0, `uji_keamanan` 73/0.
- **Kondisi akhir:**
  - database kosong (hanya bank soal 600/1.920, trigger 10);
  - `backend/storage` hanya berisi `rahasia/kunci_pengerjaan.key`. Dua file session anonim dari run pertama dihapus; runner kini menghapus session uji otomatis.

**Belum diuji di Tahap 2:**
- Cache Back/Forward (`pageshow` dengan `persisted`) tidak dapat dipicu andal di Chrome headless. Logikanya sama dengan pemuatan biasa (`muatSesi()` → `jagaHalaman()`).
- Batas idle session server tidak ditunggu sungguhan. Perilaku 401-nya diuji lewat akun yang dinonaktifkan, yang menghasilkan respons yang sama.

---

## Tahap 3 — Integrasi Fitur Admin

Selesai 10 Desember 2026. Skema database tidak diubah dan tidak ada endpoint baru. Format respons diambil langsung dari kode backend.

### 3.1 Perubahan file

| File | Perubahan |
| --- | --- |
| `assets/js/script.js` | Bagian baru **2B. DATA DARI SERVER** (cache `dataServer`, pemuat per halaman, pembantu kirim & galat). Getter yang ada (`getKoleksi`, `getKelasTersimpan`, `getAllKelas`, `hariIni`, `getBarisRekap`) membaca cache server di halaman terhubung. Simpan/hapus di Data Kelas, Form Kelas, Data Pengajar, Data Peserta, dan Pertemuan kini memanggil API. Bukan rewrite: fungsi render, modal, tabel, validasi, dan notifikasi lama tetap dipakai. |

Tidak ada perubahan HTML/CSS. Desain, struktur halaman, modal, tabel, dan validasi tetap sama.

### 3.2 Cara kerja "mode server"

1. Setelah `jagaHalaman()` memastikan login & role, `muatDataHalaman(page)` mengambil data halaman dari API ke cache `dataServer`.
2. Fungsi render lama membaca cache itu lewat getter yang sama, jadi tampilan tidak berubah.
3. Setiap tambah/edit/hapus: kirim ke API → muat ulang data terkait dari server → render ulang. Tombol dikunci selama permintaan berjalan (cegah klik ganda).
4. Galat validasi dari server (422) ditampilkan di kolom form yang sesuai; galat lain di alert form atau notifikasi yang sudah ada.
5. Di halaman terhubung, penulisan LocalStorage **ditolak** (`writeStorage`/`writeKoleksi` melempar galat), sehingga data tidak tersimpan ganda di browser.
6. Bila data gagal dimuat, halaman menampilkan pesan + Coba Lagi (dari Tahap 2), bukan data bawaan.

### 3.3 Halaman & endpoint

| Halaman | Data dibaca | Operasi |
| --- | --- | --- |
| Dashboard Admin | `GET /dashboard` (statistik, kelas, TO mendatang, distribusi modul) | — |
| Data Kelas | `GET /mapel`, `GET /kelas` | Hapus `DELETE /kelas/{id}`; dampak di modal dihitung dari `/kelas/{id}/pertemuan`, `/modul`, `/tugas`, `/evaluasi`, `/rekap-nilai`; cari & filter |
| Form Kelas | `GET /mapel`, `/kelas`, `/pengajar` | `POST /kelas`, `PUT /kelas/{id}` |
| Data Pengajar | `GET /mapel`, `/kelas`, `/pengajar` | `POST /pengajar`, `PUT /pengajar/{id}`, `DELETE /pengajar/{id}` (409 bila masih mengajar); detail, cari, filter |
| Data Peserta | `GET /kelas`, `/peserta` | `POST /peserta`, `PUT /peserta/{id}`, `DELETE /peserta/{id}`; detail, cari, filter |
| Pertemuan | `GET /kelas`, `/evaluasi`, `/modul`, `/tugas`, `/kelas/{id}/pertemuan` | `POST /kelas/{id}/pertemuan`, `PUT /pertemuan/{id}`, `PUT /pertemuan/{id}/akses` (buka manual / kembali otomatis), `DELETE /pertemuan/{id}` |
| Detail Kelas | `GET /kelas`, `/kelas/{id}/peserta`, `/kelas/{id}/pertemuan`, `/evaluasi`, `/modul`, `/tugas`, `/rekap-nilai` (per kelas), `/pengajar/{id}` | — |
| Rekap Nilai | `GET /kelas`, `/rekap-nilai` | Cari & filter, ekspor CSV, cetak (dari data server) |

Daftar mata pelajaran di form & filter diambil dari `GET /mapel`. "Hari ini" untuk status pertemuan memakai tanggal server.

**Fondasi bersama:** Pertemuan, Detail Kelas, dan Rekap Nilai juga dibuka oleh Pengajar. Karena memakai halaman dan kode yang sama, untuk Pengajar halaman ini pun ikut membaca dari server (backend membatasi ke kelas miliknya). Ini diuji (bagian "umum"). Halaman Pengajar & Peserta lain tidak diubah.

### 3.4 Perubahan teks

Modal hapus kelas kini menghitung dampak dari data server dan menambah satu kalimat: *"Nilai dan hasil pengerjaan peserta di kelas ini tidak ditampilkan lagi, tetapi tetap tersimpan sebagai riwayat."* Ini sesuai aturan soft delete yang sudah disetujui di backend.

### 3.5 Kondisi sementara (sampai Tahap 4–5)

- Halaman yang belum terhubung (Modul, Tugas, Kuis, TO PTS/PAS, Evaluasi, Kelola Soal, Pemantauan, Pengumpulan, dashboard & halaman Pengajar/Peserta lain) masih memakai data lokal/bawaan seperti sebelumnya.
- Tautan dari halaman terhubung (mis. "Terkait" di Pertemuan) membawa id server ke halaman yang belum terhubung, sehingga isinya belum cocok sampai Tahap 4.
- Database masih kosong; tidak ada akun permanen.

### 3.6 Keputusan pemilik: pemindahan pertemuan

Form edit Pertemuan di frontend lama mengizinkan **memindahkan pertemuan ke kelas lain**. Backend (`PUT /pertemuan/{id}`) tidak mendukung pemindahan kelas.

**Diputuskan pemilik (11 Desember 2026): (a) tetap dikunci saat edit.** Saat menambah pertemuan, kelas tetap dapat dipilih. Saat mengedit, pilihan kelas tidak dapat diubah. Endpoint dan skema database tidak diubah.

### 3.7 Pengujian

Uji browser nyata di Chrome headless (CDP) terhadap Apache XAMPP. Akun & data uji sementara dibuat lewat API di awal lalu dihapus di akhir (56 baris). File session uji juga dihapus.

| Bagian | Isi | Hasil |
| --- | --- | --- |
| kelas | Daftar dari server (data bawaan tidak tampil), cari, filter, tambah/edit (galat validasi server di kolom, kapasitas < peserta, data tetap saat gagal), klik ganda = 1 permintaan, gagal muat → pesan + Coba Lagi, modal hapus dengan dampak dari server, hapus lunak di database | 33/0 |
| dashboard | Statistik, tingkat, pengajar aktif, TO mendatang, distribusi modul cocok dengan `GET /dashboard` | 14/0 |
| pengajar | Tambah/edit/hapus, kode dari server, galat server di kolom, klik ganda, tolak nonaktif/hapus saat masih mengajar (termasuk 409 dari server saat data layar basi), detail, cari & filter, ekspor CSV | 21/0 |
| peserta | Tambah/edit/hapus, NIS dari server, pindah kelas (riwayat "Keluar"/"Aktif"), tolak kelas penuh, "Belum ada kelas", detail, filter `?kelas=`, ekspor CSV | 20/0 |
| detail | Detail kelas: data per kelas dari API, pengajar, peserta, pertemuan + status tanggal server, ringkas materi, nilai, tautan ber-ID server, ID tidak ada | 10/0 |
| rekap | Nilai 80/70/60/50 → nilai akhir & status sesuai server, filter, cari, CSV | 10/0 |
| pertemuan | Tambah/edit/hapus, buka manual & kembali otomatis, status memakai tanggal server, kelas terkunci saat edit, konten terkait dilepas (bukan dihapus), pertemuan sudah dihapus pihak lain → pesan server | 20/0 |
| umum | 15 halaman Admin tanpa gagal muat & galat JS; Pengajar di Pertemuan/Detail Kelas/Rekap Nilai (hanya kelasnya) dan ditolak di halaman Admin; hapus kelas berisi peserta → keanggotaan "Keluar", nilai & konten tetap sebagai riwayat | 15/0 |
| **Total** | Termasuk 4 pemeriksaan runner: login Admin, persiapan konten uji, tidak ada kunci `dellearn.*` di LocalStorage, tanpa galat JS | **145 lulus, 0 gagal** (dua kali run) |

Pemeriksaan tambahan:
- **Mode lokal** (halaman belum terhubung) diuji di sandbox Node: data bawaan, validasi kapasitas, tanggal perangkat, rekap lokal, dan tidak ada penulisan LocalStorage saat membaca — 7/0.
- **Tahap 2 diulang:** 54/0.
- **Regresi backend M1–M7 lewat Apache:** `uji_database` 65/0, `cek_koneksi` berhasil, `uji_api` 39/0, `uji_auth` 65/0, `uji_keamanan` 73/0, `uji_master` 158/0, `uji_materi` 104/0, `uji_evaluasi` 162/0, `uji_tugas` 83/0, `uji_laporan` 79/0 — **828 lulus, 0 gagal**.
- **Kondisi akhir:** database kembali ke kondisi awal (mapel 5, bank soal 600/1.920, trigger 10, tidak ada data `UJI`/`@uji.invalid`). `backend/storage` hanya berisi `rahasia/kunci_pengerjaan.key`.

**Belum diuji di Tahap 3** (dibawa ke pengujian akhir M8, Tahap 7):
- Cetak rekap (dialog cetak tidak dapat dipakai di headless; data yang dicetak sama dengan tabel yang diuji).
- Paginasi dengan lebih dari 10 baris data server (data uji kecil). Logika paginasi tidak berubah.

---

## Tahap 4 — Integrasi Fitur Pengajar

Selesai 11 Desember 2026. **Skema database dan kontrak API tidak diubah; tidak ada endpoint baru.** Format request/response diperiksa langsung di kode backend (`EvaluasiService`, `PengerjaanService`, `ModulService`, `TugasService`, `BerkasService`, `SoalAturan`, `AktivitasAturan`).

### 4.1 Perubahan file

| File | Perubahan |
| --- | --- |
| `assets/js/script.js` | Hanya file ini. Fungsi lama diberi cabang `modeServer()`; render, modal, tabel, validasi, navigasi, dan pesan lama tetap dipakai. Tidak ada rewrite. Rincian di 4.2–4.4. |

Tidak ada perubahan HTML/CSS. Satu teks petunjuk diganti lewat JavaScript hanya di mode server (lihat 4.5).

### 4.2 Halaman & endpoint

| Halaman (Pengajar; dipakai juga Admin) | Data dibaca | Operasi |
| --- | --- | --- |
| Dashboard Pengajar | `GET /dashboard` (kelas diampu, statistik, pertemuan mendatang, aktivitas terbaru), `GET /kelas`, pertemuan | — |
| Kelas diampu, Detail Kelas, Pertemuan, Rekap Nilai | (Tahap 3, dibatasi server ke kelas yang diampu) | sama dengan Tahap 3 |
| Modul | `GET /kelas`, `/modul`, pertemuan | `POST /berkas` (`modul_pdf` ≤ 10 MB / `modul_gambar` ≤ 500 KB) **saat disimpan** → `POST/PUT /modul` (`fileId`, `gambarId`); `DELETE /modul/{id}`; buka/unduh lewat `GET /berkas/{id}` berizin |
| Tugas | `GET /kelas`, `/tugas`, pertemuan | `POST /berkas` (`tugas_soal`) → `POST/PUT /tugas` (`fileSoalId`: tidak dikirim = tetap, `null` = dilepas); `DELETE /tugas/{id}` |
| Pengumpulan Tugas | `GET /tugas/{id}/pengumpulan` | `PUT /pengumpulan/{id}/nilai` (nilai & feedback); unduh lampiran lewat `/berkas/{id}?unduh=1` |
| Pretest / Aktivitas / Latihan (`evaluasi.html`) | `GET /evaluasi?jenis=…` + `GET /evaluasi/{id}` tiap item (soal, kunci, konten) | `POST/PUT /evaluasi`, `DELETE /evaluasi/{id}` (hapus lunak), `PUT /evaluasi/{id}/urutan`; gambar kartu `POST /berkas` (`aktivitas_gambar`) |
| Kuis | `GET /evaluasi?jenis=kuis` + detail | `POST/PUT /evaluasi` (jenis kuis), `DELETE /evaluasi/{id}` |
| TO PTS / PAS | `GET /evaluasi?jenis=tryout` + detail | Pengajar: lihat jadwal & kelola soal. Admin: `POST/PUT/DELETE /tryout` |
| Kelola Soal | `GET /evaluasi/{id}` | `PUT /evaluasi/{id}/soal` (seluruh daftar, **dengan ID soal**) |
| Pemantauan | `GET /evaluasi/{id}` + `/evaluasi/{id}/pemantauan`; `GET /modul/{id}` + `/modul/{id}/progres`; `GET /tugas/{id}/pengumpulan` | Detail jawaban: `GET /percobaan/{id}` (saat "Lihat Detail" dibuka); nilai tugas `PUT /pengumpulan/{id}/nilai` |
| Pratinjau `kerjakan.html` / `aktivitas.html` (staf) | `GET /evaluasi/{id}` (+ daftar aktivitas sepertemuan) | tidak ada — hasil pratinjau tidak disimpan. Untuk Peserta kedua halaman ini **belum** terhubung (Tahap 5) |

### 4.3 ID soal & versi soal (perbaikan temuan `normalisasiSoal`)

**Masalah:** `normalisasiSoal()` hanya mengembalikan `tipe, teks, opsi, kunci, pembahasan, ref`, sehingga `id` soal dari server hilang. Bila daftar dikirim tanpa ID ke `PUT /evaluasi/{id}/soal`, server menganggap **setiap** soal sebagai soal baru: setiap edit akan membuat ulang semua soal, dan soal lama dibereskan.

**Perbaikan (tanpa mengubah aturan bisnis, API, atau skema):**
- `normalisasiSoal()` **tidak diubah** (dipakai banyak tempat: validasi, penilaian lokal, salinan hasil).
- Fungsi baru `soalDenganId(s)` = `normalisasiSoal(s)` + `id` bila ada. Dipakai saat mengirim soal ke server.
- `ubahSoalItem()` membawa ID soal yang diedit. Tambah/hapus/geser memakai salinan daftar yang masih membawa ID.
- Editor soal **tantangan kilat** (aktivitas) menyimpan ID soal di `data-soal-id`, sehingga ikut terkirim saat form aktivitas disimpan.
- `simpanSoalItem()` di mode server memanggil `PUT /evaluasi/{id}/soal`. Validasi lokal tetap jalan dulu; aturan akhir di server. Pemanggilnya (`simpanFormSoal`, hapus, geser) kini menunggu hasil (`await`), dengan tombol dikunci selama permintaan berjalan.

**Aturan server yang dipakai apa adanya:**
- Soal yang tidak berubah dipakai ulang (ID sama).
- Soal yang berubah diubah di tempat **hanya** bila belum pernah dijawab, milik kelas, dan tidak dipakai item lain. Selain itu dibuat **versi baru** (`induk_id` → soal lama), sehingga jawaban & nilai lama tetap menunjuk soal lama.
- Soal tanpa ID = soal baru. Soal yang dibuang dibereskan.
- TO yang soalnya masih bawaan bank: soal bank dikirim dengan ID-nya. Soal yang tidak diubah tetap memakai soal bank; soal yang diubah menjadi versi baru milik kelas.

Terbukti di browser (4.7): edit soal belum dijawab → ID sama; edit soal yang sudah dijawab → versi baru dengan `induk_id` benar, jawaban peserta tetap pada soal lama; geser → hanya urutan berubah; hapus → baris dibereskan; tambah → ID baru; TO disusun → 9 soal bank dipakai ulang + 1 versi baru; tantangan diedit → 3 ID tetap.

### 4.4 Rincian teknis lain

- **Pemuat baru:** `evaluasiHalaman`, `kuisLengkap`, `toLengkap` (daftar + detail tiap item), `evaluasiItem` (satu item `?id=`), `aktivitasPratinjau`, `pemantauan`. Item yang tidak ada atau bukan kelas Pengajar (403/404) → tampilan "tidak ditemukan" yang sudah ada.
- **`petakanEvaluasiServer()`:**
  - TO yang belum disusun: soal bawaan dari server disimpan di `soalBank`, sehingga label "masih diambil otomatis dari kumpulan soal bawaan" tetap benar.
  - Kartu Pilih Gambar: gambar unggahan ditampilkan lewat URL berizin `/berkas/{id}`.
- **Gambar kartu aktivitas:**
  - Gambar baru diunggah **saat aktivitas disimpan** (bukan saat dipilih), sehingga membatalkan form tidak meninggalkan berkas yatim.
  - Gambar lama dikirim kembali sebagai `gambarId` (tidak diunggah ulang). Emoji tetap `gambar`.
- **Pemantauan:**
  - Status, nilai, dan ringkasan dihitung server.
  - Jawaban/kunci per peserta diambil `GET /percobaan/{id}` saat detail dibuka, lalu diubah ke bentuk tampilan lama (`reviewSoalHtml`).
  - Aktivitas berbutir memakai rincian yang sudah dihitung server.
- **Pratinjau staf** di `kerjakan.html`/`aktivitas.html` memakai data server hanya untuk Admin/Pengajar (`HALAMAN_SERVER_STAF`). Peserta tetap mode lama sampai Tahap 5.
- **Dashboard:** pemuat dashboard tidak lagi menimpa daftar kelas untuk Pengajar (sebelumnya berisiko bentrok dengan pemuat `kelas`).

### 4.5 Perubahan teks (mohon ditinjau)

| Tempat | Sebelum | Sesudah (mode server saja) | Alasan |
| --- | --- | --- | --- |
| Modal hapus Pretest/Aktivitas/Latihan | "… hasil pengerjaan peserta ikut dihapus." | "… hasil pengerjaan peserta tetap tersimpan sebagai riwayat nilai." | Backend menghapus lunak; hasil tidak dihapus. Teks lama akan menyesatkan |
| Petunjuk file PDF modul | "PDF maks. 1 MB disimpan di browser … (tidak diunggah ke server)." | "PDF maks. 10 MB diunggah ke server saat modul disimpan, lalu dapat dibuka peserta kelas ini." | Batas & tempat penyimpanan mengikuti backend |
| Galat ukuran file modul | "Ukuran PDF maksimal 1 MB agar dapat disimpan dan dibuka peserta." / batas gambar dengan alasan penyimpanan browser | "Ukuran file maksimal 10 MB." / "Ukuran gambar maksimal 500 KB." | Batas backend |
| Pesan simpan modul PDF | "… tersimpan di browser …" | "… tersimpan di server dan dapat dibuka peserta." | Sesuai kenyataan |

### 4.6 Kondisi sementara (sampai Tahap 5)

- Halaman Peserta (dashboard, kelas/pertemuan/modul/tugas/aktivitas/latihan/kuis/TO saya, pengerjaan, nilai saya) masih mode lama. Dalam uji, pengerjaan peserta dibuat lewat API peserta sungguhan, bukan halaman Peserta.
- Database masih kosong; tidak ada akun permanen. Migrasi LocalStorage/IndexedDB belum dijalankan.

### 4.7 Pengujian

Uji browser nyata: Chrome headless (CDP) terhadap Apache XAMPP. Playwright tidak dipakai karena paket npm-nya belum terpasang; CDP sudah menjalankan Chrome yang sama.

Data uji sementara:
- 2 pengajar, 2 kelas, 2 peserta, dan 1 admin uji (`@uji.invalid`);
- konten dibuat lewat UI;
- pengerjaan dibuat lewat API peserta.

Semuanya dihapus permanen di akhir (177 baris), termasuk baris `berkas` dan isi file unggahan di `backend/storage`. File session uji juga dihapus.

| Bagian | Isi | Hasil |
| --- | --- | --- |
| siap | Admin: 3 pertemuan & 2 TO; Pengajar 2: pretest, tugas (berkas), modul di kelas kedua; login Pengajar | 3/0 |
| dashboard | `GET /dashboard`, hanya kelas yang diampu, pertemuan dari server | 3/0 |
| soal | Tambah pretest → Kelola Soal; 5 soal lewat UI; **ID soal tetap** saat edit/geser; hapus membereskan soal; tambah = ID baru; edit tidak mengirim soal; peserta mengerjakan → edit = **versi baru** (`induk_id`), jawaban lama utuh; hapus saat Aktif ditolak; pratinjau memakai soal terbaru & tidak membuat percobaan | 19/0 |
| latihan | Tambah (target 5), "Soal: 1 / 5", Aktif dengan soal kurang ditolak server, hapus lunak | 4/0 |
| aktivitas | Benar/Salah; Pilih Gambar dengan unggahan (`aktivitas_gambar`); edit tanpa unggah ulang; urutan `PUT …/urutan`; pratinjau memuat gambar berizin; tantangan diedit → 3 ID soal tetap | 7/0 |
| modul | Petunjuk server; PDF diunggah & tercatat; unduh `?unduh=1` (attachment, `%PDF`); Tulis Materi + gambar; edit tanpa unggah ulang; modul kelas lain tidak tampil | 6/0 |
| tugas | Dokumentasi soal diunggah; peserta mengumpulkan; daftar pengumpulan hanya kelasnya; nilai 150 ditolak; nilai 88 + feedback tersimpan; dokumentasi dilepas (`null`) | 8/0 |
| kuis | Buat → Kelola Soal; batas Jumlah Soal; edit (Aktif, 20 menit) tanpa mengubah soal; peserta mengerjakan | 4/0 |
| to | Hanya TO kelasnya; tanpa tombol tambah; soal bank tampil + info; disusun (9 ID bank dipakai ulang + 1 versi baru); `PUT /tryout` oleh Pengajar → 403 | 6/0 |
| pantau | Pretest (ringkasan, detail jawaban & kunci lewat `/percobaan/{id}`), kuis, modul (progres), aktivitas (belum → selesai, rincian 3 butir + kunci), tugas (dinilai 88 → diperbarui 91 dari pemantauan) | 12/0 |
| hapus | Hapus kuis (percobaan tetap), teks modal hapus "tetap tersimpan sebagai riwayat", hapus modul, hapus tugas (pengumpulan & nilai tetap) | 4/0 |
| kelas | Detail kelas diampu (peserta tampil); kelas lain tidak; Pertemuan & Rekap hanya kelasnya | 4/0 |
| isolasi | Kelola Soal/Pemantauan/pratinjau item kelas lain → "tidak ditemukan"; berkas & gambar kelas lain → 403; API ubah soal/pemantauan kelas lain → 403; Pengajar 2 tidak melihat konten Pengajar 1 | 8/0 |
| mobile | 9 halaman Pengajar di 390×844 tanpa geser horizontal | 1/0 |
| toadmin | Admin lewat UI: tambah TO PAS, edit, TO PAS kedua di kelas sama ditolak, hapus | 4/0 |
| umum | Tidak ada kunci `dellearn.*` di LocalStorage; tanpa galat JavaScript | 2/0 |
| **Total** | | **95 lulus, 0 gagal** |

Pemeriksaan tambahan:
- **Tahap 3 diulang:** 145/0.
- **Tahap 2 diulang:** 54/0. Satu pemeriksaan uji disesuaikan: halaman `?id=1` kini memuat dari server, dan ID 1 tidak ada → 404 yang ditangani halaman ("tidak ditemukan"). Log jaringan "Failed to load resource … 404" tidak dihitung sebagai galat JavaScript (aturan yang sama dengan uji Tahap 3/4). Galat lain tetap dihitung.
- **Mode lokal** (sandbox Node): 7/0.
- **Regresi backend M1–M7 lewat Apache: 828 lulus, 0 gagal.**
  - Pada run pertama, satu pemeriksaan waktu di `uji_keamanan` gagal: selisih median 14,5 ms, batas 10 ms, saat beban uji berurutan.
  - Diulang sendiri: 73/0, selisih 0,4 ms. Backend tidak diubah di Tahap 4.
- **Kondisi akhir database:** mapel 5, bank soal 600/1.920, trigger 10, `berkas` 0, tidak ada data `UJI`/`@uji.invalid`.
- **Kondisi akhir storage:** `backend/storage` hanya berisi `rahasia/kunci_pengerjaan.key` dan folder kosong `uploads/2026/12`.

**Belum diuji di Tahap 4** (dibawa ke pengujian akhir M8):
- Unggah jawaban tugas berupa **file** oleh peserta (pengumpulan uji memakai metode ketik). Unduh file soal & PDF modul sudah diuji.
- Pengerjaan Latihan/Kuis/TO oleh peserta lewat halaman Peserta (Tahap 5). Monitoring kuis & pretest diuji dari percobaan API.
- Aktivitas tipe Menjodohkan, Kelompokkan, Urutkan, Susun Kalimat, Cari Kesalahan di editor & pemantauan. Kode jalurnya sama dengan Benar/Salah & Pilih Gambar yang diuji; format rincian server dibaca dari kode backend.
- Cetak & paginasi > 10 baris (sama dengan Tahap 3).
- Browser selain Chrome.

---

## Tahap 5 — Integrasi Fitur Peserta

Selesai 11 Desember 2026, **disetujui pemilik**. Keputusan: "Lihat Jawaban" aktivitas tetap menampilkan daftar jawaban benar dari server; tampilan papan versi LocalStorage tidak dikembalikan. Backend, schema database, kontrak API, HTML, dan CSS tidak diubah. Tidak ada endpoint baru.

### 5.1 Perubahan file

| File | Perubahan |
| --- | --- |
| `assets/js/script.js` | Satu-satunya file yang diubah. Pemuat data Peserta, cabang server di fungsi status/kunci/pengerjaan, dan fungsi baru untuk percobaan, aktivitas, modul, tugas, Nilai Saya, dan dashboard. `script.js` tidak ditulis ulang; tampilan lama dipakai kembali. |

### 5.2 Cara kerja

- **Data dimuat dari server, ditampilkan oleh kode lama.** Halaman Peserta memuat `/evaluasi`, `/modul`, dan `/tugas` (versi peserta), lalu memetakannya ke koleksi yang sudah dibaca halaman (`dataServer`, tidak ditulis ke LocalStorage). Status peserta (`hasil`, `progres`, `statusPeserta`, `pengumpulanSaya`) dibaca oleh cabang server di `statusItemPeserta`. Akibatnya tabel, kartu, dan langkah pertemuan tampil sama seperti sebelumnya.
- **Kunci alur & jadwal dari server.** Di mode server, `cekKunciPeserta` membaca `akses` dari server (`jadwal`, `terkunci`, `alasanKunci`, `bolehMulai`). Tampilan hanya mengikuti; server tetap menolak `mulai`, `jawaban`, `progres`, dan `kumpul` yang tidak berhak (403/409).
- **Pengerjaan (Pretest, Latihan, Kuis, TO)**: memakai mekanisme percobaan M5.
  - `POST /evaluasi/{id}/mulai` membuat atau melanjutkan percobaan.
  - Setiap pilihan langsung dikirim `PUT /percobaan/{id}/jawaban`, berurutan dalam antrean. Tampilan diperbarui dulu, lalu dikembalikan bila server menolak.
  - `POST /percobaan/{id}/selesai` menunggu antrean simpan selesai. Penilaian sepenuhnya dari server; kunci & pembahasan baru diterima setelah Selesai.
  - **Timer** dihitung dari `sisaDetik` server dan diselaraskan ulang di setiap simpan.
  - **Refresh**: halaman memuat percobaan aktif/terakhir lewat `GET /percobaan/{id}`, sehingga jawaban tersimpan pulih.
  - Bila waktu habis saat halaman ditutup tetapi masih dalam toleransi server (30 detik), halaman langsung mengirim otomatis. Lewat dari itu, server sudah menutup percobaan dan halaman menampilkan Selesai + Lihat Hasil.
  - Sekali kerja / boleh diulang mengikuti M5 per jenis (latihan diulang, nilai terbaik dari server).
- **Aktivitas Interaktif (8 tipe)**:
  - Isi aktivitas datang dari percobaan server: diacak server dan tanpa kunci. Isi ini diubah ke bentuk `konten` yang dibaca papan permainan lama (`AKT_RENDER`), sehingga tampilan tiap tipe sama.
  - "Periksa" mengirim jawaban ke `POST /percobaan/{id}/selesai`. Tanda benar/salah, skor, dan penjelasan diambil dari `rincian` server; frontend tidak menilai.
  - "Coba Lagi" memulai percobaan baru. "Mulai Tantangan" (Mini Challenge) memanggil `mulai` lagi agar waktu server dihitung sejak tombol ditekan.
- **Modul**:
  - Membuka modul mencatat "Sedang dipelajari"; "Tandai Selesai" mengirim `PUT /modul/{id}/progres`.
  - PDF dan gambar dibuka lewat `/berkas/{id}` yang diperiksa haknya; unduhan memakai `?unduh=1`.
- **Tugas**:
  - Peserta memilih satu cara: ketik atau upload. File diunggah dulu ke `POST /tugas/{id}/berkas`, lalu dikumpulkan dengan `POST /tugas/{id}/kumpul`. Kirim ulang tanpa mengganti file memakai file sebelumnya.
  - Galat server (mis. teks < 10 karakter) tampil di kolomnya. Status terlambat, nilai, dan feedback berasal dari server. Setelah dinilai, form disembunyikan dan server menolak kiriman baru (409).
- **Nilai Saya & Dashboard**: diisi langsung dari `GET /nilai-saya` dan `GET /dashboard` versi peserta. Frontend tidak menghitung nilai.

### 5.3 Halaman & endpoint

| Halaman | Endpoint |
| --- | --- |
| Dashboard Peserta | `GET /dashboard`, `/kelas`, `/peserta`, `/kelas/{id}/pertemuan` |
| Kelas Saya, Pertemuan Saya | `/kelas`, `/peserta`, `/evaluasi`, `/modul`, `/tugas`, `/kelas/{id}/pertemuan`, `GET /pertemuan/{id}/alur` (kalimat langkah berikutnya) |
| Modul Saya, Baca Modul | + `PUT /modul/{id}/progres`, `GET /berkas/{id}` |
| Aktivitas/Latihan/Kuis Saya | `/evaluasi` (status `hasil`, `akses`) |
| TO PTS/PAS Saya | + `GET /tryout/{id}` (riwayat) |
| Kerjakan | `GET /evaluasi/{id}`, `GET /percobaan/{id}`, `POST /evaluasi/{id}/mulai`, `PUT /percobaan/{id}/jawaban`, `POST /percobaan/{id}/selesai` |
| Aktivitas | `GET /evaluasi?jenis=aktivitas&pertemuanId=`, `GET /evaluasi/{id}`, `GET /percobaan/{id}`, `mulai`, `selesai` |
| Tugas Saya | `/tugas`, `POST /tugas/{id}/berkas`, `POST /tugas/{id}/kumpul`, `GET /berkas/{id}` |
| Nilai Saya | `GET /nilai-saya` |

### 5.4 Perbedaan perilaku (mohon ditinjau)

| Bagian | Sebelumnya (lokal) | Sekarang (server) | Alasan |
| --- | --- | --- | --- |
| Membuka item terkunci lewat URL | Dialihkan ke langkah yang harus dikerjakan | Dialihkan ke halaman **Pertemuan** dengan alasan dari server | Server mengirim alasan, bukan alamat langkah |
| "Lihat Jawaban" aktivitas | Papan diisi jawaban benar | Daftar jawaban benar dari `rincian` server di kotak feedback | Kunci hanya ada di rincian server; papan tidak diberi kunci |
| Mini Challenge | Timer mulai di browser | Waktu server dimulai ulang saat "Mulai Tantangan" ditekan | Batas waktu dijaga server |
| Waktu habis saat halaman ditutup | Hasil dihitung saat dibuka | ≤ 30 detik: dikirim otomatis saat dibuka. Lebih lama: server sudah menutup percobaan, halaman menampilkan Selesai + Lihat Hasil | Aturan toleransi M5 |

Tidak ada teks tampilan yang diubah selain pesan di atas. Pesan sukses dan galat memakai kalimat lama.

### 5.5 Pengujian

Uji browser nyata: Chrome headless (CDP) terhadap Apache XAMPP. Playwright tidak dipakai karena belum terpasang.

Data uji sementara (`UJI`/`@uji.invalid`):
- 2 pengajar, 2 kelas, 2 peserta;
- 5 pertemuan;
- konten lewat API pengajar/admin: pretest, latihan, 2 kuis, 2 modul (1 PDF), 8 aktivitas (1 dengan gambar unggahan), 3 tugas (ketik, upload dengan deadline lewat, keduanya + file soal), 1 TO PTS, serta konten kelas kedua.

Semuanya dihapus permanen di akhir (319 baris), termasuk baris `berkas`, isi file di `backend/storage`, dan file session uji.

| Bagian | Isi | Hasil |
| --- | --- | --- |
| siap | Pertemuan & konten uji dibuat | 3/0 |
| daftar | Dashboard sama dengan `GET /dashboard`; Kelas Saya & Pertemuan hanya kelasnya; Modul terkunci sebelum Pretest; Aktivitas Saya 8; Kuis "Belum Dimulai" & "Terkunci"; TO PTS (10 soal, 30 menit) | 10/0 |
| kunci | Modul & kuis terkunci lewat URL → dialihkan dengan alasan; pertemuan Belum Dimulai → alasan jadwal; server menolak `mulai` (403) | 4/0 |
| pretest | Percobaan di server; tanpa kunci selama dikerjakan; timer ≈10:00 dari server; 2 jawaban tersimpan di database; refresh → "Lanjutkan", jawaban pulih; skor 20 dari server sama di tampilan & database; langkah berikutnya dari alur server; pembahasan setelah selesai; mulai lagi 409, ubah jawaban 409, kirim ulang tidak mengubah skor | 14/0 |
| modul | Progres "Sedang dipelajari" → "Selesai" di server; isi tertulis; PDF dimuat & diunduh (attachment) | 7/0 |
| latihan | Terbuka setelah modul; 100 lalu 20, nilai terbaik tetap 100; 2 percobaan di database | 6/0 |
| kuis | Timer ≈05:00; nilai 100 dari server; tidak dapat diulang; "Seluruh langkah selesai" | 5/0 |
| to | Mulai butuh persetujuan; 10 soal, ≈30:00; waktu server habis (dalam toleransi) → dikirim otomatis saat dibuka; ubah jawaban setelah selesai 409 | 4/0 |
| aktivitas | 8 tipe: isi tanpa kunci, jawaban benar → "Benar!" & skor 100 di server; Benar/Salah lewat klik: 1 salah → "Coba lagi", skor 67, tanda salah & penjelasan; Lihat Jawaban; Coba Lagi; ringkasan (terbaik 100, 2 percobaan); gambar unggahan tampil; Mini Challenge lewat klik; langkah pertemuan semua selesai | 20/0 |
| tugas | Teks < 10 karakter ditolak server; kumpul teks; perbarui (tetap 1 baris); .txt ditolak; PDF diunggah & ditandai terlambat; tautan file jawaban; file soal tampil; "keduanya" lewat upload gambar; dinilai pengajar 88 → nilai & feedback tampil, form disembunyikan, kirim ulang 409 | 15/0 |
| nilai | Nilai Saya sama dengan `GET /nilai-saya` (tugas 88, kuis 100, riwayat 3); dashboard diperbarui; pertemuan 1 selesai 🎉 | 6/0 |
| isolasi | API evaluasi/percobaan/tugas/modul kelas lain → 403; berkas kelas lain → 403; Kerjakan/Aktivitas/Tugas item lain → "tidak ditemukan"/tidak tampil; daftar API hanya kelasnya; percobaan peserta 2 tidak tersentuh; peserta 2 tidak melihat data peserta 1 | 9/0 |
| mobile | 10 halaman Peserta di 390×844 tanpa geser horizontal; mengerjakan latihan & aktivitas Kelompokkan | 3/0 |
| umum | Tidak ada kunci `dellearn.*` di LocalStorage; tanpa galat JavaScript; tanpa galat jaringan selain penolakan yang disengaja | 3/0 |
| **Total** | | **109 lulus, 0 gagal** |

Pemeriksaan tambahan:
- **Tahap 4 diulang:** 95/0. **Tahap 3:** 145/0. **Tahap 2:** 54/0. **Mode lokal:** 7/0.
- **Regresi backend M1–M7 lewat Apache: 828 lulus, 0 gagal.**
- **Kondisi akhir database:** mapel 5, bank soal 600/1.920, trigger 10, `berkas` 0, `percobaan` 0, `pengumpulan_tugas` 0, tidak ada akun `@uji.invalid`.
- **Kondisi akhir storage:** `backend/storage` hanya berisi `rahasia/kunci_pengerjaan.key` (selain session XAMPP yang sudah ada).
- Alat bantu uji `m8_data.php` mendapat perintah `mundurkan`, yang hanya memundurkan waktu mulai percobaan milik akun `@uji.invalid` untuk menguji waktu habis. Alat ini berada di folder sementara, bukan di proyek.

**Belum diuji di Tahap 5** (dibawa ke pengujian akhir M8):
- Waktu habis **melewati** toleransi 30 detik (server menutup sendiri → halaman menampilkan Selesai). Jalur kodenya sama dengan "sudah selesai".
- Mini Challenge yang waktunya habis sebelum semua soal terjawab.
- Refresh di tengah aktivitas sebelum "Periksa" (jawaban aktivitas baru dikirim saat diperiksa, sesuai kontrak M5).
- Pertemuan berstatus **Selesai** (mode baca saja) dan tugas yang sudah ditutup.
- TO PAS (jalurnya sama dengan TO PTS yang diuji).
- File tugas > 10 MB (ditolak backend; diuji di M6).
- Browser selain Chrome.

---

## Tahap 6a — Audit Validasi & Persiapan Migrasi (11 Desember 2026)

Keputusan pemilik yang dipakai:

- Sumber migrasi adalah Chrome Profile 1. Chrome Default hanya arsip backup.
- Data bawaan ditandai `data_awal` tanpa mengubah isi maupun relasi.
- `kuis.v1`, `tugas.v1`, `banksoal.v1`, dan PNG IndexedDB hanya disimpan di backup, tidak dimigrasi.
- Akun dibuat setelah migrasi dan tidak ikut impor.

Migrasi sungguhan **belum** dijalankan.

### Validasi yang sudah ada (diaudit, tidak diubah)

| Data | Aturan backend (penentu akhir) |
| --- | --- |
| Email peserta/pengajar | Wajib, format `a@b.c` tanpa spasi, ≤ 191, unik (tanpa beda huruf besar/kecil) |
| NIP | Opsional, 18 digit (spasi boleh), ≤ 25, unik |
| NIS | Dibuat server (urut, dikunci), nilai kiriman klien diabaikan |
| Password | Login: wajib, ≤ 1024 byte. `buat_akun.php`: ≥ 8 |
| Kapasitas kelas | Wajib, bulat, > 0, ≤ 65535, ≥ jumlah peserta terdaftar; kelas penuh menolak peserta baru |
| Nilai tugas | Bulat 0–100; feedback ≤ 500 |
| Durasi, jumlah soal, target | Kuis 5–180 menit; TO 30–240 menit; jumlah soal kuis 1–100; TO 10–100 soal; latihan 5–50 soal; nomor pertemuan 1–30 |
| Tanggal & waktu | `YYYY-MM-DD` dengan `checkdate`, `HH:MM` 00:00–23:59; deadline ≥ tanggal pertemuan; TO ≥ pertemuan terakhir |
| Upload | Whitelist ekstensi per tujuan; ukuran (10 MB / gambar 500 KB); isi file dicek (`%PDF-`, `getimagesize` + finfo, DOCX tanpa makro); nama file disaring; disimpan dengan nama acak |
| Relasi ID | Kelas, pengajar (Aktif), pertemuan di kelas yang sama, berkas, soal, dan opsi harus ada dan sesuai |
| Hak akses | Role diperiksa sebelum isi (contoh: pengajar mengirim nama tidak sah tetap 403); pengampu hanya kelasnya |
| Teks lain | Panjang min/maks semua judul, deskripsi, isi, keterangan, dan catatan |

### Validasi yang diperbaiki

| Masalah | Perbaikan |
| --- | --- |
| Nama peserta/pengajar menerima angka & simbol (`Della123`, `Della@#$`) | Pola `^\p{L}[\p{L}\p{M} .'’-]*$` (diawali huruf; huruf termasuk beraksen, spasi, titik, apostrof, tanda hubung). Pesan: *"Nama hanya boleh berisi huruf, spasi, titik (.), apostrof ('), dan tanda hubung (-)."* Backend: `Masukan::POLA_NAMA_ORANG` dipakai `PesertaService` & `PengajarService`. Frontend: `POLA_NAMA_ORANG` dipakai `validatePeserta` & `validatePengajar`. Urutan pesan lama (wajib → min 3 → maks 100) tetap |
| Frontend peserta tidak membatasi 100 karakter (backend sudah) | `validatePeserta` & `validatePengajar` kini maks. 100 |
| `buat_akun.php` tanpa aturan nama/username, password > 72 byte terpotong diam-diam oleh bcrypt | Nama dirapikan + pola yang sama + maks. 100; email ≤ 191; username seperti aturan login (`a-z0-9._-`, 3–50); password maks. 72 byte. Skrip **tidak dijalankan** |

Semua nama di data browser (85 peserta, 4 pengajar) lolos pola baru. Fixture uji M3 (`backend/tests/uji_master.php`) yang memakai angka di nama (`UJI Guru g1`) diganti huruf (`UJI Guru gb`) tanpa mengubah hal yang diuji.

### Penanda `data_awal` (tanpa perubahan skema)

- `lengkapi-ekspor.js` menjalankan `script.js` kedua kali dengan localStorage kosong (= data bawaan). Record yang id dan **seluruh isinya** sama persis dengan data bawaan dicatat di `identikBawaan`.
- `import_localstorage.php` memberi `sumber = 'data_awal'` bila koleksinya tidak tersimpan atau record identik dengan data bawaan. Selain itu `migrasi`. Hanya kolom `sumber` yang terpengaruh.
- File ekspor lama tanpa `identikBawaan` tetap memakai aturan lama.
- Hasil Profile 1:

| Tabel | `data_awal` | `migrasi` |
| --- | ---: | ---: |
| nilai | 85 | 0 |
| percobaan | 1.409 | 7 |
| pengumpulan_tugas | 149 | 1 |

  Total `data_awal` 1.558, sama dengan jumlah hasil `awal=true`.
- Tabel lain **tidak punya kolom `sumber`**. Record identik bawaan dari Profile 1, hanya dilaporkan:

| Koleksi | Identik / total |
| --- | ---: |
| kelas | 5/5 |
| peserta | 85/85 |
| pengajar | 4/4 |
| pertemuan | 60/60 |
| modul | 25/25 |
| tugas | 25/25 |
| kuis | 25/26 |
| TO | 10/10 |
| evaluasi | 150/152 |
| progres modul | 0/1 |

  Menandainya perlu keputusan pemilik (lihat di bawah).
- Dry-run ulang:
  - 2.044 record → 4.471 baris;
  - 9.177/9.177 relasi;
  - 0 duplikat/CHECK/trigger/kolom gagal;
  - penghitung tulis sesi 0;
  - snapshot checksum, AUTO_INCREMENT, trigger, dan storage sama sebelum/sesudah.
- `--execute` ditolak (exit 4).

### Pengujian (11 Desember 2026, berurutan)

| Uji | Hasil |
| --- | --- |
| Validasi API langsung (scratchpad `uji_validasi.php`): nama sah/tidak sah POST & PUT, nama angka/array JSON, email, NIP, kapasitas, relasi ID, pertemuan/kuis/TO, login, hak akses, tanpa bocor detail internal, data uji dibersihkan | 82/0 |
| Validator frontend di `script.js` asli (`uji_validasi_fe.js`): nama sah/tidak sah, pesan sama dengan backend, nama data bawaan lolos | 36/0 |
| Regresi M1–M7 (`regresi.ps1`) | 828/0 |
| M8 Tahap 2 / 3 / 4 / mode lokal | 54/0, 145/0, 95/0, 7/0 |
| M8 Tahap 5 | 109/0. Run pertama gagal di persiapan pertemuan (0/2). Pesan API tidak tercatat dan pembuatan pertemuan tidak memakai nama orang. Dua run berikutnya 109/0 |

Database bersih setelah uji:

- `mata_pelajaran` 5, soal 600, `opsi_jawaban` 1.920;
- trigger 10, berkas 0;
- users, peserta, pengajar, dan kelas masing-masing 0;
- storage hanya file kunci.

### Belum selesai / perlu keputusan

1. **Penanda `data_awal` untuk tabel tanpa kolom `sumber`** (kelas, peserta, pengajar, pertemuan, modul, tugas, evaluasi, progres modul). Pilihan:
   - **(a)** cukup tiga tabel yang sudah punya kolom (sekarang);
   - **(b)** catat id-nya di `migrasi_peta_id` tanpa perubahan skema;
   - **(c)** tambah kolom `sumber` (perubahan skema).
2. **Field telepon** tidak ada di skema, API, maupun form. Menambahkannya = perubahan skema & kontrak API.
3. **Persetujuan migrasi sungguhan** (membuka `EKSEKUSI_DIIZINKAN`).
4. Uji lanjutan di Tahap 7: pesan galat nama di form browser (tampilan), dan nama dengan huruf non-Latin lain.

> **Pembaruan:** butir 1–2 diputuskan di Tahap 6b/6c (kolom `sumber` di 9 tabel; telepon tidak ditambah). Butir 3 masih menunggu persetujuan — persiapannya selesai di Tahap 6d.

## Tahap 6d — Persiapan Akhir Migrasi (11 Desember 2026)

Rincian lengkap: `docs/M8-MIGRATION-PREFLIGHT.md`. Tahap ini hanya pemeriksaan, backup, simulasi, dan dokumentasi; tidak ada data migrasi yang masuk ke `dellearn_db`.

- **Audit ulang** file `ekspor/dellearn-lengkap-profile1-20261211.json` (SHA-256 `9d6c0157…cb31c399`): 52/0.
- **Backup** `ekspor/dellearn_db-backup-sebelum-migrasi-6d-20261211.sql` (SHA-256 `0702e9c0…5ca4c860`): lulus uji pulih ke database sementara.
- **Normalisasi waktu:** tepat 20 hasil kuis data awal; ID-nya dikunci di importer (`NORMALISASI_WAKTU_DISETUJUI`).
- **Importer diperkuat** (`import_localstorage.php` saja):
  - `--execute` hanya menerima file dengan hash yang disetujui;
  - kunci satu proses;
  - menolak sisa file storage;
  - gerbang eksekusi untuk data dilewati, relasi hilang, file hilang, dan normalisasi di luar persetujuan;
  - laporan lebih rinci.
- **Dry-run:** 2.044 → 4.471 baris, 9.177/9.177 relasi, 0 masalah, 0 penulisan, snapshot identik.
- **Uji:** 29/0 perlindungan importer, 13/0 alat dry-run, 28/0 `sumber`, 828/0 M1–M7, M8 54/145/95/109, mode lokal 7/0, validasi 82/0 + 36/0.
- **Belum:** migrasi sungguhan dan pembuatan akun (menunggu persetujuan eksplisit pemilik).

## Tahap 6e — Migrasi Data Sungguhan (11 Desember 2026)

Rincian lengkap: `docs/M8-MIGRATION-EXECUTION.md`. Dijalankan **satu kali** pukul 15.24 WIB atas persetujuan pemilik. Kode keluar 0, transaksi di-commit. `EKSEKUSI_DIIZINKAN` dikembalikan ke `false` sesaat setelahnya, dan file importer identik dengan sebelum eksekusi.

- **Sebelum eksekusi:**
  - ruang drive C: cukup (123 GB kosong, kebutuhan < 2 MB);
  - hash file sumber cocok, audit 52/0, dry-run lulus;
  - database sama dengan kondisi akhir 6d;
  - backup `ekspor/dellearn_db-backup-tepat-sebelum-6e-20261211.sql` lulus uji pulih.
- **Hasil:**
  - 2.044 record → 4.471 baris (per tabel sama dengan dry-run);
  - 9.177 relasi, 0 rujukan yatim;
  - 10 file di `backend/storage/uploads/migrasi/` (ukuran & SHA-256 cocok);
  - tepat 20 normalisasi `selesai = mulai`;
  - penanda `data_awal` 2.132 / `migrasi` 32 / `manual` 0;
  - struktur database tidak berubah.
- **Integritas** (hanya baca, tanpa regresi yang membuat data):
  - verifikasi terhadap sumber 36/0;
  - `v_rekap_nilai` = rekap aplikasi lama 85/85;
  - smoke test HTTP GET dan halaman login di Chrome.
- **Belum:** akun pengguna (tahap berikutnya), uji unduh berkas dengan login, Tahap 7.
