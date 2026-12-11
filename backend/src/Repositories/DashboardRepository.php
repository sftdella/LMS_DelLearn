<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Query ringkas khusus dashboard (Milestone 7) yang tidak tersedia di repository lain. */
final class DashboardRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Riwayat belajar seorang peserta (getRiwayatPeserta): terbaru dulu, maks. $batas baris.
     *   - evaluasi (pretest/aktivitas/latihan/kuis/TO) di kelas ini: SATU baris per item = percobaan selesai terakhir
     *     (frontend menyimpan satu hasil per item; waktu & skor = percobaan terakhir);
     *   - tugas di kelas ini yang sudah dikumpulkan (status Dikumpulkan/Dinilai, waktu = saat dikumpulkan);
     *   - modul yang sudah selesai dipelajari.
     * Item yang dihapus lunak tidak ikut (frontend membuang hasil item yang dihapus).
     *
     * @return list<array{jenis: string, item_id: int, judul: string, nilai: ?int, status: ?string, waktu: string}>
     */
    public function riwayatPeserta(int $pesertaId, int $kelasId, int $batas = 5): array
    {
        $st = $this->pdo->prepare("
            SELECT IF(e.jenis = 'tryout', 'to', e.jenis) AS jenis, e.id AS item_id, e.judul, pc.skor AS nilai, NULL AS status,
                   DATE_FORMAT(pc.selesai, '%Y-%m-%dT%H:%i:%s') AS waktu, pc.id AS urut
              FROM percobaan pc
              JOIN evaluasi e ON e.id = pc.evaluasi_id AND e.deleted_at IS NULL
             WHERE pc.peserta_id = :p1 AND pc.kelas_id = :k1 AND pc.status = 'Selesai' AND pc.selesai IS NOT NULL
               AND pc.id = (SELECT x.id FROM percobaan x WHERE x.peserta_id = pc.peserta_id AND x.evaluasi_id = pc.evaluasi_id
                             AND x.status = 'Selesai' AND x.selesai IS NOT NULL ORDER BY x.selesai DESC, x.id DESC LIMIT 1)
            UNION ALL
            SELECT 'tugas', tg.id, tg.judul, pn.nilai, pt.status, DATE_FORMAT(pt.dikumpulkan_pada, '%Y-%m-%dT%H:%i:%s'), pt.id
              FROM pengumpulan_tugas pt
              JOIN tugas tg ON tg.id = pt.tugas_id AND tg.deleted_at IS NULL
              LEFT JOIN penilaian_tugas pn ON pn.pengumpulan_id = pt.id
             WHERE pt.peserta_id = :p2 AND pt.kelas_id = :k2
            UNION ALL
            SELECT 'modul', m.id, m.judul, NULL, pm.status, DATE_FORMAT(pm.selesai_pada, '%Y-%m-%dT%H:%i:%s'), pm.id
              FROM progres_modul pm
              JOIN modul m ON m.id = pm.modul_id AND m.deleted_at IS NULL
             WHERE pm.peserta_id = :p3 AND pm.status = 'Selesai' AND pm.selesai_pada IS NOT NULL
             ORDER BY waktu DESC, urut DESC
             LIMIT " . max(1, $batas));
        $st->execute(['p1' => $pesertaId, 'k1' => $kelasId, 'p2' => $pesertaId, 'k2' => $kelasId, 'p3' => $pesertaId]);
        return $st->fetchAll();
    }
}
