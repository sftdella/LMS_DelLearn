<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel peserta + keanggotaan kelas (kelas_peserta). Data terhapus lunak tidak pernah dikembalikan. */
final class PesertaRepository
{
    private const SELECT = "SELECT p.id, p.nis, p.nama, p.email, p.sekolah, p.gender, p.status, p.user_id, kp.kelas_id
        FROM peserta p
        LEFT JOIN kelas_peserta kp ON kp.peserta_id = p.id AND kp.status = 'Aktif'
            AND kp.kelas_id IN (SELECT id FROM kelas WHERE deleted_at IS NULL)
        WHERE p.deleted_at IS NULL";

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * $filter: ['kelas' => id] peserta aktif kelas itu; ['tanpaKelas' => true]; ['pengajar' => id] peserta aktif di
     * kelas yang diampu; ['peserta' => id] hanya dirinya. Boleh digabung (mis. pengajar + kelas).
     *
     * @return list<array>
     */
    public function daftar(array $filter = []): array
    {
        $sql = self::SELECT;
        $param = [];
        if (isset($filter['kelas'])) {
            $sql .= ' AND kp.kelas_id = :k';
            $param['k'] = $filter['kelas'];
        }
        if (!empty($filter['tanpaKelas'])) {
            $sql .= ' AND kp.kelas_id IS NULL';
        }
        if (isset($filter['pengajar'])) {
            $sql .= ' AND kp.kelas_id IN (SELECT id FROM kelas WHERE pengajar_id = :pg AND deleted_at IS NULL)';
            $param['pg'] = $filter['pengajar'];
        }
        if (isset($filter['peserta'])) {
            $sql .= ' AND p.id = :ps';
            $param['ps'] = $filter['peserta'];
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY p.id');
        $st->execute($param);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND p.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baris peserta (FOR UPDATE): perubahan kelas satu peserta tidak boleh berjalan bersamaan. */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, nama FROM peserta WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** ID kelas aktif peserta (dibaca dengan kunci) atau null. */
    public function kelasAktifTerkunci(int $pesertaId): ?int
    {
        $st = $this->pdo->prepare("SELECT kelas_id FROM kelas_peserta WHERE peserta_id = :p AND status = 'Aktif' FOR UPDATE");
        $st->execute(['p' => $pesertaId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    public function emailDipakai(string $email, ?int $kecualiId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM peserta WHERE email = :e AND deleted_at IS NULL AND id <> :id LIMIT 1');
        $st->execute(['e' => $email, 'id' => $kecualiId ?? 0]);
        return $st->fetchColumn() !== false;
    }

    /**
     * NIS baru = NIS angka terbesar + 1 (awal 20260001, sama dengan buatNisBaru() frontend). Termasuk peserta yang
     * sudah dihapus, sehingga NIS tidak pernah dipakai ulang. WAJIB dipanggil saat kunci 'dellearn:nis' dipegang.
     */
    public function nisBaru(): string
    {
        $max = $this->pdo->query("SELECT MAX(CAST(nis AS UNSIGNED)) FROM peserta WHERE nis REGEXP '^[0-9]{1,18}$'")->fetchColumn();
        return $max ? (string) ((int) $max + 1) : '20260001';
    }

    /** Kunci bernama MySQL (antar koneksi). Hasil true bila didapat dalam $detik. */
    public function ambilKunci(string $nama, int $detik = 10): bool
    {
        $st = $this->pdo->prepare('SELECT GET_LOCK(:n, :d)');
        $st->execute(['n' => $nama, 'd' => $detik]);
        return (int) $st->fetchColumn() === 1;
    }

    public function lepasKunci(string $nama): void
    {
        $st = $this->pdo->prepare('SELECT RELEASE_LOCK(:n)');
        $st->execute(['n' => $nama]);
    }

    public function tambah(string $nis, array $d): int
    {
        $st = $this->pdo->prepare('INSERT INTO peserta (nis, nama, email, sekolah, gender, status) VALUES (:nis, :nama, :email, :sekolah, :gender, :status)');
        $st->execute(['nis' => $nis] + $this->param($d));
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE peserta SET nama = :nama, email = :email, sekolah = :sekolah, gender = :gender, status = :status
            WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    /** Keanggotaan aktif → Keluar (riwayat tetap tersimpan). */
    public function keluarkan(int $pesertaId): int
    {
        $st = $this->pdo->prepare("UPDATE kelas_peserta SET status = 'Keluar', keluar_pada = NOW() WHERE peserta_id = :p AND status = 'Aktif'");
        $st->execute(['p' => $pesertaId]);
        return $st->rowCount();
    }

    public function masukkan(int $pesertaId, int $kelasId): void
    {
        $st = $this->pdo->prepare('INSERT INTO kelas_peserta (kelas_id, peserta_id, status, bergabung_pada) VALUES (:k, :p, \'Aktif\', NOW())');
        $st->execute(['k' => $kelasId, 'p' => $pesertaId]);
    }

    public function hapusLunak(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE peserta SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id]);
    }

    private function param(array $d): array
    {
        return ['nama' => $d['nama'], 'email' => $d['email'], 'sekolah' => $d['sekolah'] !== '' ? $d['sekolah'] : null,
            'gender' => $d['gender'] !== '' ? $d['gender'] : null, 'status' => $d['status']];
    }
}
