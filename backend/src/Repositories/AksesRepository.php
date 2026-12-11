<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Query kepemilikan kelas & peserta. Data yang dihapus lunak (deleted_at) dianggap tidak ada.
 */
final class AksesRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function kelasAda(int $kelasId): bool
    {
        return $this->ada('SELECT 1 FROM kelas WHERE id = :k AND deleted_at IS NULL', ['k' => $kelasId]);
    }

    public function pesertaAda(int $pesertaId): bool
    {
        return $this->ada('SELECT 1 FROM peserta WHERE id = :p AND deleted_at IS NULL', ['p' => $pesertaId]);
    }

    /** Kelas diampu pengajar ini (kelas.pengajar_id). */
    public function pengajarMengampu(int $pengajarId, int $kelasId): bool
    {
        return $this->ada('SELECT 1 FROM kelas WHERE id = :k AND pengajar_id = :pg AND deleted_at IS NULL', ['k' => $kelasId, 'pg' => $pengajarId]);
    }

    /** Peserta terdaftar AKTIF di kelas ini (kelas_peserta.status = 'Aktif'). */
    public function pesertaTerdaftar(int $pesertaId, int $kelasId): bool
    {
        return $this->ada("SELECT 1 FROM kelas_peserta kp JOIN kelas k ON k.id = kp.kelas_id AND k.deleted_at IS NULL
            WHERE kp.peserta_id = :p AND kp.kelas_id = :k AND kp.status = 'Aktif'", ['p' => $pesertaId, 'k' => $kelasId]);
    }

    /** Peserta sedang aktif di salah satu kelas yang diampu pengajar ini. */
    public function pesertaDiKelasPengajar(int $pengajarId, int $pesertaId): bool
    {
        return $this->ada("SELECT 1 FROM kelas_peserta kp JOIN kelas k ON k.id = kp.kelas_id AND k.deleted_at IS NULL
            JOIN peserta p ON p.id = kp.peserta_id AND p.deleted_at IS NULL
            WHERE kp.peserta_id = :p AND kp.status = 'Aktif' AND k.pengajar_id = :pg", ['p' => $pesertaId, 'pg' => $pengajarId]);
    }

    private function ada(string $sql, array $param): bool
    {
        $st = $this->pdo->prepare($sql . ' LIMIT 1');
        $st->execute($param);
        return $st->fetchColumn() !== false;
    }
}
