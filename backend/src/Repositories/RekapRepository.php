<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Rekap nilai (Milestone 7). Nilai komponen dibaca dari VIEW v_rekap_nilai (satu sumber rumus di database):
 * hasil nyata (tugas dinilai, kuis, TO PTS/PAS) menggantikan nilai dasar per komponen; item yang dihapus lunak tidak
 * dihitung (perubahan 001). Di sini hanya ditambah identitas & jumlah hasil per komponen (untuk "sumber" nilai).
 */
final class RekapRepository
{
    /** Syarat jumlah hasil per komponen = syarat subquery view (agar "sumber" selalu cocok dengan nilainya). */
    private const JUMLAH = "
            (SELECT COUNT(*) FROM pengumpulan_tugas pt
               JOIN tugas tg ON tg.id = pt.tugas_id AND tg.deleted_at IS NULL
               JOIN penilaian_tugas pn ON pn.pengumpulan_id = pt.id
              WHERE pt.peserta_id = v.peserta_id AND pt.kelas_id = v.kelas_id AND pt.status = 'Dinilai') AS jumlah_tugas,
            (SELECT COUNT(pc.skor) FROM percobaan pc JOIN evaluasi e ON e.id = pc.evaluasi_id AND e.deleted_at IS NULL
              WHERE pc.peserta_id = v.peserta_id AND pc.kelas_id = v.kelas_id AND e.jenis = 'kuis' AND pc.status = 'Selesai') AS jumlah_kuis,
            (SELECT COUNT(pc.skor) FROM percobaan pc JOIN tryout t ON t.evaluasi_id = pc.evaluasi_id
               JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL
              WHERE pc.peserta_id = v.peserta_id AND pc.kelas_id = v.kelas_id AND t.jenis = 'PTS' AND pc.status = 'Selesai') AS jumlah_pts,
            (SELECT COUNT(pc.skor) FROM percobaan pc JOIN tryout t ON t.evaluasi_id = pc.evaluasi_id
               JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL
              WHERE pc.peserta_id = v.peserta_id AND pc.kelas_id = v.kelas_id AND t.jenis = 'PAS' AND pc.status = 'Selesai') AS jumlah_pas";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Baris rekap: peserta aktif (belum dihapus) di kelas yang belum dihapus.
     * $filter: kelas (id) | kelasIds (list, untuk pengajar) | peserta (id). Urut ID peserta (sama dengan getAllPeserta()).
     *
     * @return list<array>
     */
    public function baris(array $filter): array
    {
        $sql = 'SELECT v.peserta_id, v.kelas_id, v.nilai_tugas, v.nilai_kuis, v.nilai_pts, v.nilai_pas,
                p.nis, p.nama, k.nama AS kelas_nama, mp.nama AS mapel, pg.nama AS pengajar_nama, n.id AS dasar_id, ' . self::JUMLAH . '
            FROM v_rekap_nilai v
            JOIN peserta p ON p.id = v.peserta_id AND p.deleted_at IS NULL
            JOIN kelas k ON k.id = v.kelas_id AND k.deleted_at IS NULL
            JOIN mata_pelajaran mp ON mp.id = k.mata_pelajaran_id
            LEFT JOIN pengajar pg ON pg.id = k.pengajar_id
            LEFT JOIN nilai n ON n.peserta_id = v.peserta_id AND n.kelas_id = v.kelas_id
            WHERE 1 = 1';
        $param = [];
        if (isset($filter['kelas'])) {
            $sql .= ' AND v.kelas_id = :k';
            $param['k'] = $filter['kelas'];
        }
        if (isset($filter['kelasIds'])) {
            if ($filter['kelasIds'] === []) {
                return [];
            }
            $sql .= ' AND v.kelas_id IN (' . implode(',', array_map('intval', $filter['kelasIds'])) . ')';
        }
        if (isset($filter['peserta'])) {
            $sql .= ' AND v.peserta_id = :p';
            $param['p'] = $filter['peserta'];
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY v.peserta_id, v.kelas_id');
        $st->execute($param);
        return $st->fetchAll();
    }

    /**
     * Riwayat nilai pembentuk komponen seorang peserta di satu kelas: kuis & TO selesai, tugas dinilai (item terhapus
     * tidak ikut, sama dengan rekap). Urut terbaru dulu (sama dengan "Riwayat nilai" di Nilai Saya).
     *
     * @return list<array>
     */
    public function riwayat(int $pesertaId, int $kelasId): array
    {
        $st = $this->pdo->prepare("
            SELECT 'percobaan' AS sumber, pc.id, IF(e.jenis = 'tryout', 'to', 'kuis') AS jenis, t.jenis AS jenis_to, e.id AS item_id, e.judul,
                   pc.skor AS nilai, NULL AS catatan, DATE_FORMAT(pc.selesai, '%Y-%m-%dT%H:%i:%s') AS waktu
              FROM percobaan pc
              JOIN evaluasi e ON e.id = pc.evaluasi_id AND e.deleted_at IS NULL
              LEFT JOIN tryout t ON t.evaluasi_id = e.id
             WHERE pc.peserta_id = :p1 AND pc.kelas_id = :k1 AND pc.status = 'Selesai' AND pc.skor IS NOT NULL
               AND (e.jenis = 'kuis' OR (e.jenis = 'tryout' AND t.evaluasi_id IS NOT NULL))
            UNION ALL
            SELECT 'pengumpulan', pt.id, 'tugas', NULL, tg.id, tg.judul, pn.nilai, pn.catatan, DATE_FORMAT(pn.dinilai_pada, '%Y-%m-%dT%H:%i:%s')
              FROM pengumpulan_tugas pt
              JOIN tugas tg ON tg.id = pt.tugas_id AND tg.deleted_at IS NULL
              JOIN penilaian_tugas pn ON pn.pengumpulan_id = pt.id
             WHERE pt.peserta_id = :p2 AND pt.kelas_id = :k2 AND pt.status = 'Dinilai'
             ORDER BY waktu DESC, sumber, id DESC");
        $st->execute(['p1' => $pesertaId, 'k1' => $kelasId, 'p2' => $pesertaId, 'k2' => $kelasId]);
        return $st->fetchAll();
    }
}
