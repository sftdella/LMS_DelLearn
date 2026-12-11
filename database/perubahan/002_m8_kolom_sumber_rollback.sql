-- =====================================================================
-- Rollback perubahan 002 (kolom `sumber`). HANYA dijalankan bila perubahan 002 bermasalah.
-- Yang hilang hanya penanda asal di 9 tabel; isi, ID, dan relasi data tetap utuh.
--   C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\perubahan\002_m8_kolom_sumber_rollback.sql
-- Bila rollback gagal sebagian: pulihkan dari backup penuh sebelum perubahan
--   (database/migrations/ekspor/dellearn_db-backup-sebelum-6c-20261211.sql), lalu bandingkan snapshot.
-- Setelah rollback, kembalikan juga schema.sql, seeds/002_bank_soal.sql, dan import_localstorage.php.
-- =====================================================================

ALTER TABLE kelas         DROP COLUMN sumber;
ALTER TABLE peserta       DROP COLUMN sumber;
ALTER TABLE pengajar      DROP COLUMN sumber;
ALTER TABLE pertemuan     DROP COLUMN sumber;
ALTER TABLE modul         DROP COLUMN sumber;
ALTER TABLE tugas         DROP COLUMN sumber;
ALTER TABLE evaluasi      DROP COLUMN sumber;
ALTER TABLE soal          DROP COLUMN sumber;
ALTER TABLE progres_modul DROP COLUMN sumber;

ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','migrasi','data_awal','manual') NOT NULL DEFAULT 'aplikasi';
UPDATE percobaan SET sumber = 'aplikasi', updated_at = updated_at WHERE sumber = 'manual';
ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','migrasi','data_awal') NOT NULL DEFAULT 'aplikasi';

ALTER TABLE pengumpulan_tugas MODIFY sumber ENUM('aplikasi','migrasi','data_awal','manual') NOT NULL DEFAULT 'aplikasi';
UPDATE pengumpulan_tugas SET sumber = 'aplikasi', updated_at = updated_at WHERE sumber = 'manual';
ALTER TABLE pengumpulan_tugas MODIFY sumber ENUM('aplikasi','migrasi','data_awal') NOT NULL DEFAULT 'aplikasi';
