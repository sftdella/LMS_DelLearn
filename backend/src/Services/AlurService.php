<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Repositories\EvaluasiRepository;
use DelLearn\Repositories\ModulRepository;
use DelLearn\Repositories\PercobaanRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\ProgresModulRepository;
use PDO;

/**
 * Kunci alur pembelajaran berurutan untuk PESERTA — sama dengan statusItemPeserta(), itemWajib(), alurPertemuan(),
 * terapkanKunci() dan terapkanJadwal() di assets/js/script.js:
 *
 *   Pretest → Modul → Aktivitas Interaktif → Latihan Soal → Kuis
 *
 *   - Langkah tanpa isi dilewati (tidak mengunci).
 *   - Langkah berikutnya TERKUNCI sampai semua langkah sebelumnya (yang tersedia) selesai.
 *   - Langkah yang sudah pernah dikerjakan tidak dikunci kembali.
 *   - Kuis yang sudah Ditutup tanpa hasil tidak menghalangi.
 *   - Jadwal pertemuan: Belum Dimulai → semua tertutup; Selesai → hanya item yang sudah punya hasil (dan modul) dapat
 *     dilihat; Berjalan → mengikuti kunci alur.
 * Tugas tidak termasuk alur (Milestone 6).
 */
final class AlurService
{
    public const LANGKAH = ['pretest', 'modul', 'aktivitas', 'latihan', 'kuis'];
    public const LABEL = ['pretest' => 'Pretest', 'modul' => 'Modul Pembelajaran', 'aktivitas' => 'Aktivitas Interaktif', 'latihan' => 'Latihan Soal', 'kuis' => 'Kuis'];
    public const ALASAN_KUNCI = [
        'pretest'   => '🔒 Selesaikan Pretest terlebih dahulu.',
        'modul'     => '🔒 Selesaikan seluruh modul pembelajaran terlebih dahulu.',
        'aktivitas' => '🔒 Selesaikan seluruh aktivitas interaktif terlebih dahulu.',
        'latihan'   => '🔒 Selesaikan latihan soal terlebih dahulu.',
        'kuis'      => '🔒 Selesaikan kuis terlebih dahulu.',
    ];
    public const STATUS_LANGKAH = ['selesai' => 'Selesai', 'sedang' => 'Sedang Dikerjakan', 'terkunci' => 'Terkunci', 'belum' => 'Belum Dimulai', 'kosong' => 'Belum tersedia'];
    /** Status evaluasi yang terlihat peserta. */
    public const TERLIHAT = ['pretest' => ['Aktif'], 'aktivitas' => ['Aktif'], 'latihan' => ['Aktif'], 'kuis' => ['Aktif', 'Ditutup'], 'tryout' => ['Terjadwal', 'Selesai']];

    public function __construct(
        private readonly PDO $db,
        private readonly EvaluasiRepository $evaluasi,
        private readonly ModulRepository $modul,
        private readonly ProgresModulRepository $progres,
        private readonly PercobaanRepository $percobaan,
        private readonly PertemuanRepository $pertemuan
    ) {
    }

