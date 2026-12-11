-- =====================================================================
-- DelLearn — Schema database MySQL/MariaDB (Milestone 1 Backend)
-- ---------------------------------------------------------------------
-- Target  : MariaDB 10.4+ (XAMPP) / MySQL 8.0+
-- Engine  : InnoDB, utf8mb4 / utf8mb4_unicode_ci
-- Sumber  : struktur data aktual di assets/js/script.js (koleksi localStorage
--           dellearn.*.v1/v2 & IndexedDB dellearn.files). Lihat docs/DATABASE-DESIGN.md.
--
-- AMAN dijalankan pada server yang sudah berisi database lain:
--   * TIDAK ada DROP DATABASE / DROP TABLE / TRUNCATE di file ini.
--   * CREATE TABLE sengaja TANPA "IF NOT EXISTS": bila tabel sudah ada, eksekusi
--     berhenti dengan error (tidak menimpa dan tidak diam-diam melewati tabel lama).
--
-- Cara pakai (database kosong):
--   C:\xampp\mysql\bin\mysql.exe -u root -p < database\schema.sql
-- Lalu seed: database\seeds\001_mata_pelajaran.sql, 002_bank_soal.sql
--
-- Waktu disimpan sebagai DATETIME waktu lokal WIB (Asia/Jakarta), sama dengan
-- format waktu lama di frontend ("YYYY-MM-DDTHH:MM:SS" tanpa zona).
-- =====================================================================

CREATE DATABASE IF NOT EXISTS dellearn_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE dellearn_db;

SET NAMES utf8mb4;

-- =====================================================================
-- 1. PENGGUNA
-- =====================================================================

-- Akun login (pengganti AKUN_DEMO di script.js). Password HANYA disimpan sebagai
-- hasil password_hash() (bcrypt/argon2) — tidak pernah teks biasa.
CREATE TABLE users (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username        VARCHAR(50)  NULL COMMENT 'ID Pengguna (login boleh pakai email atau ID, seperti cariAkun())',
    email           VARCHAR(191) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL COMMENT 'Hasil password_hash(); bukan password asli',
    role            ENUM('admin','pengajar','peserta') NOT NULL,
    nama            VARCHAR(100) NOT NULL,
    status          ENUM('Aktif','Nonaktif') NOT NULL DEFAULT 'Aktif',
    wajib_ganti_password TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = password awal; semua API diblokir sampai password diganti (perubahan 003)',
    login_terakhir  DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_role (role),
    CONSTRAINT chk_users_hash CHECK (CHAR_LENGTH(password_hash) >= 50)
)ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Akun login semua role';

