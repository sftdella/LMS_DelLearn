<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Pengumpulan tugas peserta + penilaiannya (pengumpulan_tugas, penilaian_tugas). */
final class PengumpulanRepository
{
    private const SELECT = "SELECT pt.id, pt.tugas_id, pt.peserta_id, pt.kelas_id, pt.metode, pt.teks, pt.berkas_id,
            DATE_FORMAT(pt.dikumpulkan_pada, '%Y-%m-%dT%H:%i:%s') AS dikumpulkan, pt.terlambat, pt.status,
            b.nama_asli AS file_nama, b.ukuran AS file_ukuran, b.mime AS file_mime,
            pn.nilai, pn.catatan, pn.dinilai_oleh_nama, DATE_FORMAT(pn.dinilai_pada, '%Y-%m-%dT%H:%i:%s') AS dinilai_pada
        FROM pengumpulan_tugas pt
        LEFT JOIN berkas b ON b.id = pt.berkas_id
        LEFT JOIN penilaian_tugas pn ON pn.pengumpulan_id = pt.id";

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE pt.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baris pengumpulan (kirim ulang vs penilaian tidak boleh bersilangan). */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, tugas_id, peserta_id, status FROM pengumpulan_tugas WHERE id = :id FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Pengumpulan seorang peserta untuk satu tugas (opsional dikunci). */
    public function milik(int $tugasId, int $pesertaId, bool $kunci = false): ?array
    {
        if ($kunci) {
            $st = $this->pdo->prepare('SELECT id, status FROM pengumpulan_tugas WHERE tugas_id = :t AND peserta_id = :p FOR UPDATE');
            $st->execute(['t' => $tugasId, 'p' => $pesertaId]);
            return $st->fetch() ?: null;
        }
        $st = $this->pdo->prepare(self::SELECT . ' WHERE pt.tugas_id = :t AND pt.peserta_id = :p');
        $st->execute(['t' => $tugasId, 'p' => $pesertaId]);
        return $st->fetch() ?: null;
    }

    /** Pengumpulan seorang peserta untuk beberapa tugas. @return array<int, array> per tugas_id */
    public function milikPeserta(int $pesertaId, array $tugasIds): array
    {
        if (!$tugasIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $tugasIds));
        $st = $this->pdo->prepare(self::SELECT . " WHERE pt.peserta_id = :p AND pt.tugas_id IN ({$in})");
        $st->execute(['p' => $pesertaId]);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['tugas_id']] = $r;
        }
        return $hasil;
    }

    /** Semua pengumpulan satu tugas. @return array<int, array> per peserta_id */
    public function daftarTugas(int $tugasId): array
    {
        $st = $this->pdo->prepare(self::SELECT . ' WHERE pt.tugas_id = :t ORDER BY pt.id');
        $st->execute(['t' => $tugasId]);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['peserta_id']] = $r;
        }
        return $hasil;
    }

    /** Jumlah pengumpulan (semua & belum dinilai) per tugas. @return array<int, array{total: int, perlu: int}> */
    public function hitungPerTugas(array $tugasIds): array
    {
        if (!$tugasIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $tugasIds));
        $hasil = [];
        foreach ($this->pdo->query("SELECT tugas_id, COUNT(*) AS total, SUM(status <> 'Dinilai') AS perlu
            FROM pengumpulan_tugas WHERE tugas_id IN ({$in}) GROUP BY tugas_id") as $r) {
            $hasil[(int) $r['tugas_id']] = ['total' => (int) $r['total'], 'perlu' => (int) $r['perlu']];
        }
        return $hasil;
    }

    /**
     * Simpan pengumpulan baru. Waktu & keterlambatan dihitung dari jam DATABASE:
     * terlambat bila waktu kirim melewati tenggat (tenggat berlaku sampai detik :59, sama dengan frontend).
     */
    public function tambah(int $tugasId, int $pesertaId, int $kelasId, string $metode, ?string $teks, ?int $berkasId): int
    {
        $st = $this->pdo->prepare("INSERT INTO pengumpulan_tugas (tugas_id, peserta_id, kelas_id, metode, teks, berkas_id, dikumpulkan_pada, terlambat, status)
            SELECT :t, :p, :k, :m, :teks, :b, NOW(), NOW() > DATE_ADD(t.deadline, INTERVAL 59 SECOND), 'Dikumpulkan' FROM tugas t WHERE t.id = :t2");
        $st->execute(['t' => $tugasId, 'p' => $pesertaId, 'k' => $kelasId, 'm' => $metode, 'teks' => $teks, 'b' => $berkasId, 't2' => $tugasId]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Kirim ulang (belum dinilai): jawaban, waktu kirim & keterlambatan diperbarui. */
    public function ubah(int $id, int $kelasId, string $metode, ?string $teks, ?int $berkasId): void
    {
        $st = $this->pdo->prepare("UPDATE pengumpulan_tugas pt JOIN tugas t ON t.id = pt.tugas_id
            SET pt.kelas_id = :k, pt.metode = :m, pt.teks = :teks, pt.berkas_id = :b, pt.dikumpulkan_pada = NOW(),
                pt.terlambat = NOW() > DATE_ADD(t.deadline, INTERVAL 59 SECOND), pt.status = 'Dikumpulkan'
            WHERE pt.id = :id AND pt.status = 'Dikumpulkan'");
        $st->execute(['k' => $kelasId, 'm' => $metode, 'teks' => $teks, 'b' => $berkasId, 'id' => $id]);
    }

    /** Beri / ubah nilai: penilaian (1 per pengumpulan) + status pengumpulan "Dinilai". Dipanggil di dalam transaksi. */
    public function nilai(int $pengumpulanId, int $nilai, ?string $catatan, int $userId, string $namaPenilai): void
    {
        $st = $this->pdo->prepare('INSERT INTO penilaian_tugas (pengumpulan_id, nilai, catatan, dinilai_oleh, dinilai_oleh_nama, dinilai_pada)
            VALUES (:p, :n, :c, :u, :nama, NOW())
            ON DUPLICATE KEY UPDATE nilai = VALUES(nilai), catatan = VALUES(catatan), dinilai_oleh = VALUES(dinilai_oleh),
                dinilai_oleh_nama = VALUES(dinilai_oleh_nama), dinilai_pada = VALUES(dinilai_pada)');
        $st->execute(['p' => $pengumpulanId, 'n' => $nilai, 'c' => $catatan, 'u' => $userId, 'nama' => $namaPenilai]);
        $st = $this->pdo->prepare("UPDATE pengumpulan_tugas SET status = 'Dinilai' WHERE id = :id");
        $st->execute(['id' => $pengumpulanId]);
    }
}
