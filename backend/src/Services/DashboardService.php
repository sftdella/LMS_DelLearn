<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Repositories\DashboardRepository;
use DelLearn\Repositories\EvaluasiRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\ModulRepository;
use DelLearn\Repositories\PengajarRepository;
use DelLearn\Repositories\PengumpulanRepository;
use DelLearn\Repositories\PercobaanRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Repositories\TugasRepository;

/**
 * GET /dashboard (Milestone 7) — isi dashboard sesuai role, hanya data yang memang ditampilkan dashboard frontend:
 *   Admin    → renderDashboard(): getKelasStats(), pengajar aktif, Try Out mendatang, distribusi modul, kelas (tabel & grafik)
 *   Pengajar → initDashboardPengajarPage(): kelas yang diampu, statistik, pertemuan mendatang, aktivitas terbaru
 *   Peserta  → initDashboardPesertaPage(): kelas saya, progres belajar, lanjutkan belajar, statistik, TO, riwayat
 * Setiap role hanya menerima data kelas/dirinya sendiri (lihat AksesService).
 */
final class DashboardService
{
    private const BATAS_MENDATANG = 4;
    private const BATAS_RIWAYAT = 5;
    private const JUMLAH_KOMPONEN = 5;

    public function __construct(
        private readonly KelasRepository $kelas,
        private readonly PengajarRepository $pengajar,
        private readonly PesertaRepository $peserta,
        private readonly PertemuanRepository $pertemuan,
        private readonly ModulRepository $modul,
        private readonly TugasRepository $tugas,
        private readonly EvaluasiRepository $evaluasi,
        private readonly PercobaanRepository $percobaan,
        private readonly PengumpulanRepository $pengumpulan,
        private readonly DashboardRepository $dashboard,
        private readonly EvaluasiService $evaluasiService,
        private readonly AlurService $alur,
        private readonly RekapService $rekap
    ) {
    }

    public function untuk(array $user): array
    {
        return match ($user['role']) {
            'admin'    => ['role' => 'admin'] + $this->admin(),
            'pengajar' => ['role' => 'pengajar'] + $this->pengajar($user),
            default    => ['role' => 'peserta'] + $this->peserta($user),
        };
    }

    // ================================================================== Admin

    private function admin(): array
    {
        $kelas = array_map([KelasService::class, 'format'], $this->kelas->daftar(null));
        $total = count($kelas);
        $aktif = count(array_filter($kelas, fn ($k) => $k['status'] === 'Aktif'));
        $totalPeserta = array_sum(array_column($kelas, 'peserta'));
        $totalKapasitas = array_sum(array_column($kelas, 'kapasitas'));
        $tingkat = array_values(array_unique(array_map(fn ($k) => (int) preg_replace('/\D+/', '', $k['tingkat']), $kelas)));
        sort($tingkat);

        // Tenaga pendidik = pengajar berstatus Aktif; "belum ditugaskan" = tidak mengampu kelas mana pun
        $pengampu = array_flip(array_filter(array_column($kelas, 'pengajarId'), fn ($v) => $v !== null));
        $pengajarAktif = array_values(array_filter($this->pengajar->daftar(), fn ($p) => $p['status'] === 'Aktif'));
        $belum = count(array_filter($pengajarAktif, fn ($p) => !isset($pengampu[(int) $p['id']])));

        // Try Out mendatang: per jenis satu TO terdekat yang belum Selesai (+ jumlah TO lain yang belum selesai)
        $kelasMap = array_column($kelas, null, 'id');
        $to = array_values(array_filter($this->evaluasi->daftar(['jenis' => 'tryout']), fn ($e) => $e['status'] !== 'Selesai' && $e['to_jenis'] !== null));
        usort($to, fn ($a, $b) => [$a['to_tanggal'] . ' ' . substr((string) $a['to_waktu'], 0, 5), (int) $a['id']]
            <=> [$b['to_tanggal'] . ' ' . substr((string) $b['to_waktu'], 0, 5), (int) $b['id']]);
        $mendatang = [];
        foreach (array_keys(EvaluasiService::JENIS_TO) as $jenis) {
            $belumSelesai = array_values(array_filter($to, fn ($e) => $e['to_jenis'] === $jenis));
            if ($belumSelesai) {
                $e = $belumSelesai[0];
                $k = $kelasMap[(int) $e['kelas_id']] ?? null;
                $mendatang[] = ['to' => $this->formatTO($e), 'kelas' => $k ? ['id' => $k['id'], 'nama' => $k['nama'], 'peserta' => $k['peserta']] : null,
                    'lain' => count($belumSelesai) - 1];
            }
        }

        // Distribusi modul (modul milik kelas yang ada)
        $modul = $this->modul->daftar();
        $modulAktif = array_filter($modul, fn ($m) => $m['status'] === 'Aktif');

        return [
            'statistik' => [
                'totalKelas'      => $total,
                'kelasAktif'      => $aktif,
                'persenAktif'     => $total ? RekapService::bulatkan($aktif / $total * 100, 0) : 0,
                'tingkat'         => $tingkat,
                'totalPeserta'    => $totalPeserta,
                'totalKapasitas'  => $totalKapasitas,
                'persenKapasitas' => $totalKapasitas ? RekapService::bulatkan($totalPeserta / $totalKapasitas * 100) : 0,
                'rataPeserta'     => $total ? RekapService::bulatkan($totalPeserta / $total) : 0,
                'pengajarAktif'   => count($pengajarAktif),
                'belumDitugaskan' => $belum,
                'rasioPeserta'    => count($pengajarAktif) ? RekapService::mathRound($totalPeserta / count($pengajarAktif)) : 0,
            ],
            'kelas'         => $kelas,
            'toMendatang'   => $mendatang,
            'modul'         => [
                'total'      => count($modul),
                'aktif'      => count($modulAktif),
                'draft'      => count($modul) - count($modulAktif),
                'kelasAktif' => count(array_unique(array_map(fn ($m) => (int) $m['kelas_id'], $modulAktif))),
                'totalKelas' => $total,
            ],
        ];
    }

