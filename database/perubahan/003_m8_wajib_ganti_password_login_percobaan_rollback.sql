-- =====================================================================
-- Rollback perubahan 003 (wajib ganti password & login_percobaan). HANYA bila perubahan 003 bermasalah.
--   C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\perubahan\003_m8_wajib_ganti_password_login_percobaan_rollback.sql
--
-- PERHATIAN:
--   * Kembalikan dulu KODE aplikasi ke versi sebelum Tahap 6f (AuthService, UserRepository, AuthMiddleware,
--     routes, buat_akun.php, buat_akun_massal.php). Kode 6f membaca kolom ini; tanpa kolom, login gagal (500).
--   * Akun yang masih wajib_ganti_password = 1 akan dapat memakai password awal tanpa dipaksa mengganti.
--     Bila akun massal sudah dibuat, nonaktifkan dulu akun yang belum mengganti password, atau jangan rollback.
--   * Isi login_percobaan hanya data sementara; menghapusnya tidak menghilangkan data lain.
-- Bila rollback gagal sebagian: pulihkan dari backup penuh yang dibuat tepat sebelum perubahan 003.
-- Setelah rollback, kembalikan juga schema.sql.
-- =====================================================================

DROP TABLE login_percobaan;

ALTER TABLE users DROP COLUMN wajib_ganti_password;
