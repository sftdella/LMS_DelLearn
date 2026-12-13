<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Core\Request;
use DelLearn\Repositories\AksesRepository;
use DelLearn\Repositories\AktivitasRepository;
use DelLearn\Repositories\EvaluasiRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PercobaanRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Repositories\SoalRepository;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Pengerjaan peserta & penilaian di SERVER (Pretest, Aktivitas Interaktif, Latihan Soal, Kuis, Try Out) + pemantauan.
 * Aturan mengikuti mulaiPengerjaan(), simpanJawaban(), selesaikanPengerjaan(), nilaiJawaban(), nilaiAktivitas(),
 * simpanHasilAktivitas(), alasanTidakBisaMulai(), statusPemantauan() dan nilaiPemantauan() di assets/js/script.js.
 *
 * Keamanan penilaian:
 *  - kunci jawaban & pembahasan TIDAK dikirim ke peserta sebelum percobaannya selesai;
 *  - skor dihitung server dari jawaban tersimpan (bukan dari skor kiriman browser);
 *  - pasangan Menjodohkan & langkah Susun Urutan dikirim dengan token acak per percobaan (HMAC), sehingga kunci tidak
 *    dapat ditebak dari id; urutan tampilan diacak tetap (deterministik) per percobaan;
 *  - batas waktu dihitung dari jam database (mulai + durasi) dengan toleransi jaringan 30 detik; percobaan yang
 *    waktunya habis dinilai otomatis dari jawaban terakhir yang tersimpan.
 */
final class PengerjaanService
{
    use Transaksi;

    public const TOLERANSI_DETIK = 30;
    public const LABEL_KERJA = ['pretest' => 'Pretest', 'aktivitas' => 'Aktivitas Interaktif', 'latihan' => 'Latihan Soal', 'kuis' => 'Kuis', 'tryout' => 'Try Out'];
    public const STATUS_PEMANTAUAN = [
        'pretest' => ['Belum Mengerjakan', 'Sedang Mengerjakan', 'Sudah Mengerjakan'], 'kuis' => ['Belum Mengerjakan', 'Sedang Mengerjakan', 'Sudah Mengerjakan'],
        'latihan' => ['Belum Mengerjakan', 'Sedang Mengerjakan', 'Sudah Mengerjakan'], 'tryout' => ['Belum Mengerjakan', 'Sedang Mengerjakan', 'Sudah Mengerjakan'],
        'aktivitas' => ['Belum Mengerjakan', 'Selesai'],
    ];
    private const PESAN_TIDAK_BOLEH = 'Anda tidak memiliki akses ke data ini.';
    private const PESAN_TANPA_SOAL = 'Belum ada soal. Pengajar perlu menambahkan soal terlebih dahulu.';

    private ?string $rahasia = null;

