-- =====================================================================
-- Perubahan 003 (M8 Tahap 6f) — wajib ganti password & pembatas login gagal (T-1)
-- Rancangan & hasil uji: docs/M8-ACCOUNT-CREATION-AUDIT.md (bagian "Implementasi Tahap 6f")
--
-- 1. users.wajib_ganti_password TINYINT(1) NOT NULL DEFAULT 0
--    Akun yang SUDAH ada tetap 0 (password & perilakunya tidak berubah). Akun baru dari
--    buat_akun.php / buat_akun_massal.php diisi 1: semua API diblokir sampai password diganti.
-- 2. Tabel baru login_percobaan (data sementara pembatas login; kunci SHA-256, tanpa teks biasa).
--
-- Hanya MENAMBAH: tidak ada data, ID, foreign key, index, trigger, atau view lama yang diubah.
-- Menambah kolom tidak mengubah updated_at baris users (MariaDB tidak menjalankan ON UPDATE saat ALTER).
--
-- Jalankan SEKALI sebagai root setelah backup:
--   C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\perubahan\003_m8_wajib_ganti_password_login_percobaan.sql
-- Batalkan: database\perubahan\003_m8_wajib_ganti_password_login_percobaan_rollback.sql
-- schema.sql sudah memuat hasil perubahan ini (instalasi baru tidak perlu menjalankannya).
-- User aplikasi (dellearn_app) memakai hak tingkat database, sehingga tabel baru langsung dapat dipakai.
-- =====================================================================

ALTER TABLE users
    ADD COLUMN wajib_ganti_password TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = password awal; semua API diblokir sampai password diganti (perubahan 003)'
        AFTER status;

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
