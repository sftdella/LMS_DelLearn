<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel kelas, mata_pelajaran, dan jumlah keanggotaan kelas. Data terhapus lunak tidak pernah dikembalikan. */
final class KelasRepository
{
    private const SELECT = "SELECT k.id, k.kode, k.nama, k.mata_pelajaran_id, mp.nama AS mapel, k.tingkat, k.keterangan,
            k.pengajar_id, pg.nama AS pengajar_nama, k.kapasitas, k.status,
            (SELECT COUNT(*) FROM kelas_peserta kp JOIN peserta p ON p.id = kp.peserta_id AND p.deleted_at IS NULL
              WHERE kp.kelas_id = k.id AND kp.status = 'Aktif') AS peserta
        FROM kelas k
        JOIN mata_pelajaran mp ON mp.id = k.mata_pelajaran_id
        LEFT JOIN pengajar pg ON pg.id = k.pengajar_id
        WHERE k.deleted_at IS NULL";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array> */
    public function semuaMapel(): array
    {
        return $this->pdo->query('SELECT id, kode, nama, ikon FROM mata_pelajaran ORDER BY urutan, id')->fetchAll();
    }

    public function mapelByNama(string $nama): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kode, nama FROM mata_pelajaran WHERE nama = :n');
        $st->execute(['n' => $nama]);
        $r = $st->fetch();
        // Collation tidak membedakan huruf besar/kecil; frontend memakai nama persis
        return $r && $r['nama'] === $nama ? $r : null;
    }

    /**
     * Daftar kelas. $filter: null = semua (Admin); ['pengajar' => id] = kelas yang diampu;
     * ['peserta' => id] = kelas tempat peserta terdaftar aktif.
     *
     * @return list<array>
     */
    public function daftar(?array $filter = null): array
    {
        $sql = self::SELECT;
        $param = [];
        if (isset($filter['pengajar'])) {
            $sql .= ' AND k.pengajar_id = :pg';
            $param['pg'] = $filter['pengajar'];
        } elseif (isset($filter['peserta'])) {
            $sql .= " AND k.id IN (SELECT kelas_id FROM kelas_peserta WHERE peserta_id = :ps AND status = 'Aktif')";
            $param['ps'] = $filter['peserta'];
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY k.id');
        $st->execute($param);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND k.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baris kelas (FOR UPDATE) sampai transaksi selesai. Hasil: kelas (tanpa join) atau null. */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, nama, kapasitas, pengajar_id, status FROM kelas WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /**
     * Jumlah peserta aktif, dibaca dengan kunci (data terbaru, bukan snapshot). Hanya baris keanggotaan kelas ini
     * yang dikunci — baris peserta di subquery tidak — agar tidak terjadi deadlock dengan perpindahan kelas.
     */
    public function jumlahPesertaTerkunci(int $kelasId): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM kelas_peserta kp
            WHERE kp.kelas_id = :k AND kp.status = 'Aktif' AND kp.peserta_id IN (SELECT id FROM peserta WHERE deleted_at IS NULL) FOR UPDATE");
        $st->execute(['k' => $kelasId]);
        return (int) $st->fetchColumn();
    }

    public function namaDipakai(string $nama, ?int $kecualiId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM kelas WHERE nama = :n AND deleted_at IS NULL AND id <> :id LIMIT 1');
        $st->execute(['n' => $nama, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    public function tambah(array $d): int
    {
        $st = $this->pdo->prepare('INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, keterangan, pengajar_id, kapasitas, status)
            VALUES (:kode, :nama, :mapel, :tingkat, :ket, :pg, :kap, :status)');
        $st->execute($this->param($d));
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE kelas SET kode = :kode, nama = :nama, mata_pelajaran_id = :mapel, tingkat = :tingkat,
            keterangan = :ket, pengajar_id = :pg, kapasitas = :kap, status = :status WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    /** Hapus lunak + seluruh keanggotaan aktif menjadi Keluar (peserta → "Belum ada kelas"). */
    public function hapusLunak(int $id): int
    {
        $st = $this->pdo->prepare("UPDATE kelas_peserta SET status = 'Keluar', keluar_pada = NOW() WHERE kelas_id = :id AND status = 'Aktif'");
        $st->execute(['id' => $id]);
        $keluar = $st->rowCount();
        $st = $this->pdo->prepare('UPDATE kelas SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
        return $keluar;
    }

    private function param(array $d): array
    {
        return ['kode' => $d['kode'], 'nama' => $d['nama'], 'mapel' => $d['mapelId'], 'tingkat' => $d['tingkat'],
            'ket' => $d['keterangan'] !== '' ? $d['keterangan'] : null, 'pg' => $d['pengajarId'], 'kap' => $d['kapasitas'], 'status' => $d['status']];
    }
}
