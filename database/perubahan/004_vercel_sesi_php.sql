-- =====================================================================
-- Perubahan 004 (Deployment Vercel) — tabel session PHP persisten
-- Dipakai bila SESSION_DRIVER=database (container Vercel: filesystem tidak permanen,
-- instance dapat berganti → session file akan hilang dan pengguna ter-logout).
--
-- Hanya MENAMBAH satu tabel baru. Tidak ada tabel, data, foreign key, trigger, atau view lama yang diubah.
-- XAMPP lokal tidak membutuhkan tabel ini selama SESSION_DRIVER=file (bawaan).
--
-- STATUS: BELUM DIJALANKAN di database mana pun. Jalankan di database ONLINE setelah import,
-- dan hanya setelah disetujui pemilik:
--   mysql --ssl-mode=VERIFY_CA --ssl-ca=<ca.pem> -h <host> -P <port> -u <user> -p <database> < database/perubahan/004_vercel_sesi_php.sql
-- Batalkan: database/perubahan/004_vercel_sesi_php_rollback.sql
-- User aplikasi cukup hak SELECT/INSERT/UPDATE/DELETE pada tabel ini (GET_LOCK tidak butuh hak khusus).
-- =====================================================================

CREATE TABLE sesi_php (
    id          CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 hex dari ID session (ID asli tidak disimpan)',
    data        MEDIUMBLOB NOT NULL COMMENT 'Isi session PHP (user_id, csrf, waktu aktivitas) — tidak pernah password',
    kedaluwarsa INT UNSIGNED NOT NULL COMMENT 'Unix time; lewat = session tidak berlaku dan dibersihkan GC',
    PRIMARY KEY (id),
    KEY idx_sesi_kedaluwarsa (kedaluwarsa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
