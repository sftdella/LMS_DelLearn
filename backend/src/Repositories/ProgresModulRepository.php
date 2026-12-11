<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel progres_modul: status belajar modul per peserta (Sedang dipelajari / Selesai). */
final class ProgresModulRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function cari(int $pesertaId, int $modulId, bool $kunci = false): ?array
    {
        $st = $this->pdo->prepare('SELECT id, peserta_id, modul_id, status, dibuka_pada, selesai_pada FROM progres_modul
            WHERE peserta_id = :p AND modul_id = :m' . ($kunci ? ' FOR UPDATE' : ''));
        $st->execute(['p' => $pesertaId, 'm' => $modulId]);
        return $st->fetch() ?: null;
    }

    /** @return array<int, array> per peserta_id */
    public function daftarModul(int $modulId): array
    {
        $st = $this->pdo->prepare('SELECT id, peserta_id, modul_id, status, dibuka_pada, selesai_pada FROM progres_modul WHERE modul_id = :m');
        $st->execute(['m' => $modulId]);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['peserta_id']] = $r;
        }
        return $hasil;
    }

    /** @param list<int> $modulIds @return array<int, array> per modul_id */
    public function milikPeserta(int $pesertaId, array $modulIds): array
    {
        if ($modulIds === []) {
            return [];
        }
        $tanda = [];
        $param = ['p' => $pesertaId];
        foreach (array_values($modulIds) as $i => $m) {
            $tanda[] = ":m{$i}";
            $param["m{$i}"] = $m;
        }
        $st = $this->pdo->prepare('SELECT id, peserta_id, modul_id, status, dibuka_pada, selesai_pada FROM progres_modul
            WHERE peserta_id = :p AND modul_id IN (' . implode(',', $tanda) . ')');
        $st->execute($param);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['modul_id']] = $r;
        }
        return $hasil;
    }

    public function tambah(int $pesertaId, int $modulId, string $status): void
    {
        $st = $this->pdo->prepare('INSERT INTO progres_modul (peserta_id, modul_id, status, dibuka_pada, selesai_pada)
            VALUES (:p, :m, :s, NOW(), IF(:s2 = \'Selesai\', NOW(), NULL))');
        $st->execute(['p' => $pesertaId, 'm' => $modulId, 's' => $status, 's2' => $status]);
    }

    /** Ubah status. Waktu selesai pertama kali dipertahankan. */
    public function ubah(int $id, string $status): void
    {
        $st = $this->pdo->prepare("UPDATE progres_modul SET status = :s,
            selesai_pada = IF(:s2 = 'Selesai', COALESCE(selesai_pada, NOW()), selesai_pada) WHERE id = :id");
        $st->execute(['s' => $status, 's2' => $status, 'id' => $id]);
    }
}