    // ================================================================== Pengajar

    private function pengajar(array $user): array
    {
        $pid = $user['pengajar_id'] !== null ? (int) $user['pengajar_id'] : null;
        $p = $pid !== null ? $this->pengajar->cari($pid) : null;
        $kosong = ['pengajar' => $p ? ['id' => (int) $p['id'], 'nama' => $p['nama'], 'mapel' => $p['mapel']] : null,
            'statistik' => ['kelas' => 0, 'kelasAktif' => 0, 'peserta' => 0, 'modul' => 0, 'modulAktif' => 0, 'tugas' => 0, 'kuis' => 0],
            'kelas' => [], 'pertemuanMendatang' => [], 'aktivitas' => []];
        if ($pid === null) {
            return $kosong;
        }
        $kelas = array_map([KelasService::class, 'format'], $this->kelas->daftar(['pengajar' => $pid]));
        $ids = array_column($kelas, 'id');
        $modul = $this->modul->daftar(['pengajar' => $pid]);
        $tugas = $this->tugas->daftar(['pengajar' => $pid]);
        $kuis = $this->evaluasi->daftar(['jenis' => 'kuis', 'pengajar' => $pid]);
        $to = $this->evaluasi->daftar(['jenis' => 'tryout', 'pengajar' => $pid]);

        $kartu = [];
        $semuaPertemuan = [];
        foreach ($kelas as $k) {
            $list = $this->pertemuan->daftarKelas($k['id']);
            $status = [];
            foreach ($list as $pt) {
                $status[(int) $pt['id']] = PertemuanService::statusEfektif($pt, $list);
                $semuaPertemuan[] = $pt + ['_status' => $status[(int) $pt['id']], '_kelas' => $k['nama']];
            }
            $jadwalTO = [];
            foreach (array_keys(EvaluasiService::JENIS_TO) as $jenis) {
                $cocok = array_values(array_filter($to, fn ($e) => (int) $e['kelas_id'] === $k['id'] && $e['to_jenis'] === $jenis));
                $jadwalTO[$jenis] = $cocok ? ['id' => (int) $cocok[0]['id'], 'tanggal' => $cocok[0]['to_tanggal'], 'status' => $cocok[0]['status']] : null;
            }
            $kartu[] = ['id' => $k['id'], 'nama' => $k['nama'], 'status' => $k['status'], 'peserta' => $k['peserta'], 'kapasitas' => $k['kapasitas'],
                'pertemuan' => count($list), 'pertemuanSelesai' => count(array_filter($status, fn ($s) => $s === 'Selesai')), 'to' => $jadwalTO];
        }

        // Pertemuan mendatang = belum selesai, tanggal terdekat dulu (lalu nomor), maks. 4
        $mendatang = array_values(array_filter($semuaPertemuan, fn ($pt) => $pt['_status'] !== 'Selesai'));
        usort($mendatang, fn ($a, $b) => [$a['tanggal'], (int) $a['nomor']] <=> [$b['tanggal'], (int) $b['nomor']]);
        $mendatang = array_map(fn ($pt) => [
            'id' => (int) $pt['id'], 'kelasId' => (int) $pt['kelas_id'], 'kelas' => $pt['_kelas'], 'nomor' => (int) $pt['nomor'], 'judul' => $pt['judul'],
            'tanggal' => $pt['tanggal'], 'statusEfektif' => $pt['_status'],
            'komponenSiap' => $pt['komponen_siap'] === '' || $pt['komponen_siap'] === null ? 0 : count(explode(',', $pt['komponen_siap'])),
            'komponenTotal' => self::JUMLAH_KOMPONEN,
        ], array_slice($mendatang, 0, self::BATAS_MENDATANG));

        return [
            'pengajar' => $kosong['pengajar'],
            'statistik' => [
                'kelas'      => count($kelas),
                'kelasAktif' => count(array_filter($kelas, fn ($k) => $k['status'] === 'Aktif')),
                'peserta'    => array_sum(array_column($kelas, 'peserta')),
                'modul'      => count($modul),
                'modulAktif' => count(array_filter($modul, fn ($m) => $m['status'] === 'Aktif')),
                'tugas'      => count($tugas),
                'kuis'       => count($kuis),
            ],
            'kelas'              => $kartu,
            'pertemuanMendatang' => $mendatang,
            'aktivitas'          => $this->aktivitasKelas($ids, array_column($kelas, 'nama', 'id'), $semuaPertemuan, $modul, $tugas, $kuis, false),
        ];
    }

