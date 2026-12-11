-- =====================================================================
-- Perubahan 002 (M8 Tahap 6c, disetujui pemilik 11 Desember 2026) — penanda asal data `sumber`
-- Rancangan: docs/M8-MIGRATION-SOURCE-PLAN.md
--
-- sumber = asal PEMBUATAN record (diedit tetap sama):
--   data_awal = data bawaan aplikasi · migrasi = data browser yang bukan bawaan · manual = dibuat lewat aplikasi
--
-- 1. Kolom baru di 9 tabel: ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' (tanpa index).
-- 2. Bank soal seed (600 baris: kelas_id NULL, ref_bank terisi, dibuat_oleh NULL) → 'data_awal'.
--    Pengaman: UPDATE hanya berjalan bila baris yang memenuhi syarat tepat 600.
-- 3. percobaan & pengumpulan_tugas: nilai 'aplikasi' diselaraskan menjadi 'manual' (dua langkah, aman bila berisi).
-- Setiap UPDATE penanda memakai `updated_at = updated_at` agar ON UPDATE CURRENT_TIMESTAMP tidak mengubah waktu data lama.
-- ID, foreign key, index, trigger, view, dan isi kolom lain TIDAK berubah. nilai.sumber & berkas.sumber tetap.
--
-- Jalankan SEKALI sebagai root setelah backup:
--   C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\perubahan\002_m8_kolom_sumber.sql
-- Batalkan: database\perubahan\002_m8_kolom_sumber_rollback.sql
-- schema.sql sudah memuat hasil perubahan ini (instalasi baru tidak perlu menjalankannya).
-- =====================================================================

ALTER TABLE kelas         ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER status;
ALTER TABLE peserta       ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER status;
ALTER TABLE pengajar      ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER status;
ALTER TABLE pertemuan     ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER komponen_siap;
ALTER TABLE modul         ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER dibuat_oleh;
ALTER TABLE tugas         ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER dibuat_oleh;
ALTER TABLE evaluasi      ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER dibuat_oleh;
ALTER TABLE soal          ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER dibuat_oleh;
ALTER TABLE progres_modul ADD COLUMN sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' AFTER selesai_pada;

-- Bank soal seed → data_awal (hanya bila tepat 600 baris memenuhi syarat; selain itu 0 baris diubah dan verifikasi gagal)
UPDATE soal SET sumber = 'data_awal', updated_at = updated_at
 WHERE kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL
   AND 600 = (SELECT n FROM (SELECT COUNT(*) AS n FROM soal WHERE kelas_id IS NULL AND ref_bank IS NOT NULL AND dibuat_oleh IS NULL) AS x);

-- aplikasi → manual
ALTER TABLE percobaan MODIFY sumber ENUM('aplikasi','data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';
UPDATE percobaan SET sumber = 'manual', updated_at = updated_at WHERE sumber = 'aplikasi';
ALTER TABLE percobaan MODIFY sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';

ALTER TABLE pengumpulan_tugas MODIFY sumber ENUM('aplikasi','data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';
UPDATE pengumpulan_tugas SET sumber = 'manual', updated_at = updated_at WHERE sumber = 'aplikasi';
ALTER TABLE pengumpulan_tugas MODIFY sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual';
