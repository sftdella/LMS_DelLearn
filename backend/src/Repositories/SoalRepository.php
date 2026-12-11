<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Tabel soal, opsi_jawaban, evaluasi_soal. Soal yang SUDAH dijawab (ada baris jawaban_peserta) tidak boleh
 * diubah isinya (trigger database) — perubahan dibuat sebagai versi baru (induk_id → soal lama).
 */
final class SoalRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Soal milik evaluasi, urut evaluasi_soal.urutan. @return list<array> baris soal */
    public function idEvaluasi(int $evaluasiId): array
    {
        $st = $this->pdo->prepare('SELECT soal_id FROM evaluasi_soal WHERE evaluasi_id = :e ORDER BY urutan, soal_id');
        $st->execute(['e' => $evaluasiId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Soal (+ opsi) untuk daftar ID, dalam urutan ID yang diminta.
     *
     * @param list<int> $ids
     * @return list<array{soal: array, opsi: list<array>}>
     */
    public function ambil(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $soal = [];
        foreach ($this->pdo->query("SELECT id, tipe, teks, pembahasan, mata_pelajaran_id, kelas_id, ref_bank, induk_id, hash_konten, deleted_at
            FROM soal WHERE id IN ({$in})") as $r) {
            $soal[(int) $r['id']] = ['soal' => $r, 'opsi' => []];
        }
        foreach ($this->pdo->query("SELECT id, soal_id, urutan, teks, teks_kiri, is_benar FROM opsi_jawaban WHERE soal_id IN ({$in}) ORDER BY soal_id, urutan") as $o) {
            $soal[(int) $o['soal_id']]['opsi'][] = $o;
        }
        $hasil = [];
        foreach ($ids as $id) {
            if (isset($soal[(int) $id])) {
                $hasil[] = $soal[(int) $id];
            }
        }
        return $hasil;
    }

    /** Jumlah soal per evaluasi. @param list<int> $ids @return array<int, int> */
    public function jumlahPerEvaluasi(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $hasil = [];
        foreach ($this->pdo->query("SELECT evaluasi_id, COUNT(*) n FROM evaluasi_soal WHERE evaluasi_id IN ({$in}) GROUP BY evaluasi_id") as $r) {
            $hasil[(int) $r['evaluasi_id']] = (int) $r['n'];
        }
        return $hasil;
    }

    /** Soal sudah dipakai jawaban peserta (termasuk percobaan yang sedang berjalan)? */
    public function sudahDijawab(int $soalId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM jawaban_peserta WHERE soal_id = :s LIMIT 1');
        $st->execute(['s' => $soalId]);
        return $st->fetchColumn() !== false;
    }

    /** Soal dipakai evaluasi lain (selain $kecuali)? */
    public function dipakaiEvaluasiLain(int $soalId, int $kecuali): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM evaluasi_soal WHERE soal_id = :s AND evaluasi_id <> :e LIMIT 1');
        $st->execute(['s' => $soalId, 'e' => $kecuali]);
        return $st->fetchColumn() !== false;
    }

    /** Soal baru (milik kelas) beserta pilihan jawabannya. $s = soal ternormalisasi. */
    public function tambah(array $s, int $kelasId, ?int $indukId, ?string $refBank, int $pembuat): int
    {
        $st = $this->pdo->prepare('INSERT INTO soal (tipe, teks, pembahasan, kelas_id, ref_bank, induk_id, hash_konten, dibuat_oleh)
            VALUES (:tipe, :teks, :pembahasan, :kelas, :ref, :induk, :hash, :pembuat)');
        $st->execute(['tipe' => $s['tipe'], 'teks' => $s['teks'], 'pembahasan' => $s['pembahasan'] !== '' ? $s['pembahasan'] : null,
            'kelas' => $kelasId, 'ref' => $refBank, 'induk' => $indukId, 'hash' => \DelLearn\Services\SoalAturan::hash($s), 'pembuat' => $pembuat]);
        $id = (int) $this->pdo->lastInsertId();
        $this->tulisOpsi($id, $s);
        return $id;
    }

    /** Ubah isi soal yang BELUM pernah dijawab (pilihan jawaban ditulis ulang). */
    public function ubah(int $id, array $s): void
    {
        $st = $this->pdo->prepare('UPDATE soal SET tipe = :tipe, teks = :teks, pembahasan = :pembahasan, hash_konten = :hash, deleted_at = NULL WHERE id = :id');
        $st->execute(['tipe' => $s['tipe'], 'teks' => $s['teks'], 'pembahasan' => $s['pembahasan'] !== '' ? $s['pembahasan'] : null,
            'hash' => \DelLearn\Services\SoalAturan::hash($s), 'id' => $id]);
        $this->pdo->prepare('DELETE FROM opsi_jawaban WHERE soal_id = :id')->execute(['id' => $id]);
        $this->tulisOpsi($id, $s);
    }

    private function tulisOpsi(int $soalId, array $s): void
    {
        $st = $this->pdo->prepare('INSERT INTO opsi_jawaban (soal_id, urutan, teks, teks_kiri, is_benar) VALUES (:s, :u, :t, :k, :b)');
        if ($s['tipe'] === 'jodoh') {
            foreach ($s['kiri'] as $i => $kiri) {
                $st->execute(['s' => $soalId, 'u' => $i + 1, 't' => $s['opsi'][$s['kunci'][$i]], 'k' => $kiri, 'b' => 1]);
            }
            return;
        }
        foreach ($s['opsi'] as $i => $teks) {
            $st->execute(['s' => $soalId, 'u' => $i + 1, 't' => $teks, 'k' => null, 'b' => (int) ($i === $s['kunci'])]);
        }
    }

    /** Ganti seluruh susunan soal evaluasi. @param list<int> $ids urut */
    public function pasang(int $evaluasiId, array $ids): void
    {
        $this->pdo->prepare('DELETE FROM evaluasi_soal WHERE evaluasi_id = :e')->execute(['e' => $evaluasiId]);
        $st = $this->pdo->prepare('INSERT INTO evaluasi_soal (evaluasi_id, soal_id, urutan) VALUES (:e, :s, :u)');
        foreach (array_values($ids) as $i => $id) {
            $st->execute(['e' => $evaluasiId, 's' => $id, 'u' => $i + 1]);
        }
    }

    /**
     * Bereskan soal milik kelas yang tidak lagi dipakai: belum pernah dijawab → dihapus (pilihan ikut terhapus);
     * sudah dijawab → hapus lunak (riwayat jawaban tetap utuh). Soal bank (kelas_id NULL) tidak pernah disentuh.
     *
     * @param list<int> $ids kandidat
     */
    public function bereskanYatim(array $ids): void
    {
        foreach (array_unique($ids) as $id) {
            $st = $this->pdo->prepare('SELECT kelas_id FROM soal WHERE id = :id');
            $st->execute(['id' => $id]);
            $kelas = $st->fetchColumn();
            if ($kelas === false || $kelas === null) {
                continue;
            }
            $dipakai = $this->pdo->prepare('SELECT 1 FROM evaluasi_soal WHERE soal_id = :s LIMIT 1');
            $dipakai->execute(['s' => $id]);
            if ($dipakai->fetchColumn() !== false) {
                continue;
            }
            $versi = $this->pdo->prepare('SELECT 1 FROM soal WHERE induk_id = :s LIMIT 1');
            $versi->execute(['s' => $id]);
            if ($this->sudahDijawab($id) || $versi->fetchColumn() !== false) {
                $this->pdo->prepare('UPDATE soal SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL')->execute(['id' => $id]);
            } else {
                $this->pdo->prepare('DELETE FROM soal WHERE id = :id')->execute(['id' => $id]);
            }
        }
    }

    /**
     * Soal bank untuk TO (sama dengan getSoalTO frontend): bank pertemuan $dari–$sampai mapel kelas, PG dulu lalu
     * B/S, bergiliran antar-pertemuan menurut nomor soal, tanpa teks kembar, maksimal $jumlah soal.
     *
     * @return list<int>
     */
    public function bankTO(int $mapelId, int $dari, int $sampai, int $jumlah): array
    {
        $st = $this->pdo->prepare("SELECT id, teks, tipe, bank_pertemuan, ref_bank FROM soal
            WHERE kelas_id IS NULL AND deleted_at IS NULL AND mata_pelajaran_id = :m AND bank_pertemuan BETWEEN :a AND :b AND tipe IN ('pg','bs')");
        $st->execute(['m' => $mapelId, 'a' => $dari, 'b' => $sampai]);
        $per = [];   // [tipe][indeks][pertemuan] = soal
        foreach ($st->fetchAll() as $r) {
            $bagian = explode('|', (string) $r['ref_bank']);
            $indeks = isset($bagian[3]) && ctype_digit($bagian[3]) ? (int) $bagian[3] : (int) $r['id'];
            $per[$r['tipe']][$indeks][(int) $r['bank_pertemuan']] = $r;
        }
        $hasil = [];
        $ada = [];
        foreach (['pg', 'bs'] as $tipe) {
            $daftar = $per[$tipe] ?? [];
            ksort($daftar);
            foreach ($daftar as $perPertemuan) {
                ksort($perPertemuan);
                foreach ($perPertemuan as $r) {
                    $kunci = mb_strtolower($r['teks']);
                    if (!isset($ada[$kunci])) {
                        $ada[$kunci] = true;
                        $hasil[] = (int) $r['id'];
                    }
                }
            }
        }
        return array_slice($hasil, 0, max(0, $jumlah));
    }
}
