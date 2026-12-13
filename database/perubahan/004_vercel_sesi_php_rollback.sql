-- Rollback perubahan 004: hapus tabel session persisten.
-- Akibat: semua pengguna yang sedang login harus login ulang. Data aplikasi lain tidak tersentuh.
-- Sebelum menjalankan, ubah SESSION_DRIVER kembali ke file (atau hentikan deployment Vercel).
DROP TABLE IF EXISTS sesi_php;