    /**
     * Status satu evaluasi bagi peserta dari percobaannya (statusItemPeserta):
     * { status, skor, tuntas, hasil (punya hasil yang terlihat), percobaan (jumlah selesai), aktifId, terakhirId, skorTerbaik }.
     *
     * @param list<array> $rows percobaan peserta untuk evaluasi ini (urut percobaan_ke)
     */
    public static function statusItem(array $e, array $rows): array
    {
        $selesai = array_values(array_filter($rows, fn ($r) => $r['status'] === 'Selesai'));
        $aktif = null;
        foreach ($rows as $r) {
            if ($r['status'] === 'Sedang dikerjakan') {
                $aktif = $r;
            }
        }
        $skorSelesai = array_map(fn ($r) => (int) $r['skor'], array_filter($selesai, fn ($r) => $r['skor'] !== null));
        $warisan = array_map(fn ($r) => (int) $r['skor_terbaik_warisan'], array_filter($rows, fn ($r) => $r['skor_terbaik_warisan'] !== null));
        $terbaik = $skorSelesai || $warisan ? max([...$skorSelesai, ...$warisan]) : null;
        $terakhir = $selesai ? $selesai[count($selesai) - 1] : null;
        $ulang = (int) $e['boleh_diulang'] === 1;
        $dasar = ['percobaan' => count($selesai), 'aktifId' => $aktif ? (int) $aktif['id'] : null, 'terakhirId' => $terakhir ? (int) $terakhir['id'] : null,
            'skorTerbaik' => $terbaik];

        // Aktivitas: hasil baru ada setelah dikirim (percobaan yang belum dikirim tidak terlihat sebagai hasil)
        if ($e['jenis'] === 'aktivitas') {
            $ada = $selesai !== [];
            return ['status' => $ada ? 'Selesai' : 'Belum dikerjakan', 'skor' => $terbaik, 'tuntas' => $ada, 'hasil' => $ada] + $dasar;
        }
        if (!$rows) {
            $tutup = ($e['jenis'] === 'kuis' && $e['status'] === 'Ditutup') || ($e['jenis'] === 'tryout' && $e['status'] === 'Selesai');
            return ['status' => $tutup ? 'Ditutup' : 'Belum dikerjakan', 'skor' => null, 'tuntas' => false, 'hasil' => false] + $dasar;
        }
        $pernahSelesai = $terbaik !== null || $selesai !== [];
        $status = $aktif ? 'Sedang dikerjakan' : 'Selesai';
        $skor = $ulang && $pernahSelesai ? $terbaik : ($status === 'Selesai' ? ($terakhir['skor'] !== null ? (int) $terakhir['skor'] : $terbaik) : ($pernahSelesai ? $terbaik : null));
        return ['status' => $status, 'skor' => $skor, 'tuntas' => $selesai !== [] || $warisan !== [], 'hasil' => true] + $dasar;
    }