    /**
     * getAktivitasKelas(): pertemuan terakhir yang Selesai + modul/tugas/kuis terbaru (ID terbesar).
     * Untuk peserta: hanya modul Aktif, tugas & kuis yang bukan Draft.
     */
    private function aktivitasKelas(array $ids, array $namaKelas, array $pertemuan, array $modul, array $tugas, array $kuis, bool $untukPeserta): array
    {
        $dalam = fn ($x) => in_array((int) $x['kelas_id'], $ids, true);
        $terbaru = function (array $list) use ($dalam): ?array {
            $list = array_values(array_filter($list, $dalam));
            usort($list, fn ($a, $b) => (int) $b['id'] <=> (int) $a['id']);
            return $list[0] ?? null;
        };
        $hasil = [];
        $selesai = array_values(array_filter($pertemuan, fn ($pt) => $dalam($pt) && $pt['_status'] === 'Selesai'));
        usort($selesai, fn ($a, $b) => strcmp($b['tanggal'], $a['tanggal']));
        if ($selesai) {
            $pt = $selesai[0];
            $hasil[] = ['jenis' => 'pertemuan', 'id' => (int) $pt['id'], 'nomor' => (int) $pt['nomor'], 'judul' => $pt['judul'],
                'kelas' => $namaKelas[(int) $pt['kelas_id']] ?? '', 'tanggal' => $pt['tanggal']];
        }
        if ($m = $terbaru(array_filter($modul, fn ($m) => !$untukPeserta || $m['status'] === 'Aktif'))) {
            $hasil[] = ['jenis' => 'modul', 'id' => (int) $m['id'], 'judul' => $m['judul'], 'kelas' => $namaKelas[(int) $m['kelas_id']] ?? '', 'format' => $m['format']];
        }
        if ($t = $terbaru(array_filter($tugas, fn ($t) => !$untukPeserta || $t['status'] !== 'Draft'))) {
            $hasil[] = ['jenis' => 'tugas', 'id' => (int) $t['id'], 'judul' => $t['judul'], 'kelas' => $namaKelas[(int) $t['kelas_id']] ?? '', 'deadline' => $t['deadline']];
        }
        if ($k = $terbaru(array_filter($kuis, fn ($k) => !$untukPeserta || $k['status'] !== 'Draft'))) {
            $hasil[] = ['jenis' => 'kuis', 'id' => (int) $k['id'], 'judul' => $k['judul'], 'kelas' => $namaKelas[(int) $k['kelas_id']] ?? '',
                'status' => $k['status'], 'jumlahSoal' => (int) $k['target_soal']];
        }
        return $hasil;
    }

