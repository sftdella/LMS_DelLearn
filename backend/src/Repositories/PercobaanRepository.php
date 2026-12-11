<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Percobaan pengerjaan (Pretest/Aktivitas/Latihan/Kuis/TO) + jawaban per soal & per butir aktivitas.
 * Semua waktu dihitung oleh MariaDB (NOW(), TIMESTAMPDIFF) agar tidak bergantung jam/zona waktu PHP.
 */
final class PercobaanRepository
{
    private const KOLOM = 'p.id, p.evaluasi_id, p.peserta_id, p.kelas_id, p.percobaan_ke, p.status, p.mulai, p.selesai, p.batas_menit,
            p.durasi_detik, p.benar, p.salah, p.kosong, p.total, p.skor, p.skor_terbaik_warisan, p.sumber,
            TIMESTAMPDIFF(SECOND, p.mulai, NOW()) AS detik_berjalan';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function cari(int $id, bool $kunci = false): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . ' FROM percobaan p WHERE p.id = :id' . ($kunci ? ' FOR UPDATE' : ''));
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Percobaan yang sedang dikerjakan (paling banyak satu — dijaga UNIQUE uq_percobaan_satu_aktif). */
    public function aktif(int $pesertaId, int $evaluasiId, bool $kunci = false): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . " FROM percobaan p WHERE p.peserta_id = :p AND p.evaluasi_id = :e AND p.status = 'Sedang dikerjakan'"
            . ($kunci ? ' FOR UPDATE' : ''));
        $st->execute(['p' => $pesertaId, 'e' => $evaluasiId]);
        return $st->fetch() ?: null;
    }

    /** Semua percobaan seorang peserta untuk daftar evaluasi. @return array<int, list<array>> evaluasi_id → percobaan (urut percobaan_ke) */
    public function milikPeserta(int $pesertaId, array $evaluasiIds): array
    {
        if (!$evaluasiIds) {
            return [];
        }
        $in = implode(',', array_map('intval', $evaluasiIds));
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . " FROM percobaan p WHERE p.peserta_id = :p AND p.evaluasi_id IN ({$in}) ORDER BY p.evaluasi_id, p.percobaan_ke");
        $st->execute(['p' => $pesertaId]);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['evaluasi_id']][] = $r;
        }
        return $hasil;
    }

    /** Semua percobaan satu evaluasi (pemantauan). @return array<int, list<array>> peserta_id → percobaan */
    public function milikEvaluasi(int $evaluasiId): array
    {
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . ' FROM percobaan p WHERE p.evaluasi_id = :e ORDER BY p.peserta_id, p.percobaan_ke');
        $st->execute(['e' => $evaluasiId]);
        $hasil = [];
        foreach ($st->fetchAll() as $r) {
            $hasil[(int) $r['peserta_id']][] = $r;
        }
        return $hasil;
    }

    /**
     * Percobaan berbatas waktu yang waktunya sudah habis (lewat batas + toleransi) dan belum dikirim.
     * @param list<int>|null $evaluasiIds null = semua evaluasi
     * @return list<int> id percobaan
     */
    public function kedaluwarsa(?int $pesertaId, ?array $evaluasiIds, int $toleransiDetik): array
    {
        $sql = "SELECT p.id FROM percobaan p WHERE p.status = 'Sedang dikerjakan' AND p.batas_menit > 0
            AND TIMESTAMPDIFF(SECOND, p.mulai, NOW()) > p.batas_menit * 60 + :t";
        $param = ['t' => $toleransiDetik];
        if ($pesertaId !== null) {
            $sql .= ' AND p.peserta_id = :p';
            $param['p'] = $pesertaId;
        }
        if ($evaluasiIds !== null) {
            if (!$evaluasiIds) {
                return [];
            }
            $sql .= ' AND p.evaluasi_id IN (' . implode(',', array_map('intval', $evaluasiIds)) . ')';
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($param);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function nomorBerikut(int $pesertaId, int $evaluasiId): int
    {
        $st = $this->pdo->prepare('SELECT COALESCE(MAX(percobaan_ke), 0) + 1 FROM percobaan WHERE peserta_id = :p AND evaluasi_id = :e');
        $st->execute(['p' => $pesertaId, 'e' => $evaluasiId]);
        return (int) $st->fetchColumn();
    }

    public function tambah(int $evaluasiId, int $pesertaId, int $kelasId, int $ke, int $batasMenit): int
    {
        $this->pdo->prepare("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai, batas_menit)
            VALUES (:e, :p, :k, :ke, 'Sedang dikerjakan', NOW(), :b)")
            ->execute(['e' => $evaluasiId, 'p' => $pesertaId, 'k' => $kelasId, 'ke' => $ke, 'b' => $batasMenit]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Aktivitas: percobaan yang belum dikirim dipakai ulang sebagai percobaan baru (waktu mulai diatur ulang). */
    public function mulaiUlang(int $id): void
    {
        $this->pdo->prepare('UPDATE percobaan SET mulai = NOW() WHERE id = :id')->execute(['id' => $id]);
    }

    /**
     * Akhiri percobaan. $selesai null = NOW(); selain itu ekspresi waktu tetap "mulai + batas" (waktu habis).
     * @param array{benar: int, salah: int, kosong: int, total: int, skor: int} $n
     */
    public function selesaikan(int $id, array $n, bool $waktuHabis = false, ?int $durasiDetik = null): void
    {
        $selesai = $waktuHabis ? 'LEAST(NOW(), DATE_ADD(mulai, INTERVAL batas_menit MINUTE))' : 'NOW()';
        $this->pdo->prepare("UPDATE percobaan SET status = 'Selesai', selesai = {$selesai}, benar = :b, salah = :s, kosong = :k, total = :t, skor = :sk,
                durasi_detik = COALESCE(:d, TIMESTAMPDIFF(SECOND, mulai, {$selesai}))
            WHERE id = :id AND status = 'Sedang dikerjakan'")
            ->execute(['b' => $n['benar'], 's' => $n['salah'], 'k' => $n['kosong'], 't' => $n['total'], 'sk' => $n['skor'], 'd' => $durasiDetik, 'id' => $id]);
    }

    // ------------------------------------------------------------------ jawaban per soal

    /** @param list<array{soal: int, urutan: int, kiri: ?int}> $baris */
    public function buatJawabanSoal(int $percobaanId, array $baris): void
    {
        $st = $this->pdo->prepare('INSERT INTO jawaban_peserta (percobaan_id, soal_id, urutan, opsi_kiri_id) VALUES (:p, :s, :u, :k)');
        foreach ($baris as $b) {
            $st->execute(['p' => $percobaanId, 's' => $b['soal'], 'u' => $b['urutan'], 'k' => $b['kiri']]);
        }
    }

    /** @return list<array> jawaban_peserta satu percobaan (urut nomor soal, lalu pernyataan kiri) */
    public function jawabanSoal(int $percobaanId): array
    {
        $st = $this->pdo->prepare('SELECT id, soal_id, urutan, opsi_kiri_id, opsi_id, is_benar, dijawab_pada FROM jawaban_peserta
            WHERE percobaan_id = :p ORDER BY urutan, opsi_kiri_id');
        $st->execute(['p' => $percobaanId]);
        return $st->fetchAll();
    }

    public function aturJawabanSoal(int $jawabanId, ?int $opsiId): void
    {
        $this->pdo->prepare('UPDATE jawaban_peserta SET opsi_id = :o, dijawab_pada = IF(:o2 IS NULL, NULL, NOW()) WHERE id = :id')
            ->execute(['o' => $opsiId, 'o2' => $opsiId, 'id' => $jawabanId]);
    }

    /** @param array<int, bool> $benar jawaban_peserta.id → benar */
    public function tandaiJawabanSoal(array $benar): void
    {
        $st = $this->pdo->prepare('UPDATE jawaban_peserta SET is_benar = :b WHERE id = :id');
        foreach ($benar as $id => $b) {
            $st->execute(['b' => $b ? 1 : 0, 'id' => $id]);
        }
    }

    // ------------------------------------------------------------------ jawaban aktivitas

    /** @param list<array> $baris kolom: item, jitem, kategori, opsi, posisi, bool, teks, benar */
    public function simpanJawabanAktivitas(int $percobaanId, array $baris): void
    {
        $st = $this->pdo->prepare('INSERT INTO jawaban_aktivitas (percobaan_id, item_id, jawaban_item_id, jawaban_kategori_id, jawaban_opsi_id,
                jawaban_posisi, jawaban_bool, jawaban_teks, is_benar)
            VALUES (:p, :i, :ji, :jk, :jo, :jp, :jb, :jt, :b)');
        foreach ($baris as $b) {
            $st->execute(['p' => $percobaanId, 'i' => $b['item'], 'ji' => $b['jitem'] ?? null, 'jk' => $b['kategori'] ?? null, 'jo' => $b['opsi'] ?? null,
                'jp' => $b['posisi'] ?? null, 'jb' => isset($b['bool']) ? ($b['bool'] ? 1 : 0) : null, 'jt' => $b['teks'] ?? null, 'b' => $b['benar'] ? 1 : 0]);
        }
    }

    /** @return list<array> */
    public function jawabanAktivitas(int $percobaanId): array
    {
        $st = $this->pdo->prepare('SELECT ja.id, ja.item_id, ja.jawaban_item_id, ja.jawaban_kategori_id, ja.jawaban_opsi_id, ja.jawaban_posisi,
                ja.jawaban_bool, ja.jawaban_teks, ja.is_benar
            FROM jawaban_aktivitas ja JOIN aktivitas_item i ON i.id = ja.item_id WHERE ja.percobaan_id = :p ORDER BY i.urutan, i.id');
        $st->execute(['p' => $percobaanId]);
        return $st->fetchAll();
    }
}
