<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Tabel evaluasi (Pretest, Aktivitas, Latihan, Kuis, Try Out) + subtipe tryout.
 * Evaluasi terhapus lunak / milik kelas terhapus tidak pernah dikembalikan.
 */
final class EvaluasiRepository
{
    private const SELECT = 'SELECT e.id, e.kelas_id, e.pertemuan_id, e.jenis, e.judul, e.instruksi, e.deskripsi, e.status, e.durasi_menit,
            e.target_soal, e.urutan, e.aktivitas_tipe, e.aktivitas_pertanyaan, e.durasi_detik, e.boleh_diulang, e.dibuat_oleh,
            k.mata_pelajaran_id, k.pengajar_id,
            t.jenis AS to_jenis, t.tanggal AS to_tanggal, t.waktu AS to_waktu, t.dari_pertemuan, t.sampai_pertemuan
        FROM evaluasi e
        JOIN kelas k ON k.id = e.kelas_id AND k.deleted_at IS NULL
        LEFT JOIN tryout t ON t.evaluasi_id = e.id
        WHERE e.deleted_at IS NULL';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * $filter: jenis (string|list), kelas, pengajar (kelas yang diampu), pertemuan, toJenis (PTS/PAS), status (list).
     *
     * @return list<array>
     */
    public function daftar(array $filter = []): array
    {
        $sql = self::SELECT;
        $param = [];
        if (isset($filter['jenis'])) {
            $jenis = (array) $filter['jenis'];
            $sql .= ' AND e.jenis IN (' . implode(',', array_map(fn ($i) => ":j{$i}", array_keys($jenis))) . ')';
            foreach (array_values($jenis) as $i => $j) {
                $param["j{$i}"] = $j;
            }
        }
        if (isset($filter['status'])) {
            $status = (array) $filter['status'];
            $sql .= ' AND e.status IN (' . implode(',', array_map(fn ($i) => ":s{$i}", array_keys($status))) . ')';
            foreach (array_values($status) as $i => $s) {
                $param["s{$i}"] = $s;
            }
        }
        foreach (['kelas' => 'e.kelas_id', 'pengajar' => 'k.pengajar_id', 'pertemuan' => 'e.pertemuan_id', 'toJenis' => 't.jenis'] as $f => $kolom) {
            if (isset($filter[$f])) {
                $sql .= " AND {$kolom} = :{$f}";
                $param[$f] = $filter[$f];
            }
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY e.kelas_id, e.pertemuan_id, e.urutan, e.id');
        $st->execute($param);
        return $st->fetchAll();
    }

    public function cari(int $id): ?array
    {
        $st = $this->pdo->prepare(self::SELECT . ' AND e.id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baris evaluasi (FOR UPDATE). */
    public function kunci(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kelas_id, pertemuan_id, jenis, status FROM evaluasi WHERE id = :id AND deleted_at IS NULL FOR UPDATE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Kunci baca bersama (LOCK IN SHARE MODE): susunan soal tidak berubah selama percobaan dibuat. */
    public function kunciBaca(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, kelas_id, pertemuan_id, jenis, status, durasi_menit FROM evaluasi WHERE id = :id AND deleted_at IS NULL LOCK IN SHARE MODE');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Pretest lain (belum dihapus) di pertemuan ini? */
    public function pretestAda(int $pertemuanId, ?int $kecuali): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM evaluasi WHERE jenis = 'pretest' AND pertemuan_id = :p AND deleted_at IS NULL AND id <> :id LIMIT 1");
        $st->execute(['p' => $pertemuanId, 'id' => $kecuali ?? 0]);
        return $st->fetchColumn() !== false;
    }

    public function jumlahAktivitas(int $pertemuanId, ?int $kecuali): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM evaluasi WHERE jenis = 'aktivitas' AND pertemuan_id = :p AND deleted_at IS NULL AND id <> :id");
        $st->execute(['p' => $pertemuanId, 'id' => $kecuali ?? 0]);
        return (int) $st->fetchColumn();
    }

    /** Aktivitas satu pertemuan urut (urutan, id). @return list<array{id: int, urutan: int}> */
    public function aktivitasPertemuan(int $pertemuanId): array
    {
        $st = $this->pdo->prepare("SELECT id, urutan FROM evaluasi WHERE jenis = 'aktivitas' AND pertemuan_id = :p AND deleted_at IS NULL ORDER BY urutan, id");
        $st->execute(['p' => $pertemuanId]);
        return $st->fetchAll();
    }

    public function aturUrutan(int $id, int $urutan): void
    {
        $this->pdo->prepare('UPDATE evaluasi SET urutan = :u WHERE id = :id')->execute(['u' => $urutan, 'id' => $id]);
    }

    public function judulKuisDipakai(int $kelasId, string $judul, ?int $kecuali): bool
    {
        $st = $this->pdo->prepare("SELECT 1 FROM evaluasi WHERE jenis = 'kuis' AND kelas_id = :k AND judul = :j AND deleted_at IS NULL AND id <> :id LIMIT 1");
        $st->execute(['k' => $kelasId, 'j' => $judul, 'id' => $kecuali ?? 0]);
        return $st->fetchColumn() !== false;
    }

    /** TO jenis ini di kelas ini (atau null). */
    public function toKelas(int $kelasId, string $jenisTO): ?array
    {
        $st = $this->pdo->prepare('SELECT e.id, e.judul FROM tryout t JOIN evaluasi e ON e.id = t.evaluasi_id AND e.deleted_at IS NULL
            WHERE t.kelas_id = :k AND t.jenis = :j');
        $st->execute(['k' => $kelasId, 'j' => $jenisTO]);
        return $st->fetch() ?: null;
    }

    /** Kolom evaluasi yang disimpan. */
    private function param(array $d): array
    {
        return [
            'kelas' => $d['kelasId'], 'pertemuan' => $d['pertemuanId'], 'judul' => $d['judul'], 'instruksi' => $d['instruksi'] ?? null,
            'deskripsi' => $d['deskripsi'] ?? null, 'status' => $d['status'], 'durasi' => $d['durasi'], 'target' => $d['target'] ?? null,
            'tipe' => $d['tipe'] ?? null, 'pertanyaan' => $d['pertanyaan'] ?? null, 'detik' => $d['durasiDetik'] ?? null,
        ];
    }

    public function tambah(string $jenis, array $d, int $urutan, int $pembuat): int
    {
        $st = $this->pdo->prepare('INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, instruksi, deskripsi, status, durasi_menit, target_soal,
                urutan, aktivitas_tipe, aktivitas_pertanyaan, durasi_detik, dibuat_oleh)
            VALUES (:kelas, :pertemuan, :jenis, :judul, :instruksi, :deskripsi, :status, :durasi, :target, :urutan, :tipe, :pertanyaan, :detik, :pembuat)');
        $st->execute($this->param($d) + ['jenis' => $jenis, 'urutan' => $urutan, 'pembuat' => $pembuat]);
        return (int) $this->pdo->lastInsertId();
    }

    public function ubah(int $id, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE evaluasi SET kelas_id = :kelas, pertemuan_id = :pertemuan, judul = :judul, instruksi = :instruksi,
                deskripsi = :deskripsi, status = :status, durasi_menit = :durasi, target_soal = :target, aktivitas_tipe = :tipe,
                aktivitas_pertanyaan = :pertanyaan, durasi_detik = :detik
            WHERE id = :id AND deleted_at IS NULL');
        $st->execute($this->param($d) + ['id' => $id]);
    }

    public function tambahTryout(int $evaluasiId, int $kelasId, array $d): void
    {
        $st = $this->pdo->prepare('INSERT INTO tryout (evaluasi_id, kelas_id, jenis, tanggal, waktu, dari_pertemuan, sampai_pertemuan)
            VALUES (:e, :k, :j, :t, :w, :a, :b)');
        $st->execute(['e' => $evaluasiId, 'k' => $kelasId, 'j' => $d['jenis'], 't' => $d['tanggal'], 'w' => $d['waktu'], 'a' => $d['dari'], 'b' => $d['sampai']]);
    }

    /** Kelas TO ikut berubah lewat FK (ON UPDATE CASCADE dari evaluasi). */
    public function ubahTryout(int $evaluasiId, array $d): void
    {
        $st = $this->pdo->prepare('UPDATE tryout SET tanggal = :t, waktu = :w WHERE evaluasi_id = :e');
        $st->execute(['e' => $evaluasiId, 't' => $d['tanggal'], 'w' => $d['waktu']]);
    }

    /** Subtipe TO dilepas (kelas boleh membuat TO jenis yang sama lagi); evaluasi & percobaannya tetap tersimpan. */
    public function lepasTryout(int $evaluasiId): void
    {
        $this->pdo->prepare('DELETE FROM tryout WHERE evaluasi_id = :e')->execute(['e' => $evaluasiId]);
    }

    public function hapusLunak(int $id, ?string $catatan = null): void
    {
        $st = $this->pdo->prepare('UPDATE evaluasi SET deleted_at = NOW(), deskripsi = COALESCE(:c, deskripsi) WHERE id = :id AND deleted_at IS NULL');
        $st->execute(['id' => $id, 'c' => $catatan]);
    }

    /** Tandai komponen pertemuan "siap" (tandaiKomponenSiap). Pertemuan terhapus diabaikan. Hasil: true bila berubah. */
    public function tandaiKomponen(int $pertemuanId, string $komponen): bool
    {
        $st = $this->pdo->prepare("UPDATE pertemuan SET komponen_siap = IF(komponen_siap = '', :k1, CONCAT(komponen_siap, ',', :k2))
            WHERE id = :id AND deleted_at IS NULL AND NOT FIND_IN_SET(:k3, komponen_siap)");
        $st->execute(['k1' => $komponen, 'k2' => $komponen, 'k3' => $komponen, 'id' => $pertemuanId]);
        return $st->rowCount() > 0;
    }

    /** Jumlah percobaan per evaluasi: [id => ['selesai' => n, 'sedang' => n]]. @param list<int> $ids */
    public function hitungPengerjaan(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $hasil = [];
        foreach ($this->pdo->query("SELECT evaluasi_id, SUM(status = 'Selesai') s, SUM(status = 'Sedang dikerjakan') d FROM percobaan
                WHERE evaluasi_id IN ({$in}) GROUP BY evaluasi_id") as $r) {
            $hasil[(int) $r['evaluasi_id']] = ['selesai' => (int) $r['s'], 'sedang' => (int) $r['d']];
        }
        return $hasil;
    }

    public function adaPercobaan(int $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM percobaan WHERE evaluasi_id = :e LIMIT 1');
        $st->execute(['e' => $id]);
        return $st->fetchColumn() !== false;
    }
}
