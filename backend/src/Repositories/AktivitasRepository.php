<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Konten Aktivitas Interaktif: aktivitas_kategori, aktivitas_item, aktivitas_opsi.
 * Butir/kelompok yang SUDAH dipakai jawaban peserta tidak boleh diubah (trigger) → saat konten diganti,
 * butir lama dihapus lunak; butir yang belum pernah dijawab dihapus.
 */
final class AktivitasRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Baris konten AKTIF (belum dihapus) satu aktivitas.
     *
     * @return array{kategori: list<array>, item: list<array>, opsi: array<int, list<array>>}
     */
    public function baris(int $evaluasiId, bool $termasukTerhapus = false): array
    {
        $hapus = $termasukTerhapus ? '' : ' AND deleted_at IS NULL';
        $st = $this->pdo->prepare("SELECT id, urutan, nama FROM aktivitas_kategori WHERE evaluasi_id = :e{$hapus} ORDER BY urutan, id");
        $st->execute(['e' => $evaluasiId]);
        $kategori = $st->fetchAll();
        $st = $this->pdo->prepare("SELECT i.id, i.urutan, i.teks, i.teks_pasangan, i.kunci_benar, i.kategori_id, i.gambar, i.gambar_berkas_id, i.penjelasan,
                i.deleted_at, b.nama_asli AS gambar_nama, b.mime AS gambar_mime, b.ukuran AS gambar_ukuran
            FROM aktivitas_item i LEFT JOIN berkas b ON b.id = i.gambar_berkas_id
            WHERE i.evaluasi_id = :e" . ($termasukTerhapus ? '' : ' AND i.deleted_at IS NULL') . ' ORDER BY i.urutan, i.id');
        $st->execute(['e' => $evaluasiId]);
        $item = $st->fetchAll();
        $opsi = [];
        if ($item) {
            $in = implode(',', array_map(fn ($i) => (int) $i['id'], $item));
            foreach ($this->pdo->query("SELECT id, item_id, jenis, urutan, teks, is_kunci FROM aktivitas_opsi WHERE item_id IN ({$in}) ORDER BY item_id, jenis, urutan") as $o) {
                $opsi[(int) $o['item_id']][] = $o;
            }
        }
        return ['kategori' => $kategori, 'item' => $item, 'opsi' => $opsi];
    }

    /** Jumlah butir aktif per aktivitas. @param list<int> $ids @return array<int, int> */
    public function jumlahButir(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_map('intval', $ids));
        $hasil = [];
        foreach ($this->pdo->query("SELECT evaluasi_id, COUNT(*) n FROM aktivitas_item WHERE evaluasi_id IN ({$in}) AND deleted_at IS NULL GROUP BY evaluasi_id") as $r) {
            $hasil[(int) $r['evaluasi_id']] = (int) $r['n'];
        }
        return $hasil;
    }

    /** Aktivitas yang memakai berkas ini sebagai gambar kartu (termasuk butir terhapus lunak). @return list<int> */
    public function evaluasiPemakaiBerkas(int $berkasId): array
    {
        $st = $this->pdo->prepare('SELECT DISTINCT evaluasi_id FROM aktivitas_item WHERE gambar_berkas_id = :b');
        $st->execute(['b' => $berkasId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Hapus konten aktif (lunak bila sudah dijawab/dirujuk, permanen bila belum). */
    public function kosongkan(int $evaluasiId): void
    {
        $st = $this->pdo->prepare('SELECT id FROM aktivitas_item WHERE evaluasi_id = :e AND deleted_at IS NULL');
        $st->execute(['e' => $evaluasiId]);
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            $cek = $this->pdo->prepare('SELECT 1 FROM jawaban_aktivitas WHERE item_id = :a OR jawaban_item_id = :b LIMIT 1');
            $cek->execute(['a' => $id, 'b' => $id]);
            if ($cek->fetchColumn() !== false) {
                $this->pdo->prepare('UPDATE aktivitas_item SET deleted_at = NOW() WHERE id = :id')->execute(['id' => $id]);
            } else {
                $this->pdo->prepare('DELETE FROM aktivitas_item WHERE id = :id')->execute(['id' => $id]);
            }
        }
        $st = $this->pdo->prepare('SELECT id FROM aktivitas_kategori WHERE evaluasi_id = :e AND deleted_at IS NULL');
        $st->execute(['e' => $evaluasiId]);
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) {
            $cek = $this->pdo->prepare('SELECT (SELECT COUNT(*) FROM aktivitas_item WHERE kategori_id = :a) + (SELECT COUNT(*) FROM jawaban_aktivitas WHERE jawaban_kategori_id = :b)');
            $cek->execute(['a' => $id, 'b' => $id]);
            if ((int) $cek->fetchColumn() > 0) {
                $this->pdo->prepare('UPDATE aktivitas_kategori SET deleted_at = NOW() WHERE id = :id')->execute(['id' => $id]);
            } else {
                $this->pdo->prepare('DELETE FROM aktivitas_kategori WHERE id = :id')->execute(['id' => $id]);
            }
        }
    }

    /** Tulis konten baru (sudah divalidasi) sesuai tipe. */
    public function tulis(int $evaluasiId, string $tipe, array $k): void
    {
        $item = $this->pdo->prepare('INSERT INTO aktivitas_item (evaluasi_id, urutan, teks, teks_pasangan, kunci_benar, kategori_id, gambar, gambar_berkas_id, penjelasan)
            VALUES (:e, :u, :teks, :pasangan, :kunci, :kategori, :gambar, :berkas, :penjelasan)');
        $opsi = $this->pdo->prepare('INSERT INTO aktivitas_opsi (item_id, jenis, urutan, teks, is_kunci) VALUES (:i, :j, :u, :t, :k)');
        $tambah = function (int $u, array $kolom) use ($item, $evaluasiId): int {
            $item->execute(['e' => $evaluasiId, 'u' => $u] + $kolom + ['teks' => null, 'pasangan' => null, 'kunci' => null, 'kategori' => null,
                'gambar' => null, 'berkas' => null, 'penjelasan' => null]);
            return (int) $this->pdo->lastInsertId();
        };
        $kosongJadiNull = fn (string $t) => $t === '' ? null : $t;
        switch ($tipe) {
            case 'matching':
                foreach ($k['pasangan'] as $i => $p) {
                    $tambah($i + 1, ['teks' => $p['kiri'], 'pasangan' => $p['kanan']]);
                }
                break;
            case 'drag_drop':
                $kat = $this->pdo->prepare('INSERT INTO aktivitas_kategori (evaluasi_id, urutan, nama) VALUES (:e, :u, :n)');
                $idKategori = [];
                foreach ($k['kategori'] as $i => $nama) {
                    $kat->execute(['e' => $evaluasiId, 'u' => $i + 1, 'n' => $nama]);
                    $idKategori[$i] = (int) $this->pdo->lastInsertId();
                }
                foreach ($k['item'] as $i => $it) {
                    $tambah($i + 1, ['teks' => $it['teks'], 'kategori' => $idKategori[$it['kategori']]]);
                }
                break;
            case 'ordering':
                foreach ($k['urutan'] as $i => $teks) {
                    $tambah($i + 1, ['teks' => $teks]);
                }
                break;
            case 'true_false':
                foreach ($k['pernyataan'] as $i => $p) {
                    $tambah($i + 1, ['teks' => $p['teks'], 'kunci' => (int) $p['benar'], 'penjelasan' => $kosongJadiNull($p['penjelasan'])]);
                }
                break;
            case 'image_selection':
                foreach ($k['pilihan'] as $i => $p) {
                    $tambah($i + 1, ['teks' => $p['label'], 'kunci' => (int) $p['benar'], 'gambar' => $p['gambarId'] === null ? $p['gambar'] : null, 'berkas' => $p['gambarId']]);
                }
                break;
            case 'sentence_builder':
                foreach ($k['kalimat'] as $i => $s) {
                    $id = $tambah($i + 1, ['teks' => $s['teks']]);
                    foreach ($s['pengecoh'] as $u => $w) {
                        $opsi->execute(['i' => $id, 'j' => 'kata_pengecoh', 'u' => $u + 1, 't' => $w, 'k' => 0]);
                    }
                }
                break;
            case 'find_error':
                foreach ($k['butir'] as $i => $b) {
                    $id = $tambah($i + 1, ['teks' => mb_substr(implode(' ', $b['bagian']), 0, 255), 'pasangan' => $b['koreksi'], 'penjelasan' => $kosongJadiNull($b['penjelasan'])]);
                    foreach ($b['bagian'] as $u => $teks) {
                        $opsi->execute(['i' => $id, 'j' => 'bagian', 'u' => $u + 1, 't' => $teks, 'k' => (int) ($u === $b['salah'])]);
                    }
                    foreach ($b['pilihanKoreksi'] as $u => $teks) {
                        $opsi->execute(['i' => $id, 'j' => 'koreksi_pengecoh', 'u' => $u + 1, 't' => $teks, 'k' => 0]);
                    }
                }
                break;
        }
    }
}
