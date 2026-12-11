<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/** Tabel berkas (metadata file) + pemakaiannya di tabel lain. Isi file ada di folder storage, bukan di database. */
final class BerkasRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tambah(string $nama, string $path, string $mime, int $ukuran, string $sha, int $userId): int
    {
        $st = $this->pdo->prepare("INSERT INTO berkas (nama_asli, path_simpan, mime, ukuran, sha256, sumber, diunggah_oleh)
            VALUES (:nama, :path, :mime, :ukuran, :sha, 'upload', :user)");
        $st->execute(['nama' => $nama, 'path' => $path, 'mime' => $mime, 'ukuran' => $ukuran, 'sha' => $sha, 'user' => $userId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, nama_asli, path_simpan, mime, ukuran, diunggah_oleh FROM berkas WHERE id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Modul (belum dihapus) yang memakai berkas ini. @return list<array> */
    public function modulPemakai(int $berkasId): array
    {
        $st = $this->pdo->prepare('SELECT m.id, m.kelas_id, m.pertemuan_id, m.status, mf.peran FROM modul_file mf
            JOIN modul m ON m.id = mf.modul_id AND m.deleted_at IS NULL WHERE mf.berkas_id = :b');
        $st->execute(['b' => $berkasId]);
        return $st->fetchAll();
    }

    /**
     * Berkas sudah dipakai di tempat lain selain modul $kecualiModul? (modul lain — termasuk yang terhapus lunak —,
     * dokumentasi soal tugas, jawaban tugas, gambar aktivitas). Satu berkas hanya boleh punya satu pemilik.
     */
    public function dipakaiDiLuar(int $berkasId, ?int $kecualiModul): bool
    {
        $st = $this->pdo->prepare('SELECT
            (SELECT COUNT(*) FROM modul_file WHERE berkas_id = :b1 AND modul_id <> :m)
          + (SELECT COUNT(*) FROM tugas WHERE file_soal_id = :b2)
          + (SELECT COUNT(*) FROM pengumpulan_tugas WHERE berkas_id = :b3)
          + (SELECT COUNT(*) FROM aktivitas_item WHERE gambar_berkas_id = :b4)');
        $st->execute(['b1' => $berkasId, 'b2' => $berkasId, 'b3' => $berkasId, 'b4' => $berkasId, 'm' => $kecualiModul ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    /**
     * Aktivitas (evaluasi belum dihapus) yang memakai berkas ini sebagai gambar kartu — termasuk butir lama yang
     * diganti (agar hasil pengerjaan lama tetap bisa menampilkan gambarnya). @return list<int>
     */
    public function aktivitasPemakai(int $berkasId): array
    {
        $st = $this->pdo->prepare('SELECT DISTINCT ai.evaluasi_id FROM aktivitas_item ai
            JOIN evaluasi e ON e.id = ai.evaluasi_id AND e.deleted_at IS NULL WHERE ai.gambar_berkas_id = :b');
        $st->execute(['b' => $berkasId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Tugas (belum dihapus) yang memakai berkas ini sebagai dokumentasi soal. @return list<int> */
    public function tugasPemakai(int $berkasId): array
    {
        $st = $this->pdo->prepare('SELECT id FROM tugas WHERE file_soal_id = :b AND deleted_at IS NULL');
        $st->execute(['b' => $berkasId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Pengumpulan tugas yang memakai berkas ini sebagai file jawaban. @return list<array{id: int, tugas_id: int, peserta_id: int}> */
    public function pengumpulanPemakai(int $berkasId): array
    {
        $st = $this->pdo->prepare('SELECT id, tugas_id, peserta_id FROM pengumpulan_tugas WHERE berkas_id = :b');
        $st->execute(['b' => $berkasId]);
        return $st->fetchAll();
    }

    /**
     * Berkas dipakai di tempat lain selain dokumentasi soal tugas $kecualiTugas / file jawaban pengumpulan
     * $kecualiPengumpulan (modul, aktivitas, tugas lain, pengumpulan lain)? Satu berkas = satu pemilik.
     */
    public function dipakaiSelainTugas(int $berkasId, ?int $kecualiTugas, ?int $kecualiPengumpulan): bool
    {
        $st = $this->pdo->prepare('SELECT
            (SELECT COUNT(*) FROM modul_file WHERE berkas_id = :b1)
          + (SELECT COUNT(*) FROM tugas WHERE file_soal_id = :b2 AND id <> :t)
          + (SELECT COUNT(*) FROM pengumpulan_tugas WHERE berkas_id = :b3 AND id <> :p)
          + (SELECT COUNT(*) FROM aktivitas_item WHERE gambar_berkas_id = :b4)');
        $st->execute(['b1' => $berkasId, 'b2' => $berkasId, 'b3' => $berkasId, 'b4' => $berkasId, 't' => $kecualiTugas ?? 0, 'p' => $kecualiPengumpulan ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }

    /** Berkas dipakai di luar aktivitas $kecualiEvaluasi (modul, tugas, jawaban tugas, aktivitas lain)? */
    public function dipakaiSelainAktivitas(int $berkasId, ?int $kecualiEvaluasi): bool
    {
        $st = $this->pdo->prepare('SELECT
            (SELECT COUNT(*) FROM modul_file WHERE berkas_id = :b1)
          + (SELECT COUNT(*) FROM tugas WHERE file_soal_id = :b2)
          + (SELECT COUNT(*) FROM pengumpulan_tugas WHERE berkas_id = :b3)
          + (SELECT COUNT(*) FROM aktivitas_item WHERE gambar_berkas_id = :b4 AND evaluasi_id <> :e)');
        $st->execute(['b1' => $berkasId, 'b2' => $berkasId, 'b3' => $berkasId, 'b4' => $berkasId, 'e' => $kecualiEvaluasi ?? 0]);
        return (int) $st->fetchColumn() > 0;
    }
}
