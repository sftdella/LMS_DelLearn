<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel pertemuan. Pertemuan terhapus lunak, atau milik kelas yang terhapus, tidak pernah dikembalikan. */
final class PertemuanRepository
{
    private const SELECT = 'SELECT pt.id, pt.kelas_id, pt.nomor, pt.judul, pt.tanggal, pt.status, pt.mode_akses, pt.komponen_siap
        FROM pertemuan pt JOIN kelas k ON k.id = pt.kelas_id AND k.deleted_at IS NULL
        WHERE pt.deleted_at IS NULL';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array> urut nomor pertemuan */
    public function daftarKelas(int $kelasId): array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND pt.kelas_id = :k ORDER BY pt.nomor, pt.id');
        $st->execute(['k' => $kelasId]);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND pt.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kelas_id FROM pertemuan WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function nomorDipakai(int $kelasId, int $nomor, ?int $kecualiId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM pertemuan WHERE kelas_id = :k AND nomor = :n AND deleted_at IS NULL AND id <> :id LIMIT 1');
        $st->execute(['k' => $kelasId, 'n' => $nomor, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    public function tambah(int $kelasId, array $d): int
    {
        $st = $this->pdo->prepare('INSERT INTO pertemuan (kelas_id, nomor, judul, tanggal, status, mode_akses, komponen_siap)
            VALUES (:k, :nomor, :judul, :tanggal, :status, :mode, :komponen)');
        $st->execute(['k' => $kelasId] + $this->param($d));
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE pertemuan SET nomor = :nomor, judul = :judul, tanggal = :tanggal, status = :status,
            mode_akses = :mode, komponen_siap = :komponen WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    public function aturAkses(int $id, string $mode, ?string $status): void
    {
        if ($status === null) {
            $st = $this->pdo->prepare('UPDATE pertemuan SET mode_akses = :m WHERE id = :id');
            $st->execute(['m' => $mode, 'id' => $id]);
            return;
        }
        $st = $this->pdo->prepare('UPDATE pertemuan SET mode_akses = :m, status = :s WHERE id = :id');
        $st->execute(['m' => $mode, 's' => $status, 'id' => $id]);
    }

    /**
     * Lepas konten dari pertemuan (pertemuan_id = NULL) — sama dengan lepasDariPertemuan() frontend.
     * Konten TIDAK dihapus. Percobaan & nilai tidak menyimpan pertemuan_id sehingga riwayat tidak berubah.
     *
     * @return array<string, int> jumlah baris dilepas per tabel
     */
    public function lepasKonten(int $id): array
    {
        $hasil = [];
        foreach (['modul', 'evaluasi', 'tugas'] as $tabel) {
            $st = $this->pdo->prepare("UPDATE {$tabel} SET pertemuan_id = NULL WHERE pertemuan_id = :id");
            $st->execute(['id' => $id]);
            $hasil[$tabel] = $st->rowCount();
        }
        return $hasil;
    }

    public function hapusLunak(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE pertemuan SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
    }

    private function param(array $d): array
    {
        return ['nomor' => $d['nomor'], 'judul' => $d['judul'], 'tanggal' => $d['tanggal'], 'status' => $d['status'],
            'mode' => $d['modeAkses'], 'komponen' => implode(',', $d['komponen'])];
    }
}
