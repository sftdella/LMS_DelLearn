<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel tugas (+ metadata dokumentasi soal). Tugas terhapus lunak / milik kelas terhapus tidak dikembalikan. */
final class TugasRepository
{
    private const SELECT = "SELECT t.id, t.kelas_id, t.pertemuan_id, t.judul, t.deskripsi, t.soal, t.file_soal_id, t.metode,
            DATE_FORMAT(t.deadline, '%Y-%m-%dT%H:%i') AS deadline, t.status,
            b.nama_asli AS file_nama, b.ukuran AS file_ukuran, b.mime AS file_mime
        FROM tugas t
        JOIN kelas k ON k.id = t.kelas_id AND k.deleted_at IS NULL
        LEFT JOIN berkas b ON b.id = t.file_soal_id
        WHERE t.deleted_at IS NULL";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * $filter: kelas (id), pengajar (id → kelas yang diampu), pertemuan (id), status (teks), tanpaDraft (bool).
     *
     * @return list<array>
     */
    public function daftar(array $filter = []): array
    {
        $sql = self::SELECT;
        $param = [];
        if (isset($filter['kelas'])) {
            $sql .= ' AND t.kelas_id = :k';
            $param['k'] = $filter['kelas'];
        }
        if (isset($filter['pengajar'])) {
            $sql .= ' AND k.pengajar_id = :pg';
            $param['pg'] = $filter['pengajar'];
        }
        if (isset($filter['pertemuan'])) {
            $sql .= ' AND t.pertemuan_id = :pt';
            $param['pt'] = $filter['pertemuan'];
        }
        if (isset($filter['status'])) {
            $sql .= ' AND t.status = :s';
            $param['s'] = $filter['status'];
        }
        if (!empty($filter['tanpaDraft'])) {
            $sql .= " AND t.status <> 'Draft'";
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY t.kelas_id, t.id');
        $st->execute($param);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND t.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci tulis (ubah/hapus tugas). */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kelas_id, status FROM tugas WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /**
     * Kunci baca (pengumpulan): status/metode tugas yang dipakai adalah yang terbaru, dan tugas tidak dapat diubah
     * (mis. ditutup) sampai pengumpulan ini selesai disimpan.
     */
    public function kunciBaca(int $id): ?array
    {
        $st = $this->pdo->prepare("SELECT id, kelas_id, pertemuan_id, metode, status, deadline FROM tugas
            WHERE id = :id AND deleted_at IS NULL LOCK IN SHARE MODE");
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function judulDipakai(int $kelasId, string $judul, ?int $kecualiId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM tugas WHERE kelas_id = :k AND judul = :j AND deleted_at IS NULL AND id <> :id LIMIT 1');
        $st->execute(['k' => $kelasId, 'j' => $judul, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    public function tambah(array $d, int $pembuat): int
    {
        $st = $this->pdo->prepare('INSERT INTO tugas (kelas_id, pertemuan_id, judul, deskripsi, soal, file_soal_id, metode, deadline, status, dibuat_oleh)
            VALUES (:k, :pt, :judul, :desk, :soal, :file, :metode, :deadline, :status, :oleh)');
        $st->execute($this->param($d) + ['oleh' => $pembuat]);
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE tugas SET kelas_id = :k, pertemuan_id = :pt, judul = :judul, deskripsi = :desk, soal = :soal,
            file_soal_id = :file, metode = :metode, deadline = :deadline, status = :status WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    public function hapusLunak(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE tugas SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
    }

    private function param(array $d): array
    {
        return ['k' => $d['kelasId'], 'pt' => $d['pertemuanId'], 'judul' => $d['judul'], 'desk' => $d['deskripsi'],
            'soal' => $d['soal'] !== '' ? $d['soal'] : null, 'file' => $d['fileSoalId'], 'metode' => $d['metode'],
            'deadline' => str_replace('T', ' ', $d['deadline']) . ':00', 'status' => $d['status']];
    }
}