    public function __construct(
        private readonly PDO $db,
        private readonly EvaluasiRepository $evaluasi,
        private readonly SoalRepository $soal,
        private readonly AktivitasRepository $aktivitas,
        private readonly PercobaanRepository $percobaan,
        private readonly PertemuanRepository $pertemuan,
        private readonly KelasRepository $kelas,
        private readonly PesertaRepository $peserta,
        private readonly AksesRepository $aksesRepo,
        private readonly AksesService $akses,
        private readonly AlurService $alur,
        private readonly EvaluasiService $evaluasiService
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    // ================================================================== daftar & detail (peserta)

    /** GET /evaluasi (peserta) & GET /tryout (peserta): evaluasi terlihat di kelas aktifnya + hasil & akses. */
    public function daftar(array $user, Request $r, bool $hanyaTO = false): array
    {
        $pid = (int) $user['peserta_id'];
        $kelasId = $this->kelasAktif($user);
        if ($kelasId === null) {
            return [];
        }
        $filter = ['kelas' => $kelasId];
        $jenis = $r->query('jenis');
        if ($hanyaTO) {
            $filter['jenis'] = 'tryout';
            if ($jenis !== null && $jenis !== '') {
                if (!isset(EvaluasiService::JENIS_TO[$jenis])) {
                    throw HttpException::validasi(['jenis' => 'Jenis TO tidak dikenal.']);
                }
                $filter['toJenis'] = $jenis;
            }
        } elseif ($jenis !== null && $jenis !== '') {
            if (!isset(AlurService::TERLIHAT[$jenis])) {
                throw HttpException::validasi(['jenis' => 'Jenis tidak dikenal.']);
            }
            $filter['jenis'] = $jenis;
        }
        $pt = $r->query('pertemuanId');
        if ($pt !== null && $pt !== '') {
            if (!preg_match('/^\d{1,10}$/', $pt)) {
                throw HttpException::validasi(['pertemuanId' => 'Filter tidak valid.']);
            }
            $filter['pertemuan'] = (int) $pt;
        }
        $list = array_values(array_filter($this->evaluasi->daftar($filter), fn ($e) => in_array($e['status'], AlurService::TERLIHAT[$e['jenis']], true)));
        $ids = array_map(fn ($e) => (int) $e['id'], $list);
        $this->akhiriKedaluwarsa($pid, $ids);
        $percobaan = $this->percobaan->milikPeserta($pid, $ids);
        $pertemuanKelas = $this->pertemuan->daftarKelas($kelasId);
        $alur = [];
        return array_map(function ($e) use ($pid, $percobaan, $pertemuanKelas, &$alur) {
            $ptId = $e['pertemuan_id'] !== null ? (int) $e['pertemuan_id'] : null;
            if ($ptId !== null && !isset($alur[$ptId])) {
                $alur[$ptId] = $this->kunciPertemuan($pid, $ptId);
            }
            $kunci = $ptId !== null ? ($alur[$ptId][$e['jenis'] . ':' . $e['id']] ?? '') : '';
            return $this->formatPeserta($e, $percobaan[(int) $e['id']] ?? [], PertemuanService::aksesPeserta($ptId, $pertemuanKelas), $kunci);
        }, $list);
    }

    /** GET /evaluasi/{id} (peserta) & GET /tryout/{id}: tanpa soal/kunci; + riwayat percobaan miliknya. */
    public function detail(array $user, int $id, bool $hanyaTO = false): array
    {
        [$e, $akses] = $this->evaluasiPeserta($user, $id, $hanyaTO);
        $pid = (int) $user['peserta_id'];
        $this->akhiriKedaluwarsa($pid, [$id]);
        $rows = $this->percobaan->milikPeserta($pid, [$id])[$id] ?? [];
        $kunci = $akses['bolehCatat'] ? $this->alur->alasanKunci($pid, $e['jenis'], $id, self::idAtauNull($e['pertemuan_id'])) : '';
        $hasil = $this->formatPeserta($e, $rows, $akses, $kunci);
        $hasil['riwayat'] = array_map(fn ($p) => self::ringkasPercobaan($p), $rows);
        return $hasil;
    }

    /** Dipakai BerkasService: peserta boleh melihat aktivitas (gambar kartu) ini? */
    public function bolehLihat(array $user, int $evaluasiId): bool
    {
        try {
            [, $akses] = $this->evaluasiPeserta($user, $evaluasiId);
            return $akses['bolehBaca'];
        } catch (HttpException) {
            return false;
        }
    }

    // ================================================================== mulai / lanjutkan

    /** POST /evaluasi/{id}/mulai — hasil { percobaan, baru }. */
    public function mulai(array $user, int $id): array
    {
        [$e, $akses] = $this->evaluasiPeserta($user, $id);
        $pid = (int) $user['peserta_id'];
        $this->akhiriKedaluwarsa($pid, [$id]);
        if (!$akses['bolehCatat']) {
            throw HttpException::forbidden($akses['alasan']);
        }
        $kunci = $this->alur->alasanKunci($pid, $e['jenis'], $id, self::idAtauNull($e['pertemuan_id']));
        if ($kunci !== '') {
            throw HttpException::forbidden($kunci);
        }
        try {
            [$pcId, $baru] = $this->transaksi(fn () => $this->mulaiDalamTransaksi($e, $pid));
        } catch (PDOException $x) {
            // Dua permintaan "mulai" bersamaan: yang kalah memakai percobaan yang sudah dibuat yang menang
            if (in_array(DbGalat::kunciDuplikat($x), ['uq_percobaan_satu_aktif', 'uq_percobaan_ke'], true)) {
                $aktif = $this->percobaan->aktif($pid, $id);
                if ($aktif) {
                    return ['percobaan' => $this->tampil($aktif, $e, false), 'baru' => false];
                }
                throw HttpException::konflik(self::LABEL_KERJA[$e['jenis']] . ' ini hanya dapat dikerjakan satu kali dan sudah selesai.');
            }
            if (str_contains($x->getMessage(), 'hanya dapat dikerjakan satu kali')) {
                throw HttpException::konflik(self::LABEL_KERJA[$e['jenis']] . ' ini hanya dapat dikerjakan satu kali dan sudah selesai.');
            }
            throw $x;
        }
        return ['percobaan' => $this->tampil($this->percobaan->cari($pcId), $e, false), 'baru' => $baru];
    }

    /** @return array{0: int, 1: bool} [id percobaan, baru?] */
    private function mulaiDalamTransaksi(array $e, int $pid): array
    {
        $id = (int) $e['id'];
        // Kunci baris peserta: "mulai" seorang peserta diproses satu per satu (satu percobaan aktif, sekali kerja)
        $this->peserta->kunci($pid) ?? throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        // Kunci baca evaluasi: susunan soal tidak berubah selama percobaan dibuat
        $ev = $this->evaluasi->kunciBaca($id);
        if (!$ev || !in_array($ev['status'], AlurService::TERLIHAT[$ev['jenis']], true)) {
            throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        }
        $e['status'] = $ev['status'];
        $aktif = $this->percobaan->aktif($pid, $id, true);
        if ($aktif) {
            if ($e['jenis'] === 'aktivitas') {
                $this->percobaan->mulaiUlang((int) $aktif['id']);   // "Coba Lagi" setelah percobaan yang tidak dikirim
                return [(int) $aktif['id'], false];
            }
            if (!self::habis($aktif)) {
                return [(int) $aktif['id'], false];                 // lanjutkan pengerjaan yang belum dikirim
            }
            $this->nilaiSoal($aktif, true);
        }
        $rows = $this->percobaan->milikPeserta($pid, [$id])[$id] ?? [];
        $pernahSelesai = (bool) array_filter($rows, fn ($r) => $r['status'] === 'Selesai');
        if ((int) $e['boleh_diulang'] !== 1 && $pernahSelesai) {
            throw HttpException::konflik(self::LABEL_KERJA[$e['jenis']] . ' ini hanya dapat dikerjakan satu kali dan sudah selesai.');
        }
        if ($e['jenis'] === 'kuis' && $e['status'] === 'Ditutup') {
            throw HttpException::konflik('Kuis ini sudah ditutup oleh pengajar.');
        }
        if ($e['jenis'] === 'tryout' && $e['status'] === 'Selesai') {
            throw HttpException::konflik("TO {$e['to_jenis']} ini sudah berakhir.");
        }
        $berbasisSoal = $e['jenis'] !== 'aktivitas' || $e['aktivitas_tipe'] === 'challenge';
        $soalIds = $berbasisSoal ? $this->soal->idEvaluasi($id) : [];
        $jumlah = $berbasisSoal ? count($soalIds) : ($this->aktivitas->jumlahButir([$id])[$id] ?? 0);
        if ($jumlah === 0) {
            throw HttpException::konflik(self::PESAN_TANPA_SOAL);
        }
        $batas = $e['jenis'] === 'aktivitas' ? 0 : (int) $e['durasi_menit'];
        $pcId = $this->percobaan->tambah($id, $pid, (int) $e['kelas_id'], $this->percobaan->nomorBerikut($pid, $id), $batas);
        if ($berbasisSoal) {
            $baris = [];
            foreach ($this->soal->ambil($soalIds) as $i => $s) {
                if ($s['soal']['tipe'] === 'jodoh') {
                    foreach ($s['opsi'] as $o) {
                        $baris[] = ['soal' => (int) $s['soal']['id'], 'urutan' => $i + 1, 'kiri' => (int) $o['id']];
                    }
                } else {
                    $baris[] = ['soal' => (int) $s['soal']['id'], 'urutan' => $i + 1, 'kiri' => null];
                }
            }
            $this->percobaan->buatJawabanSoal($pcId, $baris);
        }
        return [$pcId, true];
    }

    // ================================================================== baca percobaan

    /** GET /percobaan/{id} — peserta pemiliknya; Admin & pengampu kelas evaluasinya (lengkap dengan kunci). */
    public function percobaan(array $user, int $id): array
    {
        [$pc, $e, $staf] = $this->percobaanBoleh($user, $id);
        if ($pc['status'] === 'Sedang dikerjakan' && self::habis($pc)) {
            $this->akhiri((int) $pc['id']);
            $pc = $this->percobaan->cari($id);
        }
        return $this->tampil($pc, $e, $staf);
    }

    /** @return array{0: array, 1: array, 2: bool} [percobaan, evaluasi, staf?] */
    private function percobaanBoleh(array $user, int $id, bool $hanyaPemilik = false): array
    {
        $pc = $this->percobaan->cari($id);
        $e = $pc ? $this->evaluasi->cari((int) $pc['evaluasi_id']) : null;
        if (!$pc || !$e) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Data tidak ditemukan. Mungkin sudah dihapus.') : HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        }
        if ($user['role'] === 'peserta') {
            if ((int) $pc['peserta_id'] !== (int) $user['peserta_id']) {
                throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
            }
            [, $akses] = $this->evaluasiPeserta($user, (int) $e['id']);
            if (!$akses['bolehBaca']) {
                throw HttpException::forbidden($akses['alasan']);
            }
            return [$pc, $e, false];
        }
        if ($hanyaPemilik) {
            throw HttpException::forbidden('Hanya peserta yang dapat mengerjakan.');
        }
        $this->akses->pastikanKelolaKelas($user, (int) $e['kelas_id']);
        return [$pc, $e, true];
    }

    // ================================================================== simpan jawaban (soal)

    /**
     * PUT /percobaan/{id}/jawaban — { soalId, opsiId|null } atau jodoh { soalId, pasangan: [{ kiriId, pilihan: token|null }] };
     * boleh beberapa sekaligus: { jawaban: [ … ] }. Hanya selama percobaan berjalan, waktu belum habis, pertemuan Berjalan.
     */
    public function jawab(array $user, int $id, array $data): array
    {
        [$pc, $e] = $this->percobaanBoleh($user, $id, true);
        if ($e['jenis'] === 'aktivitas') {
            throw HttpException::validasi(['jawaban' => 'Jawaban aktivitas dikirim sekaligus saat selesai (POST /percobaan/{id}/selesai).']);
        }
        $daftar = is_array($data['jawaban'] ?? null) && array_is_list($data['jawaban']) ? $data['jawaban'] : [$data];
        if (!$daftar || count($daftar) > 100) {
            throw HttpException::validasi(['jawaban' => 'Kirim 1–100 jawaban.']);
        }
        $this->pastikanBolehMenulis($pc, $e);
        $hasil = $this->transaksi(function () use ($id, $daftar) {
            $pc = $this->percobaan->cari($id, true);
            if ($pc['status'] !== 'Sedang dikerjakan') {
                throw HttpException::konflik('Pengerjaan ini sudah selesai.');
            }
            if (self::habis($pc)) {
                return null;   // diakhiri di luar transaksi ini
            }
            $baris = $this->percobaan->jawabanSoal($id);
            $soal = $this->soalPercobaan($baris);
            foreach ($daftar as $j) {
                $this->terapkanJawaban($id, is_array($j) ? $j : [], $baris, $soal);
            }
            return $this->percobaan->jawabanSoal($id);
        });
        if ($hasil === null) {
            $this->akhiri($id);
            throw HttpException::konflik('Waktu pengerjaan sudah habis. Jawaban terakhir yang tersimpan telah dinilai.');
        }
        $pc = $this->percobaan->cari($id);
        $perSoal = [];
        foreach ($hasil as $b) {
            $perSoal[(int) $b['soal_id']] = ($perSoal[(int) $b['soal_id']] ?? false) || $b['opsi_id'] !== null;
        }
        return ['tersimpan' => count($daftar), 'dijawab' => count(array_filter($perSoal)), 'total' => count($perSoal), 'sisaDetik' => self::sisaDetik($pc)];
    }

    private function terapkanJawaban(int $pcId, array $j, array $baris, array $soal): void
    {
        $soalId = Masukan::bulat($j, 'soalId');
        $milik = array_values(array_filter($baris, fn ($b) => (int) $b['soal_id'] === $soalId));
        if ($soalId === null || !$milik || !isset($soal[$soalId])) {
            throw HttpException::validasi(['soalId' => 'Soal tidak termasuk pengerjaan ini.']);
        }
        $s = $soal[$soalId];
        if ($s['soal']['tipe'] !== 'jodoh') {
            $opsi = array_key_exists('opsiId', $j) && $j['opsiId'] !== null && $j['opsiId'] !== '' ? Masukan::bulat($j, 'opsiId') : null;
            if ($opsi === null && array_key_exists('opsiId', $j) && $j['opsiId'] !== null && $j['opsiId'] !== '') {
                throw HttpException::validasi(['opsiId' => 'Pilihan jawaban tidak valid.']);
            }
            if ($opsi !== null && !in_array($opsi, array_map(fn ($o) => (int) $o['id'], $s['opsi']), true)) {
                throw HttpException::validasi(['opsiId' => 'Pilihan jawaban tidak valid.']);
            }
            $this->percobaan->aturJawabanSoal((int) $milik[0]['id'], $opsi);
            return;
        }
        if (!is_array($j['pasangan'] ?? null)) {
            throw HttpException::validasi(['pasangan' => 'Kirim pasangan untuk soal menjodohkan.']);
        }
        $peta = $this->tokenKananJodoh($pcId, $s);
        foreach ($j['pasangan'] as $p) {
            $kiri = is_array($p) ? Masukan::bulat($p, 'kiriId') : null;
            $row = null;
            foreach ($milik as $b) {
                if ($kiri !== null && (int) $b['opsi_kiri_id'] === $kiri) {
                    $row = $b;
                }
            }
            $token = is_array($p) && is_string($p['pilihan'] ?? null) && $p['pilihan'] !== '' ? $p['pilihan'] : null;
            if ($row === null || ($token !== null && !isset($peta[$token]))) {
                throw HttpException::validasi(['pasangan' => 'Pasangan jawaban tidak valid.']);
            }
            $this->percobaan->aturJawabanSoal((int) $row['id'], $token !== null ? $peta[$token] : null);
        }
    }

    // ================================================================== kirim / selesai

    /**
     * POST /percobaan/{id}/selesai — kirim & nilai. Soal: dinilai dari jawaban tersimpan. Aktivitas: body { jawaban: … }
     * (bentuk per tipe, lihat dokumentasi). Mengirim ulang percobaan yang sudah selesai mengembalikan hasilnya (idempoten).
     */
    public function selesai(array $user, int $id, array $data): array
    {
        [$pc, $e] = $this->percobaanBoleh($user, $id, true);
        if ($pc['status'] === 'Selesai') {
            return $this->tampil($pc, $e, false);
        }
        if (self::habis($pc)) {
            $this->akhiri($id);
            return $this->tampil($this->percobaan->cari($id), $e, false);
        }
        [, $akses] = $this->evaluasiPeserta($user, (int) $e['id']);
        if (!$akses['bolehCatat']) {
            throw HttpException::konflik($akses['alasan'] . ' Pengerjaan dibekukan; jawaban yang sudah tersimpan tetap ada.');
        }
        $aktivitasButir = $e['jenis'] === 'aktivitas' && $e['aktivitas_tipe'] !== 'challenge';
        $jawaban = $data['jawaban'] ?? null;
        if (($e['jenis'] === 'aktivitas') && !is_array($jawaban)) {
            throw HttpException::validasi(['jawaban' => 'Kirim jawaban aktivitas.']);
        }
        $this->transaksi(function () use ($id, $e, $aktivitasButir, $jawaban) {
            $pc = $this->percobaan->cari($id, true);
            if ($pc['status'] !== 'Sedang dikerjakan') {
                return;   // sudah dikirim permintaan lain (klik ganda) → hasil yang ada dipakai
            }
            if ($aktivitasButir) {
                $this->nilaiAktivitas($pc, $e, $jawaban);
                return;
            }
            if ($e['jenis'] === 'aktivitas') {
                // Mini Challenge: jawaban dikirim sekaligus; lewat batas detik + toleransi → jawaban tidak dihitung
                $baris = $this->percobaan->jawabanSoal($id);
                $soal = $this->soalPercobaan($baris);
                $tepat = (int) $pc['detik_berjalan'] <= (int) $e['durasi_detik'] + self::TOLERANSI_DETIK;
                $dikirim = [];
                foreach (array_is_list($jawaban) ? $jawaban : [] as $j) {
                    $sid = is_array($j) ? Masukan::bulat($j, 'soalId') : null;
                    if ($sid === null || isset($dikirim[$sid])) {
                        throw HttpException::validasi(['jawaban' => 'Jawaban tantangan tidak valid (soal tidak dikenal atau ganda).']);
                    }
                    $dikirim[$sid] = true;
                    if ($tepat) {
                        $this->terapkanJawaban($id, $j, $baris, $soal);
                    } elseif (!array_filter($baris, fn ($b) => (int) $b['soal_id'] === $sid)) {
                        throw HttpException::validasi(['soalId' => 'Soal tidak termasuk pengerjaan ini.']);
                    }
                }
                $this->nilaiSoal($pc, false, (int) $pc['detik_berjalan'], true);
                return;
            }
            $this->nilaiSoal($pc, false);
        });
        return $this->tampil($this->percobaan->cari($id), $e, false);
    }

    /** Percobaan masih boleh ditulisi? (waktu habis → dinilai & 409; pertemuan tidak Berjalan → 409 dibekukan) */
    private function pastikanBolehMenulis(array $pc, array $e): void
    {
        if ($pc['status'] !== 'Sedang dikerjakan') {
            throw HttpException::konflik('Pengerjaan ini sudah selesai.');
        }
        if (self::habis($pc)) {
            $this->akhiri((int) $pc['id']);
            throw HttpException::konflik('Waktu pengerjaan sudah habis. Jawaban terakhir yang tersimpan telah dinilai.');
        }
        $akses = PertemuanService::aksesPeserta(self::idAtauNull($e['pertemuan_id']), $this->pertemuan->daftarKelas((int) $e['kelas_id']));
        if (!$akses['bolehCatat']) {
            throw HttpException::konflik($akses['alasan'] . ' Pengerjaan dibekukan; jawaban yang sudah tersimpan tetap ada.');
        }
    }

    // ================================================================== penilaian

    /** Waktu sudah lewat batas + toleransi? (hanya percobaan berbatas waktu) */
    private static function habis(array $pc): bool
    {
        return $pc['status'] === 'Sedang dikerjakan' && (int) $pc['batas_menit'] > 0
            && (int) $pc['detik_berjalan'] > (int) $pc['batas_menit'] * 60 + self::TOLERANSI_DETIK;
    }

    /** Akhiri percobaan yang waktunya habis (transaksi sendiri; aman dipanggil bersamaan). */
    private function akhiri(int $pcId): void
    {
        $this->transaksi(function () use ($pcId) {
            $pc = $this->percobaan->cari($pcId, true);
            if ($pc && self::habis($pc)) {
                $this->nilaiSoal($pc, true);
            }
        });
    }

    /** Nilai otomatis semua percobaan peserta (atau semua peserta) yang waktunya sudah habis — "lazy finalize". */
    private function akhiriKedaluwarsa(?int $pesertaId, ?array $evaluasiIds): void
    {
        foreach ($this->percobaan->kedaluwarsa($pesertaId, $evaluasiIds, self::TOLERANSI_DETIK) as $pcId) {
            $this->akhiri($pcId);
        }
    }

    /**
     * nilaiJawaban(): kosong bila tidak diisi (jodoh: semua pernyataan kosong); jodoh benar bila SEMUA pasangan benar.
     * Menandai is_benar tiap baris jawaban & menutup percobaan. Dipanggil di dalam transaksi dengan baris percobaan terkunci.
     */
    private function nilaiSoal(array $pc, bool $waktuHabis, ?int $durasiDetik = null, bool $gayaAktivitas = false): void
    {
        $baris = $this->percobaan->jawabanSoal((int) $pc['id']);
        $soal = $this->soalPercobaan($baris);
        $perSoal = [];
        foreach ($baris as $b) {
            $perSoal[(int) $b['urutan']][] = $b;
        }
        $benar = $kosong = 0;
        $tanda = [];
        foreach ($perSoal as $rows) {
            $s = $soal[(int) $rows[0]['soal_id']] ?? null;
            $opsi = [];
            foreach ($s['opsi'] ?? [] as $o) {
                $opsi[(int) $o['id']] = $o;
            }
            if (($s['soal']['tipe'] ?? '') === 'jodoh') {
                $semuaKosong = !array_filter($rows, fn ($r) => $r['opsi_id'] !== null);
                $semuaBenar = true;
                foreach ($rows as $r) {
                    $ok = $r['opsi_id'] !== null && isset($opsi[(int) $r['opsi_id']], $opsi[(int) $r['opsi_kiri_id']])
                        && $opsi[(int) $r['opsi_id']]['teks'] === $opsi[(int) $r['opsi_kiri_id']]['teks'];
                    $tanda[(int) $r['id']] = $ok;
                    $semuaBenar = $semuaBenar && $ok;
                }
                $kosong += $semuaKosong ? 1 : 0;
                $benar += !$semuaKosong && $semuaBenar ? 1 : 0;
                continue;
            }
            $r = $rows[0];
            $ok = $r['opsi_id'] !== null && (int) ($opsi[(int) $r['opsi_id']]['is_benar'] ?? 0) === 1;
            $tanda[(int) $r['id']] = $ok;
            $kosong += $r['opsi_id'] === null ? 1 : 0;
            $benar += $ok ? 1 : 0;
        }
        $total = count($perSoal);
        if ($gayaAktivitas) {
            $kosong = 0;   // simpanHasilAktivitas(): aktivitas (termasuk Mini Challenge) tidak mengenal "kosong"
        }
        $this->percobaan->tandaiJawabanSoal($tanda);
        $this->percobaan->selesaikan((int) $pc['id'], ['benar' => $benar, 'salah' => $total - $benar - $kosong, 'kosong' => $kosong, 'total' => $total,
            'skor' => SoalAturan::skor($benar, $total)], $waktuHabis, $durasiDetik);
    }

    /**
     * nilaiAktivitas() untuk 7 tipe berbutir. Jawaban harus memakai butir AKTIF saat ini; bila pengajar baru saja mengubah
     * isi aktivitas, pengiriman ditolak (409) agar tidak dinilai dengan kunci yang berbeda.
     */
    private function nilaiAktivitas(array $pc, array $e, mixed $jawaban): void
    {
        $tipe = (string) $e['aktivitas_tipe'];
        $baris = $this->aktivitas->baris((int) $e['id']);
        $item = $baris['item'];
        if (!$item) {
            throw HttpException::konflik(self::PESAN_TANPA_SOAL);
        }
        $jawaban = is_array($jawaban) ? $jawaban : [];
        $pcId = (int) $pc['id'];
        $byId = [];
        foreach ($item as $i => $it) {
            $byId[(int) $it['id']] = $i;
        }
        $berubah = fn () => HttpException::konflik('Isi aktivitas baru saja diubah pengajar. Muat ulang aktivitas, lalu kerjakan kembali.');
        $galat = fn (string $pesan) => HttpException::validasi(['jawaban' => $pesan]);
        $perItem = [];   // itemId → baris jawaban
        $ambilItem = function (mixed $j, string $kunci = 'itemId') use ($byId, $berubah, $galat, &$perItem) {
            $iid = is_array($j) ? Masukan::bulat($j, $kunci) : (is_int($j) || is_string($j) ? Masukan::bulat(['x' => $j], 'x') : null);
            if ($iid === null) {
                throw $galat('Jawaban tidak valid.');
            }
            if (!isset($byId[$iid])) {
                throw $berubah();
            }
            if (isset($perItem[$iid])) {
                throw $galat('Butir yang sama dijawab lebih dari sekali.');
            }
            return $iid;
        };

        switch ($tipe) {
            case 'matching':
                $peta = [];
                foreach ($item as $it) {
                    $peta[$this->token($pcId, 'kanan', (int) $it['id'])] = (int) $it['id'];
                }
                $dipakai = [];
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $tok = is_string($j['pasangan'] ?? null) && $j['pasangan'] !== '' ? $j['pasangan'] : null;
                    if ($tok !== null && !isset($peta[$tok])) {
                        throw $galat('Pasangan tidak dikenal.');
                    }
                    $pilih = $tok !== null ? $peta[$tok] : null;
                    if ($pilih !== null && isset($dipakai[$pilih])) {
                        throw $galat('Satu pasangan hanya boleh dipakai sekali.');
                    }
                    if ($pilih !== null) {
                        $dipakai[$pilih] = true;
                    }
                    $perItem[$iid] = ['item' => $iid, 'jitem' => $pilih, 'benar' => $pilih === $iid];
                }
                break;
            case 'drag_drop':
                $kategori = array_map(fn ($k) => (int) $k['id'], $baris['kategori']);
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $k = is_array($j) && ($j['kategoriId'] ?? null) !== null ? Masukan::bulat($j, 'kategoriId') : null;
                    if ($k !== null && !in_array($k, $kategori, true)) {
                        throw $berubah();
                    }
                    if (is_array($j) && ($j['kategoriId'] ?? null) !== null && $k === null) {
                        throw $galat('Kelompok tidak valid.');
                    }
                    $perItem[$iid] = ['item' => $iid, 'kategori' => $k, 'benar' => $k !== null && $k === (int) $item[$byId[$iid]]['kategori_id']];
                }
                break;
            case 'ordering':
                $peta = [];
                foreach ($item as $it) {
                    $peta[$this->token($pcId, 'langkah', (int) $it['id'])] = (int) $it['id'];
                }
                if (!array_is_list($jawaban) || count($jawaban) !== count($item)) {
                    throw $galat('Susun seluruh langkah (urutan lengkap).');
                }
                foreach ($jawaban as $pos => $tok) {
                    if (!is_string($tok) || !isset($peta[$tok])) {
                        throw $berubah();
                    }
                    $iid = $peta[$tok];
                    if (isset($perItem[$iid])) {
                        throw $galat('Setiap langkah hanya boleh muncul sekali.');
                    }
                    $perItem[$iid] = ['item' => $iid, 'posisi' => $pos + 1, 'benar' => $byId[$iid] === $pos];
                }
                break;
            case 'true_false':
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $v = is_array($j) ? ($j['benar'] ?? null) : null;
                    if ($v !== null && !is_bool($v)) {
                        throw $galat('Jawaban Benar/Salah harus true atau false.');
                    }
                    $perItem[$iid] = ['item' => $iid, 'bool' => $v, 'benar' => $v !== null && $v === ((int) $item[$byId[$iid]]['kunci_benar'] === 1)];
                    if ($v === null) {
                        unset($perItem[$iid]['bool']);
                    }
                }
                break;
            case 'image_selection':
                if (!array_is_list($jawaban)) {
                    throw $galat('Kirim daftar kartu yang dipilih.');
                }
                $dipilih = [];
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $dipilih[$iid] = true;
                    $perItem[$iid] = true;
                }
                $perItem = [];
                foreach ($item as $it) {
                    $iid = (int) $it['id'];
                    $pilih = isset($dipilih[$iid]);
                    $perItem[$iid] = ['item' => $iid, 'bool' => $pilih, 'benar' => $pilih === ((int) $it['kunci_benar'] === 1)];
                }
                break;
            case 'sentence_builder':
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $kata = is_array($j) && is_array($j['kata'] ?? null) && array_is_list($j['kata']) ? $j['kata'] : null;
                    $it = $item[$byId[$iid]];
                    $kartu = [...AktivitasAturan::kata((string) $it['teks']),
                        ...array_map(fn ($o) => $o['teks'], array_filter($baris['opsi'][$iid] ?? [], fn ($o) => $o['jenis'] === 'kata_pengecoh'))];
                    if ($kata === null) {
                        throw $galat('Kirim susunan kata untuk setiap kalimat.');
                    }
                    foreach ($kata as $w) {
                        $pos = is_string($w) ? array_search($w, $kartu, true) : false;
                        if ($pos === false) {
                            throw $galat('Susunan kata memakai kata yang tidak tersedia.');
                        }
                        unset($kartu[$pos]);
                    }
                    $teks = implode(' ', $kata);
                    $perItem[$iid] = ['item' => $iid, 'teks' => mb_substr($teks, 0, 500),
                        'benar' => $kata !== [] && $teks === implode(' ', AktivitasAturan::kata((string) $it['teks']))];
                }
                break;
            case 'find_error':
                foreach ($jawaban as $j) {
                    $iid = $ambilItem($j);
                    $bagian = array_values(array_filter($baris['opsi'][$iid] ?? [], fn ($o) => $o['jenis'] === 'bagian'));
                    $bid = is_array($j) && ($j['bagianId'] ?? null) !== null ? Masukan::bulat($j, 'bagianId') : null;
                    $pilih = null;
                    foreach ($bagian as $o) {
                        if ((int) $o['id'] === $bid) {
                            $pilih = $o;
                        }
                    }
                    if ($bid !== null && $pilih === null) {
                        throw $berubah();
                    }
                    $koreksi = is_array($j) && is_string($j['koreksi'] ?? null) ? AktivitasAturan::rapi($j['koreksi']) : '';
                    if (mb_strlen($koreksi) > 255) {
                        throw $galat('Perbaikan maksimal 255 karakter.');
                    }
                    $kunci = AktivitasAturan::rapi((string) $item[$byId[$iid]]['teks_pasangan']);
                    $perItem[$iid] = ['item' => $iid, 'opsi' => $pilih ? (int) $pilih['id'] : null, 'teks' => $koreksi !== '' ? $koreksi : null,
                        'benar' => $pilih !== null && (int) $pilih['is_kunci'] === 1 && $koreksi !== '' && mb_strtolower($koreksi) === mb_strtolower($kunci)];
                }
                break;
            default:
                throw $galat('Tipe aktivitas tidak dikenal.');
        }
        // Butir yang tidak dijawab dicatat kosong (salah) agar rincian lengkap
        foreach ($item as $it) {
            $iid = (int) $it['id'];
            $perItem[$iid] ??= ['item' => $iid, 'benar' => false];
        }
        $total = count($item);
        $benar = count(array_filter($perItem, fn ($b) => $b['benar']));
        $this->percobaan->simpanJawabanAktivitas($pcId, array_values($perItem));
        // simpanHasilAktivitas(): kosong = 0, salah = total − benar
        $this->percobaan->selesaikan($pcId, ['benar' => $benar, 'salah' => $total - $benar, 'kosong' => 0, 'total' => $total,
            'skor' => SoalAturan::skor($benar, $total)], false, (int) $pc['detik_berjalan']);
    }

    // ================================================================== tampilan percobaan

    /**
     * Bentuk JSON percobaan. Peserta: soal/butir TANPA kunci selama dikerjakan; setelah selesai + kunci, benar/salah &
     * pembahasan. Staf: selalu dengan kunci.
     */
    private function tampil(array $pc, array $e, bool $staf): array
    {
        $selesai = $pc['status'] === 'Selesai';
        $buka = $selesai || $staf;
        $hasil = [
            'id'            => (int) $pc['id'],
            'evaluasiId'    => (int) $e['id'],
            'jenisEvaluasi' => $e['jenis'],
            'jenis'         => $e['jenis'] === 'tryout' ? $e['to_jenis'] : $e['jenis'],
            'judul'         => $e['judul'],
            'pesertaId'     => (int) $pc['peserta_id'],
            'kelasId'       => (int) $pc['kelas_id'],
            'pertemuanId'   => self::idAtauNull($e['pertemuan_id']),
        ] + self::ringkasPercobaan($pc);
        if ($e['jenis'] === 'aktivitas') {
            $hasil['tipe'] = $e['aktivitas_tipe'];
            if ($e['aktivitas_tipe'] === 'challenge') {
                $hasil['batasDetik'] = (int) $e['durasi_detik'];
            }
        }
        if ($e['jenis'] !== 'aktivitas' || $e['aktivitas_tipe'] === 'challenge') {
            $hasil['soal'] = $this->tampilSoal((int) $pc['id'], $buka);
        } elseif ($selesai) {
            $hasil['rincian'] = $this->rincianAktivitas($pc, $e);
        } else {
            $hasil['aktivitas'] = $this->tampilAktivitas((int) $pc['id'], $e, $staf);
        }
        return $hasil;
    }

    private static function ringkasPercobaan(array $pc): array
    {
        $selesai = $pc['status'] === 'Selesai';
        return [
            'percobaanId' => (int) $pc['id'],
            'percobaanKe' => (int) $pc['percobaan_ke'],
            'status'      => $pc['status'],
            'mulai'       => self::waktu($pc['mulai']),
            'selesai'     => self::waktu($pc['selesai']),
            'batasMenit'  => (int) $pc['batas_menit'],
            'sisaDetik'   => self::sisaDetik($pc),
            'hasil'       => $selesai ? ['benar' => self::angka($pc['benar']), 'salah' => self::angka($pc['salah']), 'kosong' => self::angka($pc['kosong']),
                'total' => self::angka($pc['total']), 'skor' => self::angka($pc['skor']), 'durasiDetik' => self::angka($pc['durasi_detik'])] : null,
        ];
    }

    private static function sisaDetik(array $pc): ?int
    {
        if ($pc['status'] !== 'Sedang dikerjakan' || (int) $pc['batas_menit'] === 0) {
            return null;
        }
        return max(0, (int) $pc['batas_menit'] * 60 - (int) $pc['detik_berjalan']);
    }

    /** Soal percobaan (susunan saat mulai, dari jawaban_peserta). */
    private function tampilSoal(int $pcId, bool $buka): array
    {
        $baris = $this->percobaan->jawabanSoal($pcId);
        $soal = $this->soalPercobaan($baris);
        $perSoal = [];
        foreach ($baris as $b) {
            $perSoal[(int) $b['urutan']][] = $b;
        }
        $hasil = [];
        foreach ($perSoal as $nomor => $rows) {
            $s = $soal[(int) $rows[0]['soal_id']] ?? null;
            if (!$s) {
                continue;
            }
            $x = ['nomor' => $nomor, 'soalId' => (int) $s['soal']['id'], 'tipe' => $s['soal']['tipe'], 'teks' => $s['soal']['teks']];
            if ($s['soal']['tipe'] === 'jodoh') {
                $teksOpsi = [];
                foreach ($s['opsi'] as $o) {
                    $teksOpsi[(int) $o['id']] = $o['teks'];
                }
                $kananTeks = [];
                $tokenTeks = [];
                foreach ($this->tokenKananJodoh($pcId, $s) as $tok => $opsiId) {
                    $kananTeks[] = ['token' => $tok, 'teks' => $teksOpsi[$opsiId]];
                    $tokenTeks[$teksOpsi[$opsiId]] = $tok;
                }
                // Token untuk setiap opsi = token teks kanannya (opsi bertekstual sama berbagi satu token)
                $tokenDariOpsi = array_map(fn ($t) => $tokenTeks[$t] ?? null, $teksOpsi);
                $x['kiri'] = array_map(fn ($o) => ['id' => (int) $o['id'], 'teks' => (string) $o['teks_kiri']], $s['opsi']);
                $x['kanan'] = $kananTeks;
                $x['jawaban'] = array_map(fn ($r) => ['kiriId' => (int) $r['opsi_kiri_id'], 'pilihan' => $r['opsi_id'] !== null ? ($tokenDariOpsi[(int) $r['opsi_id']] ?? null) : null], $rows);
                if ($buka) {
                    $x['kunci'] = array_map(fn ($r) => ['kiriId' => (int) $r['opsi_kiri_id'], 'pilihan' => $tokenDariOpsi[(int) $r['opsi_kiri_id']] ?? null], $rows);
                    $x['benar'] = !array_filter($rows, fn ($r) => (int) $r['is_benar'] !== 1);
                }
            } else {
                $x['opsi'] = array_map(fn ($o) => ['id' => (int) $o['id'], 'teks' => $o['teks']], $s['opsi']);
                $x['jawaban'] = $rows[0]['opsi_id'] !== null ? (int) $rows[0]['opsi_id'] : null;
                if ($buka) {
                    $kunci = null;
                    foreach ($s['opsi'] as $o) {
                        if ((int) $o['is_benar'] === 1) {
                            $kunci = (int) $o['id'];
                        }
                    }
                    $x['kunci'] = $kunci;
                    $x['benar'] = $rows[0]['is_benar'] !== null ? (int) $rows[0]['is_benar'] === 1 : ($x['jawaban'] !== null && $x['jawaban'] === $kunci);
                }
            }
            if ($buka) {
                $x['pembahasan'] = (string) ($s['soal']['pembahasan'] ?? '');
            }
            $hasil[] = $x;
        }
        return $hasil;
    }

    /** Isi aktivitas untuk dikerjakan: TANPA kunci; susunan acak tetap per percobaan. */
    private function tampilAktivitas(int $pcId, array $e, bool $staf): array
    {
        $baris = $this->aktivitas->baris((int) $e['id']);
        $item = $baris['item'];
        $opsi = fn (array $it, string $jenis) => array_values(array_filter($baris['opsi'][(int) $it['id']] ?? [], fn ($o) => $o['jenis'] === $jenis));
        switch ($e['aktivitas_tipe']) {
            case 'matching':
                return ['kiri' => array_map(fn ($it) => ['itemId' => (int) $it['id'], 'teks' => (string) $it['teks']], $item),
                    'kanan' => $this->acak($pcId, array_map(fn ($it) => ['token' => $this->token($pcId, 'kanan', (int) $it['id']), 'teks' => (string) $it['teks_pasangan']], $item), 'token')];
            case 'drag_drop':
                return ['kategori' => array_map(fn ($k) => ['id' => (int) $k['id'], 'nama' => $k['nama']], $baris['kategori']),
                    'kartu' => $this->acak($pcId, array_map(fn ($it) => ['itemId' => (int) $it['id'], 'teks' => (string) $it['teks']], $item), 'itemId')];
            case 'ordering':
                return ['langkah' => $this->acak($pcId, array_map(fn ($it) => ['token' => $this->token($pcId, 'langkah', (int) $it['id']), 'teks' => (string) $it['teks']], $item), 'token')];
            case 'true_false':
                return ['pernyataan' => array_map(fn ($it) => ['itemId' => (int) $it['id'], 'teks' => (string) $it['teks']], $item)];
            case 'image_selection':
                return ['pertanyaan' => (string) $e['aktivitas_pertanyaan'], 'kartu' => $this->acak($pcId, array_map(fn ($it) => ['itemId' => (int) $it['id'],
                    'gambar' => $it['gambar_berkas_id'] !== null ? '' : (string) $it['gambar'], 'gambarUrl' => $it['gambar_berkas_id'] !== null ? '/berkas/' . (int) $it['gambar_berkas_id'] : null,
                    'label' => (string) $it['teks']], $item), 'itemId')];
            case 'sentence_builder':
                return ['kalimat' => array_map(function ($it) use ($pcId, $opsi) {
                    $kata = [...AktivitasAturan::kata((string) $it['teks']), ...array_map(fn ($o) => $o['teks'], $opsi($it, 'kata_pengecoh'))];
                    $urut = $this->acak($pcId, array_map(fn ($w, $i) => ['i' => (int) $it['id'] . '-' . $i, 'w' => $w], $kata, array_keys($kata)), 'i');
                    return ['itemId' => (int) $it['id'], 'kata' => array_column($urut, 'w')];
                }, $item)];
            case 'find_error':
                return ['butir' => array_map(function ($it) use ($pcId, $opsi) {
                    $pengecoh = array_map(fn ($o) => $o['teks'], $opsi($it, 'koreksi_pengecoh'));
                    $pilihan = $pengecoh ? [(string) $it['teks_pasangan'], ...$pengecoh] : [];
                    $urut = $this->acak($pcId, array_map(fn ($w, $i) => ['i' => (int) $it['id'] . '-' . $i, 'w' => $w], $pilihan, array_keys($pilihan)), 'i');
                    return ['itemId' => (int) $it['id'], 'bagian' => array_map(fn ($o) => ['id' => (int) $o['id'], 'teks' => $o['teks']], $opsi($it, 'bagian')),
                        'pilihanKoreksi' => array_column($urut, 'w')];
                }, $item)];
        }
        return [];
    }

    /** Rincian hasil aktivitas berbutir (dari butir yang dijawab — tetap utuh walau isi aktivitas diubah kemudian). */
    private function rincianAktivitas(array $pc, array $e): array
    {
        $jawaban = $this->percobaan->jawabanAktivitas((int) $pc['id']);
        $baris = $this->aktivitas->baris((int) $e['id'], true);
        $item = [];
        foreach ($baris['item'] as $it) {
            $item[(int) $it['id']] = $it;
        }
        $kategori = [];
        foreach ($baris['kategori'] as $k) {
            $kategori[(int) $k['id']] = $k['nama'];
        }
        $dijawab = array_values(array_filter(array_map(fn ($j) => $item[(int) $j['item_id']] ?? null, $jawaban)));
        $posisiBenar = [];
        foreach ($dijawab as $i => $it) {
            $posisiBenar[(int) $it['id']] = $i + 1;
        }
        $opsi = fn (int $iid, string $jenis) => array_values(array_filter($baris['opsi'][$iid] ?? [], fn ($o) => $o['jenis'] === $jenis));
        return array_values(array_filter(array_map(function ($j) use ($e, $item, $kategori, $posisiBenar, $opsi) {
            $it = $item[(int) $j['item_id']] ?? null;
            if (!$it) {
                return null;
            }
            $iid = (int) $it['id'];
            $x = ['itemId' => $iid, 'benar' => (int) $j['is_benar'] === 1];
            switch ($e['aktivitas_tipe']) {
                case 'matching':
                    return $x + ['kiri' => (string) $it['teks'], 'kunci' => (string) $it['teks_pasangan'],
                        'jawaban' => $j['jawaban_item_id'] !== null ? (string) ($item[(int) $j['jawaban_item_id']]['teks_pasangan'] ?? '') : null];
                case 'drag_drop':
                    return $x + ['teks' => (string) $it['teks'], 'kunci' => $kategori[(int) $it['kategori_id']] ?? null,
                        'jawaban' => $j['jawaban_kategori_id'] !== null ? ($kategori[(int) $j['jawaban_kategori_id']] ?? null) : null];
                case 'ordering':
                    return $x + ['teks' => (string) $it['teks'], 'kunci' => $posisiBenar[$iid], 'jawaban' => self::angka($j['jawaban_posisi'])];
                case 'true_false':
                    return $x + ['teks' => (string) $it['teks'], 'kunci' => (int) $it['kunci_benar'] === 1,
                        'jawaban' => $j['jawaban_bool'] !== null ? (int) $j['jawaban_bool'] === 1 : null, 'penjelasan' => (string) ($it['penjelasan'] ?? '')];
                case 'image_selection':
                    return $x + ['label' => (string) $it['teks'], 'gambar' => $it['gambar_berkas_id'] !== null ? '' : (string) $it['gambar'],
                        'gambarUrl' => $it['gambar_berkas_id'] !== null ? '/berkas/' . (int) $it['gambar_berkas_id'] : null,
                        'kunci' => (int) $it['kunci_benar'] === 1, 'jawaban' => (int) $j['jawaban_bool'] === 1];
                case 'sentence_builder':
                    return $x + ['kunci' => implode(' ', AktivitasAturan::kata((string) $it['teks'])), 'jawaban' => $j['jawaban_teks']];
                default:   // find_error
                    $bagian = $opsi($iid, 'bagian');
                    $salah = null;
                    $dipilih = null;
                    foreach ($bagian as $n => $o) {
                        $salah = (int) $o['is_kunci'] === 1 ? $n : $salah;
                        $dipilih = (int) $o['id'] === (int) $j['jawaban_opsi_id'] ? $n : $dipilih;
                    }
                    return $x + ['bagian' => array_map(fn ($o) => $o['teks'], $bagian), 'kunciBagian' => $salah, 'kunciKoreksi' => (string) $it['teks_pasangan'],
                        'jawabanBagian' => $dipilih, 'jawabanKoreksi' => $j['jawaban_teks'], 'penjelasan' => (string) ($it['penjelasan'] ?? '')];
            }
        }, $jawaban)));
    }

    // ================================================================== pemantauan (staf)

    /** GET /evaluasi/{id}/pemantauan — getPemantauan(): seluruh peserta kelas + peserta pindah yang punya percobaan. */
    public function pemantauan(array $user, int $id): array
    {
        $e = $this->evaluasiService->evaluasiLihat($user, $id);
        $this->akhiriKedaluwarsa(null, [$id]);
        $kelasId = (int) $e['kelas_id'];
        $rekam = $this->percobaan->milikEvaluasi($id);
        $dariKelas = $this->peserta->daftar(['kelas' => $kelasId]);
        $ada = array_map(fn ($p) => (int) $p['id'], $dariKelas);
        $pindah = [];
        foreach (array_keys($rekam) as $pid) {
            if (!in_array($pid, $ada, true) && ($p = $this->peserta->cari($pid))) {
                $pindah[] = $p;
            }
        }
        $jenis = $e['jenis'];
        $baris = array_map(function ($p) use ($e, $rekam, $kelasId, $jenis) {
            $rows = $rekam[(int) $p['id']] ?? [];
            $s = AlurService::statusItem($e, $rows);
            $status = $jenis === 'aktivitas' ? ($s['hasil'] ? 'Selesai' : 'Belum Mengerjakan')
                : (!$rows ? 'Belum Mengerjakan' : ($s['aktifId'] !== null ? 'Sedang Mengerjakan' : 'Sudah Mengerjakan'));
            $nilai = in_array($jenis, ['latihan', 'aktivitas'], true) ? $s['skorTerbaik'] : ($status === 'Sudah Mengerjakan' ? $s['skor'] : null);
            $terakhir = null;
            foreach ($rows as $r) {
                if ($r['status'] === 'Selesai' || $terakhir === null) {
                    $terakhir = $r;
                }
            }
            return [
                'peserta'     => ['id' => (int) $p['id'], 'nis' => $p['nis'], 'nama' => $p['nama']],
                'kelasId'     => $p['kelas_id'] !== null ? (int) $p['kelas_id'] : null,
                'status'      => $status,
                'nilai'       => $nilai,
                'percobaan'   => $s['percobaan'],
                'terakhir'    => $terakhir ? self::ringkasPercobaan($terakhir) : null,
                'pindahKelas' => $p['kelas_id'] === null || (int) $p['kelas_id'] !== $kelasId,
            ];
        }, [...$dariKelas, ...$pindah]);
        $hitung = fn (array $daftar) => count(array_filter($baris, fn ($b) => in_array($b['status'], $daftar, true)));
        $bernilai = array_values(array_filter($baris, fn ($b) => $b['nilai'] !== null));
        $sudah = $hitung(['Sudah Mengerjakan', 'Selesai']);
        $sedang = $hitung(['Sedang Mengerjakan']);
        return [
            'evaluasi'   => $this->evaluasiService->format($e, null, null),
            'statusList' => self::STATUS_PEMANTAUAN[$jenis],
            'baris'      => $baris,
            'ringkasan'  => ['terdaftar' => count($dariKelas), 'sudah' => $sudah, 'sedang' => $sedang, 'belum' => count($baris) - $sudah - $sedang,
                'rataRata' => $bernilai ? round(array_sum(array_column($bernilai, 'nilai')) / count($bernilai), 1) : null, 'bernilai' => count($bernilai)],
        ];
    }

    // ================================================================== alur pertemuan (peserta)

    /** GET /pertemuan/{id}/alur — langkah Pretest → Modul → Aktivitas → Latihan → Kuis + status kunci tiap item. */
    public function alurPertemuan(array $user, int $pertemuanId): array
    {
        $p = $this->pertemuan->cari($pertemuanId);
        if (!$p || !$this->aksesRepo->pesertaTerdaftar((int) $user['peserta_id'], (int) $p['kelas_id'])) {
            throw HttpException::forbidden('Anda tidak memiliki akses ke pertemuan ini.');
        }
        $pid = (int) $user['peserta_id'];
        $this->akhiriKedaluwarsa($pid, null);
        $alur = $this->alur->pertemuan($pid, $p);
        return ['pertemuan' => ['id' => (int) $p['id'], 'nomor' => (int) $p['nomor'], 'judul' => $p['judul'], 'kelasId' => (int) $p['kelas_id']]] + $alur;
    }

    /** "jenis:id" → alasan kunci (saat Berjalan). */
    private function kunciPertemuan(int $pid, int $pertemuanId): array
    {
        $p = $this->pertemuan->cari($pertemuanId);
        if (!$p) {
            return [];
        }
        $alur = $this->alur->pertemuan($pid, $p);
        $peta = [];
        if (!$alur['akses']['bolehCatat']) {
            return $peta;
        }
        foreach ($alur['langkah'] as $l) {
            foreach ($l['items'] as $x) {
                $peta[$x['jenis'] . ':' . $x['id']] = $x['terkunci'] ? $x['alasan'] : '';
            }
        }
        return $peta;
    }

    // ================================================================== bantu

    private function kelasAktif(array $user): ?int
    {
        $id = $this->kelas->daftar(['peserta' => (int) $user['peserta_id']])[0]['id'] ?? null;
        return $id !== null ? (int) $id : null;
    }

    /**
     * Evaluasi yang TERLIHAT peserta: di kelas tempat ia terdaftar, status terbit. Selain itu 403 (tidak dibocorkan).
     * @return array{0: array, 1: array} [evaluasi, akses jadwal pertemuan]
     */
    private function evaluasiPeserta(array $user, int $id, bool $hanyaTO = false): array
    {
        $e = $this->evaluasi->cari($id);
        if (!$e || ($hanyaTO && $e['jenis'] !== 'tryout') || !in_array($e['status'], AlurService::TERLIHAT[$e['jenis']] ?? [], true)
            || $user['peserta_id'] === null || !$this->aksesRepo->pesertaTerdaftar((int) $user['peserta_id'], (int) $e['kelas_id'])) {
            throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        }
        return [$e, PertemuanService::aksesPeserta(self::idAtauNull($e['pertemuan_id']), $this->pertemuan->daftarKelas((int) $e['kelas_id']))];
    }

    /** Item evaluasi untuk peserta: data umum (tanpa soal/kunci) + hasil miliknya + akses (jadwal, kunci alur, boleh mulai). */
    private function formatPeserta(array $e, array $rows, array $akses, string $kunci): array
    {
        $id = (int) $e['id'];
        $hasil = $this->evaluasiService->format($e, null, null);
        $berbasisSoal = $e['jenis'] !== 'aktivitas' || $e['aktivitas_tipe'] === 'challenge';
        $jumlah = $berbasisSoal ? ($this->soal->jumlahPerEvaluasi([$id])[$id] ?? 0) : ($this->aktivitas->jumlahButir([$id])[$id] ?? 0);
        $hasil[$e['jenis'] === 'aktivitas' ? 'jumlahButir' : 'soalTersedia'] = $jumlah;
        if ($e['jenis'] === 'tryout') {
            $hasil['jumlahSoal'] = $jumlah;
        }
        $s = AlurService::statusItem($e, $rows);
        $alasan = '';
        if (!$akses['bolehCatat']) {
            $alasan = $akses['alasan'];
        } elseif ($kunci !== '') {
            $alasan = $kunci;
        } elseif ((int) $e['boleh_diulang'] !== 1 && $s['tuntas'] && $s['aktifId'] === null) {
            $alasan = self::LABEL_KERJA[$e['jenis']] . ' ini hanya dapat dikerjakan satu kali dan sudah selesai.';
        } elseif ($e['jenis'] === 'kuis' && $e['status'] === 'Ditutup' && $s['aktifId'] === null) {
            $alasan = 'Kuis ini sudah ditutup oleh pengajar.';
        } elseif ($e['jenis'] === 'tryout' && $e['status'] === 'Selesai' && $s['aktifId'] === null) {
            $alasan = "TO {$e['to_jenis']} ini sudah berakhir.";
        } elseif ($jumlah === 0) {
            $alasan = self::PESAN_TANPA_SOAL;
        }
        $hasil['hasil'] = $s;
        $hasil['akses'] = ['jadwal' => $akses['status'], 'bolehBaca' => $akses['bolehBaca'], 'terkunci' => $kunci !== '' || !$akses['bolehBaca'],
            'alasanKunci' => $kunci !== '' ? $kunci : (!$akses['bolehBaca'] ? $akses['alasan'] : ''), 'bolehMulai' => $alasan === '', 'alasan' => $alasan];
        return $hasil;
    }

    /** Soal (+ opsi, termasuk soal versi lama yang terhapus lunak) yang dipakai baris jawaban. @return array<int, array{soal, opsi}> */
    private function soalPercobaan(array $baris): array
    {
        $ids = array_values(array_unique(array_map(fn ($b) => (int) $b['soal_id'], $baris)));
        $hasil = [];
        foreach ($this->soal->ambil($ids) as $s) {
            $hasil[(int) $s['soal']['id']] = $s;
        }
        return $hasil;
    }

    /** Jodoh: token → id opsi (satu token per teks kanan yang berbeda), urutan acak tetap per percobaan. */
    private function tokenKananJodoh(int $pcId, array $s): array
    {
        $teks = [];
        foreach ($s['opsi'] as $o) {
            $teks[$o['teks']] ??= (int) $o['id'];
        }
        $daftar = [];
        foreach ($teks as $t => $opsiId) {
            $daftar[] = ['token' => $this->token($pcId, 'jodoh', $opsiId), 'id' => $opsiId];
        }
        $peta = [];
        foreach ($this->acak($pcId, $daftar, 'token') as $x) {
            $peta[$x['token']] = $x['id'];
        }
        return $peta;
    }

    /** Token tidak dapat ditebak (HMAC rahasia server) untuk pasangan/langkah dalam satu percobaan. */
    private function token(int $pcId, string $jenis, int $id): string
    {
        return substr(hash_hmac('sha256', "{$jenis}|{$pcId}|{$id}", $this->rahasia()), 0, 20);
    }

    /** Urutan acak tetap per percobaan (sama setiap kali dibuka). */
    private function acak(int $pcId, array $daftar, string $kunci): array
    {
        $r = $this->rahasia();
        usort($daftar, fn ($a, $b) => strcmp(hash_hmac('sha256', "acak|{$pcId}|{$a[$kunci]}", $r), hash_hmac('sha256', "acak|{$pcId}|{$b[$kunci]}", $r)));
        return $daftar;
    }

    /**
     * Kunci rahasia pengerjaan: dibuat otomatis sekali (32 byte acak) di storage/rahasia — tidak masuk Git.
     * Deployment container (Vercel): diambil dari environment KUNCI_PENGERJAAN agar SAMA di semua instance dan
     * tidak hilang saat container dimulai ulang (kunci berbeda per instance = token pengerjaan ditolak acak).
     */
    private function rahasia(): string
    {
        if ($this->rahasia !== null) {
            return $this->rahasia;
        }
        $c = dellearn_config();
        $dariEnv = trim((string) $c['KUNCI_PENGERJAAN']);
        if ($dariEnv !== '') {
            if (!preg_match('/^[0-9a-f]{64,}$/i', $dariEnv)) {
                throw new RuntimeException('KUNCI_PENGERJAAN harus berupa minimal 64 karakter heksadesimal.');
            }
            return $this->rahasia = $dariEnv;
        }
        if ($c['DEPLOY_SERVERLESS'] === '1') {
            throw new RuntimeException('DEPLOY_SERVERLESS=1 mewajibkan environment KUNCI_PENGERJAAN.');
        }
        $folder = dirname(__DIR__, 2) . '/storage/rahasia';
        $file = $folder . '/kunci_pengerjaan.key';
        if (!is_file($file)) {
            if (!is_dir($folder) && !mkdir($folder, 0750, true) && !is_dir($folder)) {
                throw new RuntimeException('Folder kunci rahasia tidak dapat dibuat.');
            }
            $h = @fopen($file, 'x');   // 'x': gagal bila file sudah dibuat request lain → baca milik request itu
            if ($h !== false) {
                fwrite($h, bin2hex(random_bytes(32)));
                fclose($h);
            }
        }
        $isi = '';
        for ($i = 0; $i < 20 && strlen($isi) < 64; $i++) {
            $isi = trim((string) @file_get_contents($file));
            if (strlen($isi) < 64) {
                usleep(50_000);
            }
        }
        if (strlen($isi) < 64) {
            throw new RuntimeException('Kunci rahasia pengerjaan tidak dapat dibaca.');
        }
        return $this->rahasia = $isi;
    }

    private static function idAtauNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function angka(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function waktu(?string $v): ?string
    {
        return $v === null ? null : str_replace(' ', 'T', $v);
    }
}