    /**
     * Alur satu pertemuan untuk seorang peserta.
     *
     * @return array{akses: array, langkah: list<array>, total: int, selesai: int, tuntas: bool, berikut: ?string}
     *         setiap langkah: key, label, ada, selesai, progres, terkunci, kode, status, alasan, items[{jenis, id, judul, status, skor, tuntas,
     *         hasil, terkunci, alasan, bolehDibuka}]
     */
    public function pertemuan(int $pesertaId, array $p): array
    {
        $kelasId = (int) $p['kelas_id'];
        $pid = (int) $p['id'];
        $akses = PertemuanService::aksesPeserta($pid, $this->pertemuan->daftarKelas($kelasId));

        $evaluasi = array_values(array_filter($this->evaluasi->daftar(['kelas' => $kelasId, 'pertemuan' => $pid]),
            fn ($e) => in_array($e['status'], self::TERLIHAT[$e['jenis']] ?? [], true)));
        $percobaan = $this->percobaan->milikPeserta($pesertaId, array_map(fn ($e) => (int) $e['id'], $evaluasi));
        $modul = $this->modul->daftar(['kelas' => $kelasId, 'pertemuan' => $pid, 'hanyaAktif' => true]);
        $progres = $this->progres->milikPeserta($pesertaId, array_map(fn ($m) => (int) $m['id'], $modul));

        $grup = array_fill_keys(self::LANGKAH, []);
        foreach ($modul as $m) {
            $pr = $progres[(int) $m['id']] ?? null;
            $grup['modul'][] = ['jenis' => 'modul', 'id' => (int) $m['id'], 'judul' => $m['judul'], 'status' => $pr ? $pr['status'] : 'Belum dipelajari',
                'skor' => null, 'tuntas' => $pr && $pr['status'] === 'Selesai', 'hasil' => $pr !== null, 'statusItem' => $m['status']];
        }
        usort($evaluasi, fn ($a, $b) => [(int) $a['urutan'], (int) $a['id']] <=> [(int) $b['urutan'], (int) $b['id']]);
        foreach ($evaluasi as $e) {
            if (!isset($grup[$e['jenis']])) {
                continue;
            }
            $s = self::statusItem($e, $percobaan[(int) $e['id']] ?? []);
            $grup[$e['jenis']][] = ['jenis' => $e['jenis'], 'id' => (int) $e['id'], 'judul' => $e['judul'], 'status' => $s['status'], 'skor' => $s['skor'],
                'tuntas' => $s['tuntas'], 'hasil' => $s['hasil'], 'statusItem' => $e['status']];
        }

        $penghalang = null;
        $langkah = [];
        foreach (self::LANGKAH as $key) {
            $items = $grup[$key];
            $wajib = array_filter($items, fn ($x) => !($x['status'] === 'Ditutup' && !$x['hasil']));
            $ada = $wajib !== [];
            $selesai = $ada && !array_filter($wajib, fn ($x) => !$x['tuntas']);
            $progresAda = (bool) array_filter($items, fn ($x) => $x['hasil']);
            $terkunci = $ada && !$selesai && $penghalang !== null && !$progresAda;
            $kode = !$ada ? 'kosong' : ($selesai ? 'selesai' : ($terkunci ? 'terkunci' : ($progresAda ? 'sedang' : 'belum')));
            $alasan = $terkunci ? self::ALASAN_KUNCI[$penghalang] : '';
            $langkah[] = ['key' => $key, 'label' => self::LABEL[$key], 'ada' => $ada, 'selesai' => $selesai, 'progres' => $progresAda, 'terkunci' => $terkunci,
                'kode' => $kode, 'status' => self::STATUS_LANGKAH[$kode], 'alasan' => $alasan,
                'items' => array_map(fn ($x) => self::jadwalItem(array_diff_key($x, ['statusItem' => 1]) + ['terkunci' => $terkunci, 'alasan' => $alasan], $akses), $items)];
            if ($ada && !$selesai && $penghalang === null) {
                $penghalang = $key;
            }
        }
        $tersedia = array_values(array_filter($langkah, fn ($l) => $l['ada']));
        $jumlahSelesai = count(array_filter($tersedia, fn ($l) => $l['selesai']));
        $berikut = null;
        foreach ($tersedia as $l) {
            if (!$l['selesai']) {
                $berikut = $l['key'];
                break;
            }
        }
        return ['akses' => $akses, 'langkah' => $langkah, 'total' => count($tersedia), 'selesai' => $jumlahSelesai,
            'tuntas' => $tersedia !== [] && $jumlahSelesai === count($tersedia), 'berikut' => $berikut];
    }

    /** terapkanJadwal(): Belum Dimulai → tertutup; Selesai → read-only (hanya item berhasil & modul); Berjalan → kunci alur. */
    private static function jadwalItem(array $x, array $akses): array
    {
        if ($akses['bolehCatat']) {
            $x['bolehDibuka'] = !$x['terkunci'];
            return $x;
        }
        $bolehLihat = $akses['status'] === 'Selesai' && ($x['hasil'] || $x['jenis'] === 'modul');
        $x['terkunci'] = !$bolehLihat;
        $x['alasan'] = $akses['alasan'];
        $x['bolehDibuka'] = $bolehLihat;
        return $x;
    }

    /**
     * Alasan kunci alur untuk SATU item ('' = tidak terkunci oleh alur). Hanya berlaku saat pertemuan Berjalan
     * (cekKunciPeserta): jadwal Belum Dimulai/Selesai diperiksa terpisah oleh pemanggil.
     */
    public function alasanKunci(int $pesertaId, string $jenis, int $itemId, ?int $pertemuanId): string
    {
        if ($pertemuanId === null || !in_array($jenis, self::LANGKAH, true)) {
            return '';
        }
        $p = $this->pertemuan->cari($pertemuanId);
        if (!$p) {
            return '';
        }
        $alur = $this->pertemuan($pesertaId, $p);
        if (!$alur['akses']['bolehCatat']) {
            return '';
        }
        foreach ($alur['langkah'] as $l) {
            if ($l['key'] === $jenis) {
                foreach ($l['items'] as $x) {
                    if ($x['id'] === $itemId) {
                        return $x['terkunci'] ? $x['alasan'] : '';
                    }
                }
            }
        }
        return '';
    }
}
