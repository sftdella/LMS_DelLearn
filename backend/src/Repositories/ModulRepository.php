<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel modul + file modul (modul_file → berkas). Modul terhapus lunak / milik kelas terhapus tidak dikembalikan. */
final class ModulRepository
{
    private const SELECT = "SELECT m.id, m.kelas_id, m.pertemuan_id, m.judul, m.deskripsi, m.format, m.isi, m.contoh, m.rangkuman, m.status,
            bp.id AS pdf_id, bp.nama_asli AS pdf_nama, bp.ukuran AS pdf_ukuran, bp.mime AS pdf_mime,
            bg.id AS gambar_id, bg.nama_asli AS gambar_nama, bg.ukuran AS gambar_ukuran, bg.mime AS gambar_mime, mfg.keterangan AS gambar_keterangan
        FROM modul m
        JOIN kelas k ON k.id = m.kelas_id AND k.deleted_at IS NULL
        LEFT JOIN modul_file mfp ON mfp.modul_id = m.id AND mfp.peran = 'pdf'
        LEFT JOIN berkas bp ON bp.id = mfp.berkas_id
        LEFT JOIN modul_file mfg ON mfg.modul_id = m.id AND mfg.peran = 'gambar'
        LEFT JOIN berkas bg ON bg.id = mfg.berkas_id
        WHERE m.deleted_at IS NULL";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * $filter: kelas (id), pengajar (id → kelas yang diampu), pertemuan (id), hanyaAktif (bool).
     *
     * @return list<array>
     */
    public function daftar(array $filter = []): array
    {
        $sql = self::SELECT;
        $param = [];
        if (isset($filter['kelas'])) {
            $sql .= ' AND m.kelas_id = :k';
            $param['k'] = $filter['kelas'];
        }
        if (isset($filter['pengajar'])) {
            $sql .= ' AND k.pengajar_id = :pg';
            $param['pg'] = $filter['pengajar'];
        }
        if (isset($filter['pertemuan'])) {
            $sql .= ' AND m.pertemuan_id = :pt';
            $param['pt'] = $filter['pertemuan'];
        }
        if (!empty($filter['hanyaAktif'])) {
            $sql .= " AND m.status = 'Aktif'";
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY m.kelas_id, m.id');
        $st->execute($param);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND m.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kelas_id, judul FROM modul WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function judulDipakai(int $kelasId, string $judul, ?int $kecualiId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM modul WHERE kelas_id = :k AND judul = :j AND deleted_at IS NULL AND id <> :id LIMIT 1');
        $st->execute(['k' => $kelasId, 'j' => $judul, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    public function tambah(array $d, int $pembuat): int
    {
        $st = $this->pdo->prepare('INSERT INTO modul (kelas_id, pertemuan_id, judul, deskripsi, format, isi, contoh, rangkuman, status, dibuat_oleh)
            VALUES (:k, :pt, :judul, :desk, :format, :isi, :contoh, :rangkuman, :status, :oleh)');
        $st->execute($this->param($d) + ['oleh' => $pembuat]);
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE modul SET kelas_id = :k, pertemuan_id = :pt, judul = :judul, deskripsi = :desk, format = :format,
            isi = :isi, contoh = :contoh, rangkuman = :rangkuman, status = :status WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    /** Pasang file modul untuk satu peran (pdf/gambar), menggantikan yang lama. Berkas lama TIDAK dihapus. */
    public function pasangFile(int $modulId, string $peran, ?int $berkasId, ?string $keterangan = null): void
    {
        $st = $this->pdo->prepare('DELETE FROM modul_file WHERE modul_id = :m AND peran = :p');
        $st->execute(['m' => $modulId, 'p' => $peran]);
        if ($berkasId !== null) {
            $st = $this->pdo->prepare('INSERT INTO modul_file (modul_id, berkas_id, peran, keterangan) VALUES (:m, :b, :p, :ket)');
            $st->execute(['m' => $modulId, 'b' => $berkasId, 'p' => $peran, 'ket' => $keterangan !== '' ? $keterangan : null]);
        }
    }

    public function hapusLunak(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE modul SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
    }

    private function param(array $d): array
    {
        $kosong = fn (string $v) => $v !== '' ? $v : null;
        return ['k' => $d['kelasId'], 'pt' => $d['pertemuanId'], 'judul' => $d['judul'], 'desk' => $d['deskripsi'], 'format' => $d['format'],
            'isi' => $kosong($d['isi']), 'contoh' => $kosong($d['contoh']), 'rangkuman' => $kosong($d['rangkuman']), 'status' => $d['status']];
    }
}
