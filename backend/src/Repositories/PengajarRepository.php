<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel pengajar (+ mapel, kelas yang diampu, status akun). Data terhapus lunak tidak pernah dikembalikan. */
final class PengajarRepository
{
    private const SELECT = 'SELECT pg.id, pg.kode, pg.nama, pg.gelar, pg.nip, pg.email, pg.mata_pelajaran_id, mp.nama AS mapel,
            pg.status, pg.user_id
        FROM pengajar pg JOIN mata_pelajaran mp ON mp.id = pg.mata_pelajaran_id
        WHERE pg.deleted_at IS NULL';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array> */
    public function daftar(): array
    {
        return $this->pdo->query(self::SELECT . ' ORDER BY pg.id')->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND pg.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baris pengajar (FOR UPDATE). Urutan kunci di seluruh aplikasi: pengajar → kelas. */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, nama, status FROM pengajar WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /**
     * Kelas (belum dihapus) yang diampu, dikelompokkan per pengajar.
     *
     * @param list<int>|null $pengajarIds null = semua
     * @return array<int, list<array{id: int, nama: string, status: string}>>
     */
    public function kelasDiampu(?array $pengajarIds = null, bool $kunci = false): array
    {
        $sql = 'SELECT id, nama, status, pengajar_id FROM kelas WHERE deleted_at IS NULL AND pengajar_id IS NOT NULL';
        $param = [];
        if ($pengajarIds !== null) {
            if ($pengajarIds === []) {
                return [];
            }
            $tanda = [];
            foreach (array_values($pengajarIds) as $i => $pid) {
                $tanda[] = ":p{$i}";
                $param["p{$i}"] = $pid;
            }
            $sql .= ' AND pengajar_id IN (' . implode(',', $tanda) . ')';
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY id' . ($kunci ? ' FOR UPDATE' : ''));
        $st->execute($param);
        $hasil = [];
        foreach ($st->fetchAll() as $k) {
            $hasil[(int) $k['pengajar_id']][] = ['id' => (int) $k['id'], 'nama' => $k['nama'], 'status' => $k['status']];
        }
        return $hasil;
    }

    /** Pemeriksaan unik (pengajar yang belum dihapus, selain $kecualiId). Kolom dari daftar tetap. */
    public function dipakai(string $kolom, string $nilai, ?int $kecualiId): bool
    {
        $ekspresi = match ($kolom) {
            'nama'  => 'nama = :v',
            'email' => 'email = :v',
            'nip'   => "REPLACE(nip, ' ', '') = :v",
        };
        $st = $this->pdo->prepare("SELECT 1 FROM pengajar WHERE {$ekspresi} AND deleted_at IS NULL AND id <> :id LIMIT 1");
        $st->execute(['v' => $nilai, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    /**
     * Tambah pengajar. Kode PGJ-xxx dibentuk dari ID AUTO_INCREMENT baris itu sendiri (bukan "terbesar + 1"),
     * di dalam transaksi pemanggil: insert dengan kode sementara yang unik, lalu diganti. Kode tetap UNIQUE di DB.
     */
    public function tambah(array $d): int
    {
        $st = $this->pdo->prepare('INSERT INTO pengajar (kode, nama, gelar, nip, email, mata_pelajaran_id, status)
            VALUES (:kode, :nama, :gelar, :nip, :email, :mapel, :status)');
        $st->execute(['kode' => 'T-' . bin2hex(random_bytes(4))] + $this->param($d));
        $id = (int) $this->pdo->lastInsertId();
        $st = $this->pdo->prepare('UPDATE pengajar SET kode = :kode WHERE id = :id');
        $st->execute(['kode' => sprintf('PGJ-%03d', $id), 'id' => $id]);
        return $id;
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE pengajar SET nama = :nama, gelar = :gelar, nip = :nip, email = :email,
            mata_pelajaran_id = :mapel, status = :status WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    public function hapusLunak(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE pengajar SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
    }

    private function param(array $d): array
    {
        return ['nama' => $d['nama'], 'gelar' => $d['gelar'] !== '' ? $d['gelar'] : null, 'nip' => $d['nip'] !== '' ? $d['nip'] : null,
            'email' => $d['email'], 'mapel' => $d['mapelId'], 'status' => $d['status']];
    }
}