-- Pembatas percobaan login gagal (T-1, perubahan 003). Kunci = SHA-256 (tidak ada email, username, IP,
-- atau password dalam teks biasa). jenis: akun (ID akun yang ada), identitas (email/ID tidak terdaftar), ip.
-- Data sementara: baris lama dibersihkan otomatis; boleh dikosongkan kapan saja tanpa merusak data lain.
CREATE TABLE login_percobaan (
    jenis           ENUM('akun','identitas','ip') NOT NULL,
    kunci           CHAR(64) NOT NULL COMMENT 'SHA-256 hex dari jenis + nilai',
    gagal           SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Jumlah gagal dalam jendela waktu',
    mulai_pada      DATETIME NOT NULL COMMENT 'Awal jendela hitungan',
    terkunci_sampai DATETIME NULL,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (jenis, kunci),
    KEY idx_login_percobaan_waktu (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Pembatas login gagal (sementara, tanpa data pribadi teks biasa)';

-- Referensi 5 mata pelajaran (MAPEL_OPTIONS)
CREATE TABLE mata_pelajaran (
    id          TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    kode        CHAR(1)     NOT NULL COMMENT 'M/B/I/S/D — dipakai membentuk kode kelas',
    nama        VARCHAR(50) NOT NULL,
    ikon        VARCHAR(30) NULL,
    urutan      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mapel_kode (kode),
    UNIQUE KEY uq_mapel_nama (nama)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data pengajar (koleksi dellearn.pengajar.v1)
CREATE TABLE pengajar (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id             INT UNSIGNED NULL COMMENT 'Akun login pengajar (boleh belum punya akun)',
    kode                VARCHAR(10)  NOT NULL COMMENT 'PGJ-001, ...',
    nama                VARCHAR(100) NOT NULL,
    gelar               VARCHAR(20)  NULL,
    nip                 VARCHAR(25)  NULL COMMENT 'Disimpan seperti diketik (boleh berspasi)',
    nip_angka           VARCHAR(25)  AS (REPLACE(nip, ' ', '')) STORED,
    email               VARCHAR(191) NOT NULL,
    mata_pelajaran_id   TINYINT UNSIGNED NOT NULL,
    status              ENUM('Aktif','Tidak Aktif') NOT NULL DEFAULT 'Aktif',
    sumber              ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME NULL,
    aktif_unik          TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED COMMENT '1 = belum dihapus (untuk unik + soft delete)',
    PRIMARY KEY (id),
    UNIQUE KEY uq_pengajar_user (user_id),
    UNIQUE KEY uq_pengajar_kode (kode),
    UNIQUE KEY uq_pengajar_email (email, aktif_unik),
    UNIQUE KEY uq_pengajar_nip (nip_angka, aktif_unik),
    UNIQUE KEY uq_pengajar_nama (nama, aktif_unik),
    KEY idx_pengajar_mapel (mata_pelajaran_id),
    CONSTRAINT fk_pengajar_user  FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_pengajar_mapel FOREIGN KEY (mata_pelajaran_id) REFERENCES mata_pelajaran (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_pengajar_nip CHECK (nip IS NULL OR REPLACE(nip, ' ', '') REGEXP '^[0-9]{18}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data peserta (koleksi dellearn.peserta.v1). Kelas peserta → tabel kelas_peserta.
CREATE TABLE peserta (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED NULL COMMENT 'Akun login peserta (boleh belum punya akun)',
    nis         VARCHAR(20)  NOT NULL,
    nama        VARCHAR(100) NOT NULL,
    email       VARCHAR(191) NOT NULL,
    sekolah     VARCHAR(60)  NULL COMMENT 'Asal sekolah',
    gender      ENUM('Laki-laki','Perempuan') NULL COMMENT 'Opsional; tidak ditebak dari nama',
    status      ENUM('Aktif','Tidak Aktif') NOT NULL DEFAULT 'Aktif',
    sumber      ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at  DATETIME NULL,
    aktif_unik  TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_peserta_user (user_id),
    UNIQUE KEY uq_peserta_nis (nis),
    UNIQUE KEY uq_peserta_email (email, aktif_unik),
    KEY idx_peserta_nama (nama),
    CONSTRAINT fk_peserta_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 2. MANAJEMEN KELAS
-- =====================================================================

-- Kelas bimbel (koleksi dellearn.kelas.v1). Satu kelas = satu mapel, satu pengajar.
CREATE TABLE kelas (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kode                VARCHAR(10)  NOT NULL COMMENT 'Kode mapel + tingkat, mis. M8 (tidak harus unik)',
    nama                VARCHAR(100) NOT NULL,
    mata_pelajaran_id   TINYINT UNSIGNED NOT NULL,
    tingkat             TINYINT UNSIGNED NOT NULL COMMENT '7/8/9 (frontend: "SMP Kelas 8")',
    keterangan          VARCHAR(255) NULL,
    pengajar_id         INT UNSIGNED NULL COMMENT 'NULL = Belum ditentukan',
    kapasitas           SMALLINT UNSIGNED NOT NULL,
    status              ENUM('Aktif','Tidak Aktif') NOT NULL DEFAULT 'Aktif',
    sumber              ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME NULL,
    aktif_unik          TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kelas_nama (nama, aktif_unik),
    KEY idx_kelas_mapel (mata_pelajaran_id),
    KEY idx_kelas_pengajar (pengajar_id),
    KEY idx_kelas_status (status),
    CONSTRAINT fk_kelas_mapel    FOREIGN KEY (mata_pelajaran_id) REFERENCES mata_pelajaran (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    -- Pengajar yang masih mengampu kelas tidak boleh dihapus (deletePengajar())
    CONSTRAINT fk_kelas_pengajar FOREIGN KEY (pengajar_id) REFERENCES pengajar (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_kelas_tingkat   CHECK (tingkat BETWEEN 7 AND 9),
    CONSTRAINT chk_kelas_kapasitas CHECK (kapasitas > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Keanggotaan peserta di kelas + riwayat pindah kelas.
-- Aturan aktual: satu peserta hanya di SATU kelas aktif (peserta.kelasId), tetapi
-- nilai/hasil kelas lama tetap disimpan saat pindah kelas → riwayat status 'Keluar'.
CREATE TABLE kelas_peserta (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kelas_id        INT UNSIGNED NOT NULL,
    peserta_id      INT UNSIGNED NOT NULL,
    status          ENUM('Aktif','Keluar') NOT NULL DEFAULT 'Aktif',
    bergabung_pada  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    keluar_pada     DATETIME NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    aktif_peserta   INT UNSIGNED AS (IF(status = 'Aktif', peserta_id, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_kp_satu_kelas_aktif (aktif_peserta),
    KEY idx_kp_kelas_status (kelas_id, status),
    KEY idx_kp_peserta (peserta_id),
    CONSTRAINT fk_kp_kelas   FOREIGN KEY (kelas_id)   REFERENCES kelas (id)   ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_kp_peserta FOREIGN KEY (peserta_id) REFERENCES peserta (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_kp_keluar CHECK (
        (status = 'Aktif' AND keluar_pada IS NULL)
        OR (status = 'Keluar' AND (keluar_pada IS NULL OR keluar_pada >= bergabung_pada))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pertemuan (koleksi dellearn.pertemuan.v1). 12 pertemuan/kelas; TO PTS/PAS BUKAN pertemuan.
-- tanggal = jadwal mulai pertemuan; status hanya dipakai bila mode_akses = 'manual' (override).
CREATE TABLE pertemuan (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kelas_id        INT UNSIGNED NOT NULL,
    nomor           TINYINT UNSIGNED NOT NULL,
    judul           VARCHAR(150) NOT NULL,
    tanggal         DATE NOT NULL,
    status          ENUM('Belum Dimulai','Berjalan','Selesai') NOT NULL DEFAULT 'Belum Dimulai',
    mode_akses      ENUM('otomatis','manual') NOT NULL DEFAULT 'otomatis',
    komponen_siap   SET('pretest','modul','aktivitas','latihan','kuis') NOT NULL DEFAULT '' COMMENT 'Komponen yang sudah dicentang siap',
    sumber          ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME NULL,
    aktif_unik      TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pertemuan_nomor (kelas_id, nomor, aktif_unik),
    KEY idx_pertemuan_tanggal (kelas_id, tanggal),
    CONSTRAINT fk_pertemuan_kelas FOREIGN KEY (kelas_id) REFERENCES kelas (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_pertemuan_nomor CHECK (nomor BETWEEN 1 AND 30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 3. FILE & MATERI
-- =====================================================================

-- Metadata semua file (PDF modul, gambar materi/aktivitas, dokumentasi soal tugas,
-- file jawaban peserta). Isi file disimpan di disk (backend/storage/uploads), BUKAN di DB.
CREATE TABLE berkas (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nama_asli       VARCHAR(255) NOT NULL,
    path_simpan     VARCHAR(500) NULL COMMENT 'Relatif terhadap folder storage; NULL = hanya metadata (isi file tidak pernah tersimpan)',
    mime            VARCHAR(100) NULL,
    ukuran          INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'byte',
    sha256          CHAR(64) NULL,
    sumber          ENUM('upload','migrasi_localstorage','migrasi_indexeddb','migrasi_metadata','aset_bawaan') NOT NULL DEFAULT 'upload'
                    COMMENT 'aset_bawaan = disalin dari assets/pdf (PDF contoh data awal)',
    legacy_file_id  VARCHAR(40) NULL COMMENT 'Kunci IndexedDB lama (dellearn.files)',
    diunggah_oleh   INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_berkas_path (path_simpan),
    KEY idx_berkas_legacy (legacy_file_id),
    KEY idx_berkas_sha (sha256),
    CONSTRAINT fk_berkas_user FOREIGN KEY (diunggah_oleh) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Modul pembelajaran (koleksi dellearn.modul.v1)
CREATE TABLE modul (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kelas_id        INT UNSIGNED NOT NULL,
    pertemuan_id    INT UNSIGNED NULL COMMENT 'NULL = dilepas dari pertemuan (pertemuan dihapus)',
    judul           VARCHAR(100) NOT NULL,
    deskripsi       VARCHAR(300) NOT NULL,
    format          ENUM('Tulis Materi','Upload PDF') NOT NULL,
    isi             MEDIUMTEXT NULL COMMENT 'Materi tertulis (Tulis Materi)',
    contoh          TEXT NULL,
    rangkuman       TEXT NULL,
    status          ENUM('Aktif','Draft') NOT NULL DEFAULT 'Draft',
    urutan          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    dibuat_oleh     INT UNSIGNED NULL,
    sumber          ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME NULL,
    aktif_unik      TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_modul_judul (kelas_id, judul, aktif_unik),
    KEY idx_modul_pertemuan (pertemuan_id),
    CONSTRAINT fk_modul_kelas     FOREIGN KEY (kelas_id)     REFERENCES kelas (id)     ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_modul_pertemuan FOREIGN KEY (pertemuan_id) REFERENCES pertemuan (id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_modul_pembuat   FOREIGN KEY (dibuat_oleh)  REFERENCES users (id)     ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- File milik modul: PDF (Upload PDF) atau gambar pendukung + keterangan (Tulis Materi)
CREATE TABLE modul_file (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    modul_id    INT UNSIGNED NOT NULL,
    berkas_id   INT UNSIGNED NOT NULL,
    peran       ENUM('pdf','gambar') NOT NULL,
    keterangan  VARCHAR(150) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_modul_file_peran (modul_id, peran),
    KEY idx_modul_file_berkas (berkas_id),
    CONSTRAINT fk_mf_modul  FOREIGN KEY (modul_id)  REFERENCES modul (id)  ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_mf_berkas FOREIGN KEY (berkas_id) REFERENCES berkas (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 4. EVALUASI & SOAL
-- =====================================================================

-- Satu tabel untuk semua "wadah soal": Pretest, Aktivitas Interaktif, Latihan Soal
-- (dellearn.evaluasi.v1), Kuis (dellearn.kuis.v2), dan Try Out (dellearn.to.v1).
-- Data khusus TO ada di tabel tryout (subtipe).
CREATE TABLE evaluasi (
    id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kelas_id                INT UNSIGNED NOT NULL,
    pertemuan_id            INT UNSIGNED NULL COMMENT 'NULL untuk TO, atau bila pertemuannya dihapus',
    jenis                   ENUM('pretest','aktivitas','latihan','kuis','tryout') NOT NULL,
    judul                   VARCHAR(150) NOT NULL,
    instruksi               TEXT NULL,
    deskripsi               TEXT NULL,
    status                  ENUM('Draft','Aktif','Ditutup','Terjadwal','Selesai') NOT NULL DEFAULT 'Draft',
    durasi_menit            SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = tanpa batas waktu',
    target_soal             SMALLINT UNSIGNED NULL COMMENT 'Latihan: target; Kuis/TO: jumlah soal direncanakan',
    urutan                  SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Urutan aktivitas dalam pertemuan',
    aktivitas_tipe          ENUM('matching','drag_drop','ordering','true_false','image_selection','sentence_builder','find_error','challenge') NULL,
    aktivitas_pertanyaan    VARCHAR(255) NULL COMMENT 'Pertanyaan image_selection',
    durasi_detik            SMALLINT UNSIGNED NULL COMMENT 'Batas waktu Mini Challenge (30–300 detik)',
    boleh_diulang           TINYINT(1) AS (IF(jenis IN ('aktivitas','latihan'), 1, 0)) STORED COMMENT 'BOLEH_DIULANG di script.js',
    dibuat_oleh             INT UNSIGNED NULL,
    sumber                  ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at              DATETIME NULL,
    kuis_judul_unik         TINYINT AS (IF(jenis = 'kuis' AND deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_evaluasi_id_kelas (id, kelas_id),
    UNIQUE KEY uq_evaluasi_judul_kuis (kelas_id, judul, kuis_judul_unik),
    KEY idx_evaluasi_kelas_jenis (kelas_id, jenis, status),
    KEY idx_evaluasi_pertemuan (pertemuan_id, jenis, urutan),
    CONSTRAINT fk_evaluasi_kelas     FOREIGN KEY (kelas_id)     REFERENCES kelas (id)     ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_evaluasi_pertemuan FOREIGN KEY (pertemuan_id) REFERENCES pertemuan (id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_evaluasi_pembuat   FOREIGN KEY (dibuat_oleh)  REFERENCES users (id)     ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_evaluasi_status CHECK (
        (jenis IN ('pretest','aktivitas','latihan') AND status IN ('Draft','Aktif'))
        OR (jenis = 'kuis'   AND status IN ('Draft','Aktif','Ditutup'))
        OR (jenis = 'tryout' AND status IN ('Draft','Terjadwal','Selesai'))
    ),
    CONSTRAINT chk_evaluasi_tipe CHECK ((jenis = 'aktivitas') = (aktivitas_tipe IS NOT NULL)),
    CONSTRAINT chk_evaluasi_to_tanpa_pertemuan CHECK (jenis <> 'tryout' OR pertemuan_id IS NULL),
    CONSTRAINT chk_evaluasi_challenge CHECK (
        durasi_detik IS NULL OR (aktivitas_tipe = 'challenge' AND durasi_detik BETWEEN 30 AND 300)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Subtipe Try Out (TO PTS / TO PAS): event khusus per kelas, bukan pertemuan.
CREATE TABLE tryout (
    evaluasi_id         INT UNSIGNED NOT NULL,
    kelas_id            INT UNSIGNED NOT NULL,
    jenis               ENUM('PTS','PAS') NOT NULL,
    tanggal             DATE NOT NULL,
    waktu               TIME NOT NULL,
    dari_pertemuan      TINYINT UNSIGNED NOT NULL COMMENT 'Cakupan materi: PTS 1–6, PAS 7–12',
    sampai_pertemuan    TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (evaluasi_id),
    UNIQUE KEY uq_tryout_kelas_jenis (kelas_id, jenis),
    KEY idx_tryout_tanggal (tanggal),
    CONSTRAINT fk_tryout_evaluasi FOREIGN KEY (evaluasi_id, kelas_id) REFERENCES evaluasi (id, kelas_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT chk_tryout_cakupan CHECK (dari_pertemuan >= 1 AND dari_pertemuan <= sampai_pertemuan)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Soal (Pilihan Ganda, Benar/Salah, Menjodohkan). Dapat dipakai ulang di beberapa evaluasi
-- lewat evaluasi_soal. Soal yang SUDAH dijawab peserta tidak boleh diubah (trigger):
-- perubahan dibuat sebagai soal versi baru (induk_id → soal lama).
CREATE TABLE soal (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tipe                ENUM('pg','bs','jodoh') NOT NULL,
    teks                TEXT NOT NULL,
    pembahasan          TEXT NULL,
    mata_pelajaran_id   TINYINT UNSIGNED NULL COMMENT 'Diisi untuk soal bank',
    kelas_id            INT UNSIGNED NULL COMMENT 'Kelas pemilik (soal tulisan pengajar)',
    bank_pertemuan      TINYINT UNSIGNED NULL COMMENT 'Nomor pertemuan di bank soal (1–12)',
    ref_bank            VARCHAR(80) NULL COMMENT 'Ref bank lama, mis. "Matematika|1|pg|0"',
    induk_id            INT UNSIGNED NULL COMMENT 'Versi sebelumnya dari soal ini',
    hash_konten         CHAR(64) NULL COMMENT 'SHA-256 isi soal (deteksi duplikat)',
    dibuat_oleh         INT UNSIGNED NULL,
    sumber              ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at          DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_soal_bank (mata_pelajaran_id, bank_pertemuan),
    KEY idx_soal_kelas (kelas_id),
    KEY idx_soal_ref (ref_bank),
    KEY idx_soal_hash (hash_konten),
    KEY idx_soal_induk (induk_id),
    CONSTRAINT fk_soal_mapel   FOREIGN KEY (mata_pelajaran_id) REFERENCES mata_pelajaran (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_soal_kelas   FOREIGN KEY (kelas_id)  REFERENCES kelas (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_soal_induk   FOREIGN KEY (induk_id)  REFERENCES soal (id)  ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_soal_pembuat FOREIGN KEY (dibuat_oleh) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_soal_teks CHECK (CHAR_LENGTH(teks) BETWEEN 1 AND 1000),
    CONSTRAINT chk_soal_bank_pertemuan CHECK (bank_pertemuan IS NULL OR bank_pertemuan BETWEEN 1 AND 12)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pilihan jawaban. pg: 2–4 opsi, tepat satu is_benar. bs: "Benar"/"Salah".
-- jodoh: satu baris = satu pasangan (teks_kiri ↔ teks), is_benar = 1.
-- is_benar = KUNCI JAWABAN → tidak boleh dikirim ke peserta sebelum pengerjaan selesai.
CREATE TABLE opsi_jawaban (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    soal_id     INT UNSIGNED NOT NULL,
    urutan      TINYINT UNSIGNED NOT NULL,
    teks        VARCHAR(300) NOT NULL,
    teks_kiri   VARCHAR(200) NULL COMMENT 'Pernyataan kiri (khusus jodoh)',
    is_benar    TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_opsi_urutan (soal_id, urutan),
    UNIQUE KEY uq_opsi_id_soal (id, soal_id),
    CONSTRAINT fk_opsi_soal FOREIGN KEY (soal_id) REFERENCES soal (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT chk_opsi_benar CHECK (is_benar IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Relasi banyak-ke-banyak evaluasi ↔ soal (termasuk soal TO; menggantikan "tryout_soal")
CREATE TABLE evaluasi_soal (
    evaluasi_id INT UNSIGNED NOT NULL,
    soal_id     INT UNSIGNED NOT NULL,
    urutan      SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (evaluasi_id, soal_id),
    KEY idx_es_urutan (evaluasi_id, urutan),
    KEY idx_es_soal (soal_id),
    CONSTRAINT fk_es_evaluasi FOREIGN KEY (evaluasi_id) REFERENCES evaluasi (id) ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_es_soal     FOREIGN KEY (soal_id)     REFERENCES soal (id)     ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- Konten Aktivitas Interaktif (8 tipe; challenge memakai soal lewat evaluasi_soal) ----

-- Kelompok untuk tipe drag_drop (konten.kategori)
CREATE TABLE aktivitas_kategori (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    evaluasi_id INT UNSIGNED NOT NULL,
    urutan      TINYINT UNSIGNED NOT NULL,
    nama        VARCHAR(120) NOT NULL,
    deleted_at  DATETIME NULL,
    aktif_unik  TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ak_urutan (evaluasi_id, urutan, aktif_unik),
    CONSTRAINT fk_ak_evaluasi FOREIGN KEY (evaluasi_id) REFERENCES evaluasi (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu butir yang dinilai dalam aktivitas. Arti kolom per tipe:
--   matching         : teks = kiri,  teks_pasangan = kanan
--   drag_drop        : teks = kartu, kategori_id = kelompok yang benar
--   ordering         : teks = langkah, urutan = posisi benar
--   true_false       : teks = pernyataan, kunci_benar, penjelasan
--   image_selection  : teks = label, gambar (emoji) / gambar_berkas_id, kunci_benar
--   sentence_builder : teks = kalimat target (+ kata pengecoh di aktivitas_opsi)
--   find_error       : teks_pasangan = koreksi benar, penjelasan (+ bagian & pengecoh di aktivitas_opsi)
-- Butir yang sudah dijawab tidak boleh diubah (trigger): perubahan = soft delete + butir baru.
CREATE TABLE aktivitas_item (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    evaluasi_id         INT UNSIGNED NOT NULL,
    urutan              TINYINT UNSIGNED NOT NULL,
    teks                VARCHAR(255) NULL,
    teks_pasangan       VARCHAR(255) NULL,
    kunci_benar         TINYINT(1) NULL,
    kategori_id         INT UNSIGNED NULL,
    gambar              VARCHAR(255) NULL COMMENT 'Emoji / teks gambar singkat',
    gambar_berkas_id    INT UNSIGNED NULL COMMENT 'Gambar unggahan',
    penjelasan          VARCHAR(255) NULL,
    deleted_at          DATETIME NULL,
    aktif_unik          TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ai_urutan (evaluasi_id, urutan, aktif_unik),
    KEY idx_ai_kategori (kategori_id),
    KEY idx_ai_berkas (gambar_berkas_id),
    CONSTRAINT fk_ai_evaluasi FOREIGN KEY (evaluasi_id)      REFERENCES evaluasi (id)           ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_ai_kategori FOREIGN KEY (kategori_id)      REFERENCES aktivitas_kategori (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ai_berkas   FOREIGN KEY (gambar_berkas_id) REFERENCES berkas (id)             ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pilihan milik satu butir:
--   find_error       : jenis 'bagian' (potongan teks; is_kunci = 1 untuk bagian yang salah)
--                      dan 'koreksi_pengecoh' (pilihan koreksi yang salah)
--   sentence_builder : jenis 'kata_pengecoh'
CREATE TABLE aktivitas_opsi (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    item_id     INT UNSIGNED NOT NULL,
    jenis       ENUM('bagian','koreksi_pengecoh','kata_pengecoh') NOT NULL,
    urutan      TINYINT UNSIGNED NOT NULL,
    teks        VARCHAR(255) NOT NULL,
    is_kunci    TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ao_urutan (item_id, jenis, urutan),
    CONSTRAINT fk_ao_item FOREIGN KEY (item_id) REFERENCES aktivitas_item (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT chk_ao_kunci CHECK (is_kunci IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 5. HASIL PENGERJAAN
-- =====================================================================

-- Setiap percobaan pengerjaan Pretest/Aktivitas/Latihan/Kuis/TO (satu baris per percobaan →
-- riwayat lengkap). Pretest, Kuis, TO hanya 1 percobaan (trigger); Aktivitas & Latihan boleh diulang.
-- kelas_id = kelas peserta SAAT mengerjakan (nilai tetap milik kelas itu walau peserta pindah).
CREATE TABLE percobaan (
    id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    evaluasi_id             INT UNSIGNED NOT NULL,
    peserta_id              INT UNSIGNED NOT NULL,
    kelas_id                INT UNSIGNED NOT NULL,
    percobaan_ke            SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    status                  ENUM('Sedang dikerjakan','Selesai') NOT NULL DEFAULT 'Sedang dikerjakan',
    mulai                   DATETIME NOT NULL,
    selesai                 DATETIME NULL,
    batas_menit             SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Batas waktu saat mulai (0 = tanpa batas)',
    durasi_detik            INT UNSIGNED NULL COMMENT 'Lama pengerjaan (aktivitas)',
    benar                   SMALLINT UNSIGNED NULL,
    salah                   SMALLINT UNSIGNED NULL,
    kosong                  SMALLINT UNSIGNED NULL,
    total                   SMALLINT UNSIGNED NULL,
    skor                    TINYINT UNSIGNED NULL COMMENT '0–100',
    skor_terbaik_warisan    TINYINT UNSIGNED NULL COMMENT 'Hanya dari migrasi: skor terbaik percobaan lama yang rinciannya tidak tersimpan',
    sumber                  ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    sedang_unik             TINYINT AS (IF(status = 'Sedang dikerjakan', 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_percobaan_ke (peserta_id, evaluasi_id, percobaan_ke),
    UNIQUE KEY uq_percobaan_satu_aktif (peserta_id, evaluasi_id, sedang_unik),
    KEY idx_percobaan_evaluasi (evaluasi_id, status),
    KEY idx_percobaan_kelas (kelas_id, peserta_id),
    CONSTRAINT fk_percobaan_evaluasi FOREIGN KEY (evaluasi_id) REFERENCES evaluasi (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_percobaan_peserta  FOREIGN KEY (peserta_id)  REFERENCES peserta (id)  ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_percobaan_kelas    FOREIGN KEY (kelas_id)    REFERENCES kelas (id)    ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_percobaan_skor    CHECK (skor IS NULL OR skor <= 100),
    CONSTRAINT chk_percobaan_warisan CHECK (skor_terbaik_warisan IS NULL OR skor_terbaik_warisan <= 100),
    CONSTRAINT chk_percobaan_waktu   CHECK (selesai IS NULL OR selesai >= mulai),
    CONSTRAINT chk_percobaan_selesai CHECK (status <> 'Selesai' OR selesai IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jawaban per soal dalam satu percobaan (pg/bs: satu baris per soal; jodoh: satu baris
-- per pernyataan kiri). Baris dibuat untuk semua soal saat percobaan dimulai, sehingga
-- susunan soal yang dikerjakan tetap tercatat walau evaluasi diubah kemudian.
CREATE TABLE jawaban_peserta (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    percobaan_id    INT UNSIGNED NOT NULL,
    soal_id         INT UNSIGNED NOT NULL,
    urutan          SMALLINT UNSIGNED NOT NULL COMMENT 'Nomor soal dalam percobaan',
    opsi_kiri_id    INT UNSIGNED NULL COMMENT 'jodoh: pernyataan kiri yang dijawab',
    opsi_id         INT UNSIGNED NULL COMMENT 'Pilihan peserta; NULL = kosong',
    is_benar        TINYINT(1) NULL COMMENT 'Diisi saat dinilai',
    dijawab_pada    DATETIME NULL,
    kiri_key        INT UNSIGNED AS (IFNULL(opsi_kiri_id, 0)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_jp_soal (percobaan_id, soal_id, kiri_key),
    KEY idx_jp_soal (soal_id),
    KEY idx_jp_opsi (opsi_id, soal_id),
    KEY idx_jp_kiri (opsi_kiri_id, soal_id),
    CONSTRAINT fk_jp_percobaan FOREIGN KEY (percobaan_id) REFERENCES percobaan (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_jp_soal      FOREIGN KEY (soal_id)      REFERENCES soal (id)      ON DELETE RESTRICT ON UPDATE CASCADE,
    -- Pilihan harus milik soal yang sama (FK komposit)
    CONSTRAINT fk_jp_opsi      FOREIGN KEY (opsi_id, soal_id)      REFERENCES opsi_jawaban (id, soal_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_jp_kiri      FOREIGN KEY (opsi_kiri_id, soal_id) REFERENCES opsi_jawaban (id, soal_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Jawaban per butir Aktivitas Interaktif (selain challenge). Kolom yang dipakai per tipe:
--   matching: jawaban_item_id (pasangan kanan yang dipilih) · drag_drop: jawaban_kategori_id
--   ordering: jawaban_posisi · true_false: jawaban_bool · image_selection: jawaban_bool (= dipilih)
--   sentence_builder: jawaban_teks (kata tersusun) · find_error: jawaban_opsi_id (bagian) + jawaban_teks (koreksi)
CREATE TABLE jawaban_aktivitas (
    id                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    percobaan_id            INT UNSIGNED NOT NULL,
    item_id                 INT UNSIGNED NOT NULL,
    jawaban_item_id         INT UNSIGNED NULL,
    jawaban_kategori_id     INT UNSIGNED NULL,
    jawaban_opsi_id         INT UNSIGNED NULL,
    jawaban_posisi          TINYINT UNSIGNED NULL,
    jawaban_bool            TINYINT(1) NULL,
    jawaban_teks            VARCHAR(500) NULL,
    is_benar                TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ja_item (percobaan_id, item_id),
    KEY idx_ja_item (item_id),
    KEY idx_ja_jawaban_item (jawaban_item_id),
    KEY idx_ja_kategori (jawaban_kategori_id),
    KEY idx_ja_opsi (jawaban_opsi_id),
    CONSTRAINT fk_ja_percobaan FOREIGN KEY (percobaan_id)        REFERENCES percobaan (id)          ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_ja_item      FOREIGN KEY (item_id)             REFERENCES aktivitas_item (id)     ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ja_jitem     FOREIGN KEY (jawaban_item_id)     REFERENCES aktivitas_item (id)     ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ja_kategori  FOREIGN KEY (jawaban_kategori_id) REFERENCES aktivitas_kategori (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ja_opsi      FOREIGN KEY (jawaban_opsi_id)     REFERENCES aktivitas_opsi (id)     ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Progres belajar modul (koleksi dellearn.progresmodul.v1)
CREATE TABLE progres_modul (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    peserta_id      INT UNSIGNED NOT NULL,
    modul_id        INT UNSIGNED NOT NULL,
    status          ENUM('Sedang dipelajari','Selesai') NOT NULL DEFAULT 'Sedang dipelajari',
    dibuka_pada     DATETIME NOT NULL,
    selesai_pada    DATETIME NULL,
    sumber          ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_progres (peserta_id, modul_id),
    KEY idx_progres_modul (modul_id, status),
    CONSTRAINT fk_progres_peserta FOREIGN KEY (peserta_id) REFERENCES peserta (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_progres_modul   FOREIGN KEY (modul_id)   REFERENCES modul (id)   ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_progres_selesai CHECK (status <> 'Selesai' OR selesai_pada IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nilai dasar per peserta per kelas (koleksi dellearn.nilai.v1). Nilai efektif = hasil nyata
-- (tugas dinilai, kuis, TO) menggantikan nilai dasar per komponen → lihat view v_rekap_nilai.
-- Nilai Akhir TIDAK disimpan (dihitung: 20% tugas + 20% kuis + 30% PTS + 30% PAS).
CREATE TABLE nilai (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    peserta_id  INT UNSIGNED NOT NULL,
    kelas_id    INT UNSIGNED NOT NULL,
    nilai_tugas DECIMAL(5,2) NULL,
    nilai_kuis  DECIMAL(5,2) NULL,
    nilai_pts   DECIMAL(5,2) NULL,
    nilai_pas   DECIMAL(5,2) NULL,
    sumber      ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_nilai_peserta_kelas (peserta_id, kelas_id),
    KEY idx_nilai_kelas (kelas_id),
    CONSTRAINT fk_nilai_peserta FOREIGN KEY (peserta_id) REFERENCES peserta (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_nilai_kelas   FOREIGN KEY (kelas_id)   REFERENCES kelas (id)   ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_nilai_rentang CHECK (
        (nilai_tugas IS NULL OR nilai_tugas BETWEEN 0 AND 100)
        AND (nilai_kuis IS NULL OR nilai_kuis BETWEEN 0 AND 100)
        AND (nilai_pts  IS NULL OR nilai_pts  BETWEEN 0 AND 100)
        AND (nilai_pas  IS NULL OR nilai_pas  BETWEEN 0 AND 100)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 6. TUGAS
-- =====================================================================

-- Tugas (koleksi dellearn.tugas.v2). Soal = teks dan/atau dokumentasi (file_soal_id).
CREATE TABLE tugas (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kelas_id        INT UNSIGNED NOT NULL,
    pertemuan_id    INT UNSIGNED NULL,
    judul           VARCHAR(150) NOT NULL,
    deskripsi       TEXT NULL COMMENT 'Petunjuk',
    soal            TEXT NULL COMMENT 'Soal (teks)',
    file_soal_id    INT UNSIGNED NULL COMMENT 'Dokumentasi soal (PDF/gambar)',
    metode          ENUM('ketik','upload','keduanya') NOT NULL DEFAULT 'keduanya',
    deadline        DATETIME NOT NULL COMMENT 'Tenggat (menit; berlaku s.d. detik :59)',
    status          ENUM('Draft','Aktif','Ditutup') NOT NULL DEFAULT 'Draft',
    dibuat_oleh     INT UNSIGNED NULL,
    sumber          ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at      DATETIME NULL,
    aktif_unik      TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tugas_judul (kelas_id, judul, aktif_unik),
    KEY idx_tugas_pertemuan (pertemuan_id),
    KEY idx_tugas_status (kelas_id, status, deadline),
    KEY idx_tugas_file (file_soal_id),
    CONSTRAINT fk_tugas_kelas     FOREIGN KEY (kelas_id)     REFERENCES kelas (id)     ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_tugas_pertemuan FOREIGN KEY (pertemuan_id) REFERENCES pertemuan (id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_tugas_file      FOREIGN KEY (file_soal_id) REFERENCES berkas (id)    ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_tugas_pembuat   FOREIGN KEY (dibuat_oleh)  REFERENCES users (id)     ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengumpulan jawaban tugas oleh peserta (dulu koleksi hasil, jenis 'tugas').
-- Satu pengumpulan per peserta per tugas; boleh dikirim ulang selama belum dinilai.
CREATE TABLE pengumpulan_tugas (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tugas_id            INT UNSIGNED NOT NULL,
    peserta_id          INT UNSIGNED NOT NULL,
    kelas_id            INT UNSIGNED NOT NULL COMMENT 'Kelas saat mengumpulkan',
    metode              ENUM('ketik','upload') NOT NULL,
    teks                TEXT NULL,
    berkas_id           INT UNSIGNED NULL,
    dikumpulkan_pada    DATETIME NOT NULL,
    terlambat           TINYINT(1) NOT NULL DEFAULT 0,
    status              ENUM('Dikumpulkan','Dinilai') NOT NULL DEFAULT 'Dikumpulkan',
    sumber              ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pengumpulan (tugas_id, peserta_id),
    KEY idx_pengumpulan_peserta (peserta_id),
    KEY idx_pengumpulan_kelas (kelas_id, status),
    KEY idx_pengumpulan_berkas (berkas_id),
    CONSTRAINT fk_pt_tugas   FOREIGN KEY (tugas_id)   REFERENCES tugas (id)   ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_pt_peserta FOREIGN KEY (peserta_id) REFERENCES peserta (id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_pt_kelas   FOREIGN KEY (kelas_id)   REFERENCES kelas (id)   ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_pt_berkas  FOREIGN KEY (berkas_id)  REFERENCES berkas (id)  ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_pt_isi CHECK (
        (metode <> 'ketik' OR teks IS NOT NULL) AND (metode <> 'upload' OR berkas_id IS NOT NULL)
    ),
    CONSTRAINT chk_pt_teks CHECK (teks IS NULL OR CHAR_LENGTH(teks) <= 3000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penilaian pengumpulan tugas oleh Pengajar/Admin (boleh diubah lagi)
CREATE TABLE penilaian_tugas (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    pengumpulan_id      INT UNSIGNED NOT NULL,
    nilai               TINYINT UNSIGNED NOT NULL,
    catatan             VARCHAR(500) NULL COMMENT 'Feedback',
    dinilai_oleh        INT UNSIGNED NULL,
    dinilai_oleh_nama   VARCHAR(100) NULL COMMENT 'Nama penilai saat menilai (data lama hanya menyimpan nama)',
    dinilai_pada        DATETIME NOT NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_penilaian_pengumpulan (pengumpulan_id),
    KEY idx_penilaian_penilai (dinilai_oleh),
    CONSTRAINT fk_pn_pengumpulan FOREIGN KEY (pengumpulan_id) REFERENCES pengumpulan_tugas (id) ON DELETE CASCADE  ON UPDATE CASCADE,
    CONSTRAINT fk_pn_user        FOREIGN KEY (dinilai_oleh)   REFERENCES users (id)             ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_pn_nilai CHECK (nilai <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 7. MIGRASI DATA LAMA
-- =====================================================================

-- Peta ID lama (localStorage) → ID baru, untuk data yang ID-nya tidak dapat dipertahankan
-- (mis. kuis & TO yang digabung ke tabel evaluasi, soal salinan). Kosong bila tidak ada migrasi.
CREATE TABLE migrasi_peta_id (
    koleksi_lama    VARCHAR(40)  NOT NULL COMMENT 'Mis. dellearn.kuis.v2',
    id_lama         VARCHAR(80)  NOT NULL,
    tabel_baru      VARCHAR(40)  NOT NULL,
    id_baru         INT UNSIGNED NOT NULL,
    catatan         VARCHAR(255) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (koleksi_lama, id_lama, tabel_baru),
    KEY idx_peta_baru (tabel_baru, id_baru)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 8. TRIGGER — melindungi riwayat pengerjaan
-- =====================================================================

DELIMITER $$

-- Pretest, Kuis, dan TO hanya dapat dikerjakan satu kali (BOLEH_DIULANG)
CREATE TRIGGER trg_percobaan_bi BEFORE INSERT ON percobaan FOR EACH ROW
BEGIN
    DECLARE v_ulang TINYINT DEFAULT 1;
    SELECT boleh_diulang INTO v_ulang FROM evaluasi WHERE id = NEW.evaluasi_id;
    IF v_ulang = 0 AND EXISTS (
        SELECT 1 FROM percobaan WHERE peserta_id = NEW.peserta_id AND evaluasi_id = NEW.evaluasi_id
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pretest/Kuis/TO hanya dapat dikerjakan satu kali.';
    END IF;
END$$

-- Soal yang sudah dijawab tidak boleh diubah isinya (buat versi baru). Soft delete tetap boleh.
CREATE TRIGGER trg_soal_bu BEFORE UPDATE ON soal FOR EACH ROW
BEGIN
    IF (NOT (NEW.teks <=> OLD.teks) OR NOT (NEW.tipe <=> OLD.tipe) OR NOT (NEW.pembahasan <=> OLD.pembahasan))
       AND EXISTS (SELECT 1 FROM jawaban_peserta WHERE soal_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Soal sudah dijawab peserta: buat versi soal baru, jangan ubah soal lama.';
    END IF;
END$$

CREATE TRIGGER trg_opsi_bi BEFORE INSERT ON opsi_jawaban FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_peserta WHERE soal_id = NEW.soal_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Soal sudah dijawab peserta: pilihan jawaban tidak dapat ditambah.';
    END IF;
END$$

CREATE TRIGGER trg_opsi_bu BEFORE UPDATE ON opsi_jawaban FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_peserta WHERE soal_id = OLD.soal_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Soal sudah dijawab peserta: pilihan/kunci jawaban tidak dapat diubah.';
    END IF;
END$$

CREATE TRIGGER trg_opsi_bd BEFORE DELETE ON opsi_jawaban FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_peserta WHERE soal_id = OLD.soal_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Soal sudah dijawab peserta: pilihan jawaban tidak dapat dihapus.';
    END IF;
END$$

-- Butir aktivitas yang sudah dijawab tidak boleh diubah (soft delete + butir baru)
CREATE TRIGGER trg_aitem_bu BEFORE UPDATE ON aktivitas_item FOR EACH ROW
BEGIN
    IF (NOT (NEW.evaluasi_id <=> OLD.evaluasi_id) OR NOT (NEW.urutan <=> OLD.urutan)
        OR NOT (NEW.teks <=> OLD.teks) OR NOT (NEW.teks_pasangan <=> OLD.teks_pasangan)
        OR NOT (NEW.kunci_benar <=> OLD.kunci_benar) OR NOT (NEW.kategori_id <=> OLD.kategori_id)
        OR NOT (NEW.gambar <=> OLD.gambar) OR NOT (NEW.gambar_berkas_id <=> OLD.gambar_berkas_id)
        OR NOT (NEW.penjelasan <=> OLD.penjelasan))
       AND (EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE item_id = OLD.id)
            OR EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE jawaban_item_id = OLD.id)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Butir aktivitas sudah dijawab peserta: buat butir baru, jangan ubah butir lama.';
    END IF;
END$$

CREATE TRIGGER trg_akategori_bu BEFORE UPDATE ON aktivitas_kategori FOR EACH ROW
BEGIN
    IF (NOT (NEW.nama <=> OLD.nama) OR NOT (NEW.urutan <=> OLD.urutan) OR NOT (NEW.evaluasi_id <=> OLD.evaluasi_id))
       AND EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE jawaban_kategori_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Kelompok aktivitas sudah dipakai jawaban peserta dan tidak dapat diubah.';
    END IF;
END$$

CREATE TRIGGER trg_aopsi_bi BEFORE INSERT ON aktivitas_opsi FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE item_id = NEW.item_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Butir aktivitas sudah dijawab peserta: pilihan tidak dapat ditambah.';
    END IF;
END$$

CREATE TRIGGER trg_aopsi_bu BEFORE UPDATE ON aktivitas_opsi FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE item_id = OLD.item_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Butir aktivitas sudah dijawab peserta: pilihan tidak dapat diubah.';
    END IF;
END$$

CREATE TRIGGER trg_aopsi_bd BEFORE DELETE ON aktivitas_opsi FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM jawaban_aktivitas WHERE item_id = OLD.item_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Butir aktivitas sudah dijawab peserta: pilihan tidak dapat dihapus.';
    END IF;
END$$

DELIMITER ;

-- =====================================================================
-- 9. VIEW — laporan
-- =====================================================================

-- Skor terbaik per peserta per evaluasi (Aktivitas/Latihan boleh diulang; skor terbaik tidak pernah turun)
CREATE VIEW v_percobaan_terbaik AS
SELECT p.peserta_id,
       p.evaluasi_id,
       p.kelas_id,
       COUNT(*)                                                    AS jumlah_percobaan,
       SUM(p.status = 'Selesai')                                   AS jumlah_selesai,
       MAX(GREATEST(IFNULL(p.skor, 0), IFNULL(p.skor_terbaik_warisan, 0)))  AS skor_terbaik,
       MAX(p.selesai)                                              AS selesai_terakhir
FROM percobaan p
GROUP BY p.peserta_id, p.evaluasi_id, p.kelas_id;

-- Rekap nilai per peserta per kelas aktif: hasil nyata menggantikan nilai dasar per komponen
-- (getNilaiEfektif). Nilai akhir hanya bila keempat komponen ada (bobot 20/20/30/30).
-- M7 (perubahan 001): tugas / kuis / TO yang dihapus lunak tidak dihitung (sama dengan frontend); data historis tetap.
CREATE VIEW v_rekap_nilai AS
SELECT x.peserta_id,
       x.kelas_id,
       x.nilai_tugas,
       x.nilai_kuis,
       x.nilai_pts,
       x.nilai_pas,
       CASE WHEN x.nilai_tugas IS NOT NULL AND x.nilai_kuis IS NOT NULL
                 AND x.nilai_pts IS NOT NULL AND x.nilai_pas IS NOT NULL
            THEN ROUND(x.nilai_tugas * 0.2 + x.nilai_kuis * 0.2 + x.nilai_pts * 0.3 + x.nilai_pas * 0.3, 1)
       END AS nilai_akhir
FROM (
    SELECT kp.peserta_id,
           kp.kelas_id,
           COALESCE((SELECT ROUND(AVG(pn.nilai))
                       FROM pengumpulan_tugas pt
                       JOIN tugas tg ON tg.id = pt.tugas_id AND tg.deleted_at IS NULL
                       JOIN penilaian_tugas pn ON pn.pengumpulan_id = pt.id
                      WHERE pt.peserta_id = kp.peserta_id AND pt.kelas_id = kp.kelas_id AND pt.status = 'Dinilai'),
                    n.nilai_tugas) AS nilai_tugas,
           COALESCE((SELECT ROUND(AVG(pc.skor))
                       FROM percobaan pc JOIN evaluasi e ON e.id = pc.evaluasi_id AND e.deleted_at IS NULL
                      WHERE pc.peserta_id = kp.peserta_id AND pc.kelas_id = kp.kelas_id
                        AND e.jenis = 'kuis' AND pc.status = 'Selesai'),
                    n.nilai_kuis) AS nilai_kuis,
           COALESCE((SELECT ROUND(AVG(pc.skor))
                       FROM percobaan pc JOIN tryout t ON t.evaluasi_id = pc.evaluasi_id
                       JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL
                      WHERE pc.peserta_id = kp.peserta_id AND pc.kelas_id = kp.kelas_id
                        AND t.jenis = 'PTS' AND pc.status = 'Selesai'),
                    n.nilai_pts) AS nilai_pts,
           COALESCE((SELECT ROUND(AVG(pc.skor))
                       FROM percobaan pc JOIN tryout t ON t.evaluasi_id = pc.evaluasi_id
                       JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL
                      WHERE pc.peserta_id = kp.peserta_id AND pc.kelas_id = kp.kelas_id
                        AND t.jenis = 'PAS' AND pc.status = 'Selesai'),
                    n.nilai_pas) AS nilai_pas
    FROM kelas_peserta kp
    LEFT JOIN nilai n ON n.peserta_id = kp.peserta_id AND n.kelas_id = kp.kelas_id
    WHERE kp.status = 'Aktif'
) x;
