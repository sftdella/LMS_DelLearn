-- =====================================================================
-- Perubahan 001 (Milestone 7, disetujui pemilik 10 Desember 2026)
-- v_rekap_nilai: nilai dari tugas / kuis / Try Out yang sudah DIHAPUS (lunak) tidak lagi dihitung.
--   * pengumpulan_tugas → hanya tugas dengan deleted_at IS NULL
--   * kuis              → hanya evaluasi dengan deleted_at IS NULL
--   * Try Out           → hanya evaluasi dengan deleted_at IS NULL (baris tryout juga sudah dilepas saat TO dihapus)
-- Sama dengan frontend (hapusHasilItem membuang hasil item yang dihapus). Data historis TIDAK diubah:
-- pengumpulan, penilaian, dan percobaan tetap tersimpan. Tabel, trigger, dan view lain tidak berubah.
--
-- Jalankan sekali dengan akun yang berhak membuat view (root), mis.:
--   C:\xampp\mysql\bin\mysql.exe -u root dellearn_db < database\perubahan\001_m7_v_rekap_nilai.sql
-- Aman dijalankan ulang (CREATE OR REPLACE). schema.sql sudah memuat definisi yang sama.
-- =====================================================================

CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER=`root`@`localhost` SQL SECURITY DEFINER VIEW v_rekap_nilai AS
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