    // ================================================================== Peserta

    private function peserta(array $user): array
    {
        $p = $user['peserta_id'] !== null ? $this->peserta->cari((int) $user['peserta_id']) : null;
        $hasil = ['peserta' => $p ? ['id' => (int) $p['id'], 'nis' => $p['nis'], 'nama' => $p['nama'], 'gender' => (string) ($p['gender'] ?? '')] : null,
            'kelas' => null];
        $k = $p && $p['kelas_id'] !== null ? $this->kelas->cari((int) $p['kelas_id']) : null;
        if (!$k) {
            return $hasil;   // keadaan kosong: belum terdaftar di kelas / data peserta tidak ada
        }
        $pid = (int) $p['id'];
        $kelasId = (int) $k['id'];
        $pg = $k['pengajar_id'] !== null ? $this->pengajar->cari((int) $k['pengajar_id']) : null;
        $hasil['kelas'] = ['id' => $kelasId, 'nama' => $k['nama'], 'mapel' => $k['mapel'],
            'pengajar' => $pg ? ($pg['gelar'] ? "{$pg['nama']}, {$pg['gelar']}" : $pg['nama']) : ($k['pengajar_nama'] ?? 'Belum ditentukan')];

        // Konten setiap pertemuan (getKontenPertemuanPeserta): langkah alur + tugas (bukan Draft); tuntas per item
        $pertemuan = $this->pertemuan->daftarKelas($kelasId);
        $tugas = $this->tugas->daftar(['kelas' => $kelasId, 'tanpaDraft' => true]);
        $kumpul = $this->pengumpulan->milikPeserta($pid, array_map(fn ($t) => (int) $t['id'], $tugas));
        $konten = [];
        foreach ($pertemuan as $pt) {
            $alur = $this->alur->pertemuan($pid, $pt);
            $items = [];
            foreach ($alur['langkah'] as $l) {
                foreach ($l['items'] as $x) {
                    $items[] = ['jenis' => $x['jenis'], 'id' => $x['id'], 'judul' => $x['judul'], 'tuntas' => $x['tuntas']];
                }
            }
            foreach ($tugas as $t) {
                if ((int) $t['pertemuan_id'] === (int) $pt['id']) {
                    $items[] = ['jenis' => 'tugas', 'id' => (int) $t['id'], 'judul' => $t['judul'], 'tuntas' => isset($kumpul[(int) $t['id']])];
                }
            }
            $konten[] = ['p' => $pt, 'items' => $items, 'progres' => self::progres($items)];
        }
        $semua = array_merge(...array_map(fn ($x) => $x['items'], $konten ?: [['items' => []]]));
        $progres = self::progres($semua);

        // Lanjutkan belajar: pertemuan pertama (urut nomor) yang belum selesai; bila semua selesai, pertemuan terakhir berisi
        $berisi = array_values(array_filter($konten, fn ($x) => $x['progres']['total'] > 0));
        $lanjut = null;
        foreach ($berisi as $x) {
            if ($x['progres']['selesai'] < $x['progres']['total']) {
                $lanjut = $x;
                break;
            }
        }
        $lanjut ??= $berisi ? $berisi[count($berisi) - 1] : null;
        if ($lanjut) {
            $berikut = null;
            foreach ($lanjut['items'] as $x) {
                if (!$x['tuntas']) {
                    $berikut = ['jenis' => $x['jenis'], 'id' => $x['id'], 'judul' => $x['judul']];
                    break;
                }
            }
            $lanjut = ['pertemuan' => ['id' => (int) $lanjut['p']['id'], 'nomor' => (int) $lanjut['p']['nomor'], 'judul' => $lanjut['p']['judul']],
                'status' => self::statusPertemuanPeserta($lanjut['progres']), 'progres' => $lanjut['progres'], 'berikut' => $berikut];
        }

        $hitung = function (string $jenis) use ($semua): array {
            $items = array_filter($semua, fn ($x) => $x['jenis'] === $jenis);
            return ['selesai' => count(array_filter($items, fn ($x) => $x['tuntas'])), 'total' => count($items)];
        };
        $nilai = $this->rekap->nilaiPeserta($pid, $kelasId);

        // Kartu TO PTS & PAS (TO yang terlihat peserta: Terjadwal/Selesai) + status pengerjaan
        $toList = array_values(array_filter($this->evaluasi->daftar(['jenis' => 'tryout', 'kelas' => $kelasId]),
            fn ($e) => in_array($e['status'], AlurService::TERLIHAT['tryout'], true)));
        $percobaan = $this->percobaan->milikPeserta($pid, array_map(fn ($e) => (int) $e['id'], $toList));
        $to = [];
        foreach (array_keys(EvaluasiService::JENIS_TO) as $jenis) {
            $e = array_values(array_filter($toList, fn ($x) => $x['to_jenis'] === $jenis))[0] ?? null;
            if ($e) {
                $s = AlurService::statusItem($e, $percobaan[(int) $e['id']] ?? []);
                $to[$jenis] = ['to' => $this->formatTO($e), 'status' => $s['status'], 'skor' => $s['skor']];
            } else {
                $to[$jenis] = null;
            }
        }

        // Aktivitas terbaru: riwayat belajar peserta; bila belum ada, materi terbaru di kelasnya
        $riwayat = array_map(fn ($r) => ['jenis' => $r['jenis'], 'itemId' => (int) $r['item_id'], 'judul' => $r['judul'],
            'status' => $r['status'], 'nilai' => $r['nilai'] !== null ? (int) $r['nilai'] : null, 'waktu' => $r['waktu']],
            $this->dashboard->riwayatPeserta($pid, $kelasId, self::BATAS_RIWAYAT));
        $terbaruKelas = [];
        if (!$riwayat) {
            $pt = array_map(fn ($x) => $x + ['_status' => PertemuanService::statusEfektif($x, $pertemuan)], $pertemuan);
            $terbaruKelas = $this->aktivitasKelas([$kelasId], [$kelasId => $k['nama']], $pt, $this->modul->daftar(['kelas' => $kelasId]),
                $tugas, $this->evaluasi->daftar(['jenis' => 'kuis', 'kelas' => $kelasId]), true);
        }

        return $hasil + [
            'progres'   => $progres,
            'lanjut'    => $lanjut,
            'statistik' => [
                'modul'       => $hitung('modul'),
                'kuis'        => $hitung('kuis'),
                'nilaiAkhir'  => $nilai['akhir'],
                'statusNilai' => $nilai['status'],
                'progres'     => $progres['persen'],
            ],
            'to'           => $to,
            'riwayat'      => $riwayat,
            'terbaruKelas' => $terbaruKelas,
        ];
    }

    /** hitungProgresKonten(): { total, selesai, persen (Math.round) } */
    private static function progres(array $items): array
    {
        $total = count($items);
        $selesai = count(array_filter($items, fn ($x) => $x['tuntas']));
        return ['total' => $total, 'selesai' => $selesai, 'persen' => $total ? (int) RekapService::mathRound($selesai / $total * 100) : 0];
    }

    /** statusPertemuanPeserta() */
    private static function statusPertemuanPeserta(array $pr): string
    {
        if (!$pr['total']) {
            return 'Belum ada materi';
        }
        if ($pr['selesai'] === $pr['total']) {
            return 'Selesai';
        }
        return $pr['selesai'] ? 'Sedang dipelajari' : 'Belum dimulai';
    }

    private function formatTO(array $e): array
    {
        $f = $this->evaluasiService->format($e, null, null);
        return array_intersect_key($f, array_flip(['id', 'jenis', 'kelasId', 'judul', 'status', 'durasi', 'tanggal', 'waktu', 'jumlahSoal', 'cakupan', 'namaTO']));
    }
}
