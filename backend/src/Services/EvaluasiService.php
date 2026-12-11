<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Core\Request;
use DelLearn\Repositories\AktivitasRepository;
use DelLearn\Repositories\BerkasRepository;
use DelLearn\Repositories\EvaluasiRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\SoalRepository;
use PDO;
use PDOException;

/**
 * Pengelolaan (Admin & pengampu) Pretest, Aktivitas Interaktif, Latihan Soal, Kuis, Try Out + Kelola Soal.
 * Aturan & pesan mengikuti validateEvaluasi(), validateKuis(), validateTO(), normalisasiEvaluasi(),
 * getItemKelolaSoal()/simpanSoalItem(), getSoalTO(), tandaiKomponenSiap() dan geserUrutanAktivitas() di script.js.
 *
 * Soal yang sudah dijawab peserta tidak pernah diubah: perubahan menjadi soal versi baru (SoalRepository),
 * sehingga hasil lama tetap menampilkan soal yang benar-benar dikerjakan.
 */
final class EvaluasiService
{
    use Transaksi;

    public const JENIS = ['pretest', 'aktivitas', 'latihan', 'kuis'];
    public const STATUS = [
        'pretest' => ['Aktif', 'Draft'], 'aktivitas' => ['Aktif', 'Draft'], 'latihan' => ['Aktif', 'Draft'],
        'kuis' => ['Draft', 'Aktif', 'Ditutup'], 'tryout' => ['Draft', 'Terjadwal', 'Selesai'],
    ];
    public const LABEL = ['pretest' => 'Pretest', 'aktivitas' => 'Aktivitas Interaktif', 'latihan' => 'Latihan Soal', 'kuis' => 'Kuis', 'tryout' => 'Try Out'];
    public const PRETEST_SOAL = 5;
    public const LATIHAN_TARGET = 10;
    public const KUIS_MAKS = 100;
    public const TO_MIN = 10;
    public const TO_MAKS = 100;
    public const JENIS_TO = [
        'PTS' => ['nama' => 'Penilaian Tengah Semester', 'dari' => 1, 'sampai' => 6],
        'PAS' => ['nama' => 'Penilaian Akhir Semester', 'dari' => 7, 'sampai' => 12],
    ];
    /** Jenis yang otomatis menandai komponen pertemuan "siap" saat disimpan Aktif (JENIS_EVALUASI[...].komponen). */
    public const KOMPONEN = ['pretest', 'aktivitas', 'latihan'];
    public const BATAS_GAMBAR_AKTIVITAS = 200 * 1024;

    public function __construct(
        private readonly PDO $db,
        private readonly EvaluasiRepository $evaluasi,
        private readonly SoalRepository $soal,
        private readonly AktivitasRepository $aktivitas,
        private readonly KelasRepository $kelas,
        private readonly PertemuanRepository $pertemuan,
        private readonly BerkasRepository $berkas,
        private readonly AksesService $akses
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    // ================================================================== baca (Admin & Pengajar)

    /** GET /evaluasi?jenis=&kelasId=&pertemuanId= — Admin semua; Pengajar kelas yang diampu. */
    public function daftar(array $user, Request $r): array
    {
        $filter = $this->filter($r, [...self::JENIS, 'tryout']);
        if ($user['role'] === 'pengajar') {
            if (isset($filter['kelas'])) {
                $this->akses->pastikanKelas($user, $filter['kelas']);
            }
            $filter['pengajar'] = (int) $user['pengajar_id'];
        }
        return $this->formatDaftar($this->evaluasi->daftar($filter));
    }

    /** GET /tryout?jenis=PTS|PAS&kelasId= — Admin semua; Pengajar (lihat saja) kelas yang diampu. */
    public function daftarTO(array $user, Request $r): array
    {
        $filter = $this->filter($r, ['tryout']);
        $filter['jenis'] = 'tryout';
        $jenisTO = $r->query('jenis');
        if ($jenisTO !== null && $jenisTO !== '') {
            if (!isset(self::JENIS_TO[$jenisTO])) {
                throw HttpException::validasi(['jenis' => 'Jenis TO tidak dikenal.']);
            }
            $filter['toJenis'] = $jenisTO;
        }
        if ($user['role'] === 'pengajar') {
            if (isset($filter['kelas'])) {
                $this->akses->pastikanKelas($user, $filter['kelas']);
            }
            $filter['pengajar'] = (int) $user['pengajar_id'];
        }
        return $this->formatDaftar($this->evaluasi->daftar($filter));
    }

    private function filter(Request $r, array $jenisBoleh): array
    {
        $filter = [];
        $jenis = $r->query('jenis');
        if ($jenis !== null && $jenis !== '' && $jenisBoleh !== ['tryout']) {
            if (!in_array($jenis, $jenisBoleh, true)) {
                throw HttpException::validasi(['jenis' => 'Jenis tidak dikenal.']);
            }
            $filter['jenis'] = $jenis;
        }
        foreach (['kelasId' => 'kelas', 'pertemuanId' => 'pertemuan'] as $q => $f) {
            $v = $r->query($q);
            if ($v !== null && $v !== '') {
                if (!preg_match('/^\d{1,10}$/', $v)) {
                    throw HttpException::validasi([$q => 'Filter tidak valid.']);
                }
                $filter[$f] = (int) $v;
            }
        }
        return $filter;
    }

    private function formatDaftar(array $list): array
    {
        $ids = array_map(fn ($e) => (int) $e['id'], $list);
        $jumlah = $this->soal->jumlahPerEvaluasi($ids);
        $butir = $this->aktivitas->jumlahButir($ids);
        $kerja = $this->evaluasi->hitungPengerjaan($ids);
        return array_map(fn ($e) => $this->format($e, null, null, [
            'soalTersedia' => $jumlah[(int) $e['id']] ?? 0,
            'jumlahButir'  => $e['jenis'] === 'aktivitas' ? ($e['aktivitas_tipe'] === 'challenge' ? ($jumlah[(int) $e['id']] ?? 0) : ($butir[(int) $e['id']] ?? 0)) : null,
            'pengerjaan'   => $kerja[(int) $e['id']] ?? ['selesai' => 0, 'sedang' => 0],
        ]), $list);
    }

    /** GET /evaluasi/{id} (staf) — lengkap dengan soal (+ kunci & pembahasan) dan konten aktivitas. */
    public function detail(array $user, int $id): array
    {
        $e = $this->evaluasiLihat($user, $id);
        return $this->formatLengkap($e);
    }

    public function formatLengkap(array $e): array
    {
        $id = (int) $e['id'];
        $soal = array_map(fn ($x) => SoalAturan::dariBaris($x['soal'], $x['opsi']), $this->soal->ambil($this->soal->idEvaluasi($id)));
        $konten = $e['jenis'] === 'aktivitas' ? $this->kontenStaf($e) : null;
        $kerja = $this->evaluasi->hitungPengerjaan([$id])[$id] ?? ['selesai' => 0, 'sedang' => 0];
        $tambahan = ['soalTersedia' => count($soal), 'pengerjaan' => $kerja];
        if ($e['jenis'] === 'aktivitas') {
            $tambahan['jumlahButir'] = AktivitasAturan::jumlahButir((string) $e['aktivitas_tipe'], $konten, count($soal));
        }
        if ($e['jenis'] === 'tryout') {
            $tambahan['tersusun'] = $this->toTersusun($e);
        }
        return $this->format($e, $soal, $konten, $tambahan);
    }

    /** Konten aktivitas untuk staf: gambar unggahan + URL unduh berizin. */
    private function kontenStaf(array $e): array
    {
        $baris = $this->aktivitas->baris((int) $e['id']);
        $k = AktivitasAturan::dariBaris((string) $e['aktivitas_tipe'], $e, $baris);
        if ($e['aktivitas_tipe'] === 'image_selection') {
            foreach ($k['pilihan'] as $i => $p) {
                $k['pilihan'][$i]['gambarUrl'] = $p['gambarId'] !== null ? '/berkas/' . $p['gambarId'] : null;
            }
        }
        return $k;
    }

    // ================================================================== kelola Pretest / Aktivitas / Latihan / Kuis

    public function tambah(array $user, array $data): array
    {
        $id = $this->simpan($user, null, $data);
        return $this->formatLengkap($this->evaluasi->cari($id));
    }

    public function ubah(array $user, int $id, array $data): array
    {
        $this->simpan($user, $id, $data);
        return $this->formatLengkap($this->evaluasi->cari($id));
    }

    /** Hapus lunak. Percobaan & jawaban peserta tidak dihapus (riwayat tetap utuh). TO: hanya Admin, lewat /tryout. */
    public function hapus(array $user, int $id): array
    {
        $e = $this->evaluasiKelola($user, $id);
        if ($e['jenis'] === 'tryout') {
            throw HttpException::notFound('Try Out dikelola lewat /tryout.');
        }
        $this->transaksi(function () use ($id) {
            $this->evaluasi->kunci($id) ?? throw HttpException::notFound('Data tidak ditemukan.');
            $this->evaluasi->hapusLunak($id);
        });
        return ['id' => $id, 'judul' => $e['judul']];
    }

    private function simpan(array $user, ?int $id, array $data): int
    {
        $lama = $id !== null ? $this->evaluasiKelola($user, $id) : null;
        if ($lama && $lama['jenis'] === 'tryout') {
            throw HttpException::notFound('Try Out dikelola lewat /tryout.');
        }
        $jenis = $lama ? $lama['jenis'] : Masukan::teks($data, 'jenis');
        if (!in_array($jenis, self::JENIS, true)) {
            throw HttpException::validasi(['jenis' => 'Pilih jenis (Pretest, Aktivitas Interaktif, Latihan Soal, atau Kuis).']);
        }
        $kuis = $jenis === 'kuis';
        $kelasId = Masukan::bulat($data, 'kelasId');
        $kelas = $kelasId !== null ? $this->kelas->cari($kelasId) : null;
        $errors = [];
        if (!$kelas) {
            $errors['kelasId'] = 'Pilih kelas.';
        } else {
            $this->akses->pastikanKelolaKelas($user, $kelasId);
        }
        $label = $kuis ? 'Judul kuis' : 'Judul';
        $judul = Masukan::teksRapi($data, 'judul');
        if ($judul === '') {
            $errors['judul'] = "{$label} wajib diisi.";
        } elseif (Masukan::panjang($judul) < 3) {
            $errors['judul'] = "{$label} minimal 3 karakter.";
        } elseif (Masukan::panjang($judul) > 100) {
            $errors['judul'] = "{$label} maksimal 100 karakter.";
        } elseif ($kuis && $kelas && $this->evaluasi->judulKuisDipakai($kelasId, $judul, $id)) {
            $errors['judul'] = 'Judul kuis sudah digunakan di kelas ini.';
        }
        $pertemuanId = Masukan::bulat($data, 'pertemuanId');
        $pertemuan = $pertemuanId !== null ? $this->pertemuan->cari($pertemuanId) : null;
        if (!$pertemuan) {
            $errors['pertemuanId'] = 'Pilih pertemuan.';
        } elseif ($kelas && (int) $pertemuan['kelas_id'] !== $kelasId) {
            $errors['pertemuanId'] = 'Pertemuan tidak termasuk kelas yang dipilih.';
        } elseif ($jenis === 'pretest' && $this->evaluasi->pretestAda($pertemuanId, $id)) {
            $errors['pertemuanId'] = 'Pertemuan ini sudah memiliki pretest.';
        } elseif ($jenis === 'aktivitas' && $this->evaluasi->jumlahAktivitas($pertemuanId, $id) >= AktivitasAturan::MAKS_PER_PERTEMUAN) {
            $errors['pertemuanId'] = 'Pertemuan ini sudah memiliki ' . AktivitasAturan::MAKS_PER_PERTEMUAN . ' aktivitas (maksimal).';
        }
        $durasi = 0;
        if ($kuis) {
            $err = self::cekBulat($data, 'durasi', 'Durasi', 5, 180, ' menit');
            $err ? $errors['durasi'] = $err : $durasi = (int) Masukan::bulat($data, 'durasi');
        } elseif ($jenis !== 'aktivitas') {
            // Durasi kosong = 0 (tanpa batas waktu), sama dengan validateEvaluasi
            $sumber = ['durasi' => Masukan::teks($data, 'durasi') === '' && !is_array($data['durasi'] ?? null) ? '0' : ($data['durasi'] ?? '0')];
            $err = self::cekBulat($sumber, 'durasi', 'Durasi', 0, 180, ' menit');
            $err ? $errors['durasi'] = $err : $durasi = (int) Masukan::bulat($sumber, 'durasi');
        }
        $status = Masukan::teks($data, 'status');
        $statusSah = in_array($status, self::STATUS[$jenis], true);
        if (!$statusSah) {
            $errors['status'] = $kuis ? 'Pilih status kuis.' : 'Pilih status.';
        }
        $teksInfo = $kuis ? Masukan::teks($data, 'deskripsi') : Masukan::teks($data, 'instruksi');
        if (Masukan::panjang($teksInfo) > 500) {
            $errors[$kuis ? 'deskripsi' : 'instruksi'] = ($kuis ? 'Deskripsi' : 'Instruksi') . ' maksimal 500 karakter.';
        }

        // Soal: dikirim (array) → dipakai; tidak dikirim → soal tersimpan tetap (form info tidak menghapus soal)
        $kirimSoal = is_array($data['soal'] ?? null);
        $soalBaru = $kirimSoal ? $this->soalMasukan($data['soal']) : null;
        $soalLama = $lama ? array_map(fn ($x) => SoalAturan::dariBaris($x['soal'], $x['opsi']), $this->soal->ambil($this->soal->idEvaluasi($id))) : [];
        $soal = $soalBaru ?? $soalLama;

        $simpan = ['kelasId' => $kelasId, 'pertemuanId' => $pertemuanId, 'judul' => $judul, 'status' => $status, 'durasi' => $durasi,
            'instruksi' => $kuis ? null : ($teksInfo !== '' ? $teksInfo : null), 'deskripsi' => $kuis && $teksInfo !== '' ? $teksInfo : null];
        $konten = null;
        $tipe = null;

        if ($jenis === 'aktivitas') {
            $tipe = Masukan::terisi($data, 'tipe') ? Masukan::teks($data, 'tipe') : ($lama['aktivitas_tipe'] ?? '');
            if (!isset(AktivitasAturan::TIPE[$tipe])) {
                $errors['tipe'] = 'Pilih tipe aktivitas.';
            } else {
                $kontenMentah = array_key_exists('konten', $data) ? $data['konten']
                    : ($lama && $lama['aktivitas_tipe'] === $tipe ? AktivitasAturan::dariBaris($tipe, $lama, $this->aktivitas->baris($id)) : []);
                $konten = AktivitasAturan::normalisasi($tipe, $kontenMentah);
                $soalAkt = $tipe === 'challenge' ? $soal : [];
                $err = AktivitasAturan::validasi($tipe, $konten, $soalAkt);
                if ($err === '' && $tipe === 'image_selection') {
                    $err = $this->periksaGambar($user, $konten, $id);
                }
                if ($err !== '') {
                    $errors['konten'] = $err;
                }
                if ($tipe !== 'challenge') {
                    $soal = [];
                }
            }
            if ($errors) {
                throw HttpException::validasi($errors);
            }
            $simpan += ['tipe' => $tipe, 'pertanyaan' => $tipe === 'image_selection' ? $konten['pertanyaan'] : null,
                'durasiDetik' => $tipe === 'challenge' ? $konten['durasiDetik'] : null];
        } else {
            if ($jenis === 'latihan') {
                $sumber = array_key_exists('target', $data) ? $data : ['target' => $lama['target_soal'] ?? self::LATIHAN_TARGET];
                $err = self::cekBulat($sumber, 'target', 'Jumlah soal', 5, 50, ' soal', (string) self::LATIHAN_TARGET);
                $err ? $errors['target'] = $err : $simpan['target'] = (int) (Masukan::bulat($sumber, 'target') ?? self::LATIHAN_TARGET);
            }
            if ($kuis) {
                $err = self::cekBulat($data, 'jumlahSoal', 'Jumlah soal', 1, self::KUIS_MAKS, ' soal');
                if ($err) {
                    $errors['jumlahSoal'] = $err;
                } elseif ((int) Masukan::bulat($data, 'jumlahSoal') < count($soal)) {
                    $errors['jumlahSoal'] = 'Kuis ini sudah berisi ' . count($soal) . ' soal. Jumlah soal tidak boleh kurang dari itu (hapus soal terlebih dahulu lewat Kelola Soal).';
                } else {
                    $simpan['target'] = (int) Masukan::bulat($data, 'jumlahSoal');
                }
            }
            if ($soal) {
                $err = SoalAturan::validasiDaftar($soal);
                if ($err !== '') {
                    $errors['soal'] = $err;
                }
            }
            if ($jenis === 'pretest' && count($soal) > self::PRETEST_SOAL) {
                $errors['soal'] = 'Pretest harus tepat ' . self::PRETEST_SOAL . ' soal (sekarang ' . count($soal) . '). Hapus ' . (count($soal) - self::PRETEST_SOAL) . ' soal.';
            }
            if ($statusSah && $status === 'Aktif' && !isset($errors['jumlahSoal']) && !isset($errors['target'])) {
                $target = match ($jenis) { 'pretest' => self::PRETEST_SOAL, 'latihan' => $simpan['target'], default => $simpan['target'] ?? 1 };
                if (count($soal) < $target) {
                    $errors['status'] = $kuis
                        ? (count($soal) ? 'Belum siap diterbitkan: baru ' . count($soal) . " dari {$target} soal. Simpan sebagai Draft, lalu lengkapi soal lewat Kelola Soal."
                            : 'Kuis belum memiliki soal. Simpan sebagai Draft, lalu buat soalnya lewat Kelola Soal.')
                        : (count($soal) ? 'Belum siap diterbitkan: baru ' . count($soal) . " dari {$target} soal. Lengkapi lewat Kelola Soal atau simpan sebagai Draft."
                            : 'Belum ada soal. Simpan sebagai Draft, lalu tambahkan soal lewat Kelola Soal sebelum diterbitkan.');
                }
            }
            if ($errors) {
                throw HttpException::validasi($errors);
            }
        }

        $kontenBerubah = $jenis === 'aktivitas' && $tipe !== 'challenge'
            && (!$lama || $lama['aktivitas_tipe'] !== $tipe || AktivitasAturan::dariBaris($tipe, $lama, $this->aktivitas->baris($id)) !== $this->tanpaUrlGambar($konten));
        $ubahSoal = $soalBaru !== null || ($jenis === 'aktivitas' && $lama && $lama['aktivitas_tipe'] === 'challenge' && $tipe !== 'challenge');

        try {
            return $this->transaksi(function () use ($user, $id, $lama, $jenis, $simpan, $pertemuanId, $kontenBerubah, $ubahSoal, $soal, $konten, $tipe, $kelasId) {
                // Kunci pertemuan: batas 1 pretest & 5 aktivitas per pertemuan tetap benar walau disimpan bersamaan
                $this->pertemuan->kunci($pertemuanId) ?? throw HttpException::validasi(['pertemuanId' => 'Pilih pertemuan.']);
                if ($jenis === 'pretest' && $this->evaluasi->pretestAda($pertemuanId, $id)) {
                    throw HttpException::validasi(['pertemuanId' => 'Pertemuan ini sudah memiliki pretest.']);
                }
                if ($jenis === 'aktivitas' && $this->evaluasi->jumlahAktivitas($pertemuanId, $id) >= AktivitasAturan::MAKS_PER_PERTEMUAN) {
                    throw HttpException::validasi(['pertemuanId' => 'Pertemuan ini sudah memiliki ' . AktivitasAturan::MAKS_PER_PERTEMUAN . ' aktivitas (maksimal).']);
                }
                if ($id === null) {
                    // Urutan terbesar + 1 (bukan jumlah + 1): tidak bentrok setelah ada aktivitas yang dihapus
                    $urutan = $jenis === 'aktivitas' ? max([0, ...array_map(fn ($x) => (int) $x['urutan'], $this->evaluasi->aktivitasPertemuan($pertemuanId))]) + 1 : 0;
                    $id = $this->evaluasi->tambah($jenis, $simpan, $urutan, (int) $user['id']);
                } else {
                    $this->evaluasi->kunci($id) ?? throw HttpException::notFound('Data tidak ditemukan.');
                    $this->evaluasi->ubah($id, $simpan);
                    if ($jenis === 'aktivitas' && (int) $lama['pertemuan_id'] !== $pertemuanId) {
                        $lain = array_filter($this->evaluasi->aktivitasPertemuan($pertemuanId), fn ($x) => (int) $x['id'] !== $id);
                        $this->evaluasi->aturUrutan($id, max([0, ...array_map(fn ($x) => (int) $x['urutan'], $lain)]) + 1);
                    }
                }
                if ($ubahSoal) {
                    $this->simpanSoalDaftar($id, $kelasId, $soal, (int) $user['id']);
                }
                if ($kontenBerubah) {
                    $this->aktivitas->kosongkan($id);
                    $this->aktivitas->tulis($id, $tipe, $konten);
                } elseif ($jenis === 'aktivitas' && $tipe === 'challenge' && $lama && $lama['aktivitas_tipe'] !== 'challenge') {
                    $this->aktivitas->kosongkan($id);
                }
                if ($simpan['status'] === 'Aktif' && in_array($jenis, self::KOMPONEN, true)) {
                    $this->evaluasi->tandaiKomponen($pertemuanId, $jenis);
                }
                return $id;
            });
        } catch (PDOException $e) {
            if (DbGalat::kunciDuplikat($e) === 'uq_evaluasi_judul_kuis') {
                throw HttpException::validasi(['judul' => 'Judul kuis sudah digunakan di kelas ini.']);
            }
            throw $e;
        }
    }

    /** Pembanding konten: gambarUrl hanya untuk tampilan. */
    private function tanpaUrlGambar(array $k): array
    {
        if (isset($k['pilihan'])) {
            $k['pilihan'] = array_map(fn ($p) => array_diff_key($p, ['gambarUrl' => 1]), $k['pilihan']);
        }
        return $k;
    }

    /**
     * Gambar unggahan kartu Pilih Gambar: berkas gambar ≤ 200 KB, diunggah pengguna ini ATAU sudah dipakai aktivitas
     * ini, dan tidak dipakai di tempat lain (satu berkas = satu pemilik).
     */
    private function periksaGambar(array $user, array $konten, ?int $evaluasiId): string
    {
        foreach ($konten['pilihan'] as $i => $p) {
            if ($p['gambarId'] === null) {
                continue;
            }
            $b = $this->berkas->cari($p['gambarId']);
            $milik = $b && ((int) $b['diunggah_oleh'] === (int) $user['id']
                || ($evaluasiId !== null && in_array($evaluasiId, $this->aktivitas->evaluasiPemakaiBerkas($p['gambarId']), true)));
            if (!$b || $b['path_simpan'] === null || !str_starts_with((string) $b['mime'], 'image/') || !$milik
                || $this->berkas->dipakaiSelainAktivitas($p['gambarId'], $evaluasiId)) {
                return 'Kartu ' . ($i + 1) . ': gambar tidak ditemukan. Unggah ulang gambar.';
            }
            if ((int) $b['ukuran'] > self::BATAS_GAMBAR_AKTIVITAS) {
                return 'Kartu ' . ($i + 1) . ': gambar kartu maksimal 200 KB.';
            }
        }
        return '';
    }

    /** PUT /evaluasi/{id}/urutan { arah: -1 | 1 } — geser urutan aktivitas dalam pertemuannya. */
    public function geserUrutan(array $user, int $id, array $data): array
    {
        $e = $this->evaluasiKelola($user, $id);
        $arah = Masukan::bulat($data, 'arah');
        if ($e['jenis'] !== 'aktivitas' || $e['pertemuan_id'] === null) {
            throw HttpException::validasi(['arah' => 'Urutan hanya berlaku untuk aktivitas di dalam pertemuan.']);
        }
        if (!in_array($arah, [-1, 1], true)) {
            throw HttpException::validasi(['arah' => 'Arah harus -1 (naik) atau 1 (turun).']);
        }
        return $this->transaksi(function () use ($e, $id, $arah) {
            $this->pertemuan->kunci((int) $e['pertemuan_id']);
            $list = $this->evaluasi->aktivitasPertemuan((int) $e['pertemuan_id']);
            $posisi = array_search($id, array_map(fn ($x) => (int) $x['id'], $list), true);
            $tujuan = $posisi + $arah;
            if ($posisi === false || $tujuan < 0 || $tujuan >= count($list)) {
                throw HttpException::konflik('Urutan aktivitas tidak dapat diubah.');
            }
            [$list[$posisi], $list[$tujuan]] = [$list[$tujuan], $list[$posisi]];
            foreach ($list as $n => $x) {
                $this->evaluasi->aturUrutan((int) $x['id'], $n + 1);
            }
            return ['urutan' => array_map(fn ($x, $n) => ['id' => (int) $x['id'], 'urutan' => $n + 1], $list, array_keys($list))];
        });
    }

    // ================================================================== Kelola Soal

    /** Aturan Kelola Soal satu item (getItemKelolaSoal). */
    private function aturanSoal(array $e, int $jumlah): array
    {
        $target = match ($e['jenis']) {
            'pretest' => self::PRETEST_SOAL,
            'latihan' => (int) ($e['target_soal'] ?? self::LATIHAN_TARGET) ?: self::LATIHAN_TARGET,
            'kuis'    => max(1, (int) $e['target_soal']),
            default   => self::TO_MIN,
        };
        return [
            'label'     => $e['jenis'] === 'tryout' ? 'TO ' . $e['to_jenis'] : self::LABEL[$e['jenis']],
            'terbit'    => in_array($e['jenis'], ['pretest', 'latihan'], true) ? $e['status'] === 'Aktif' : $e['status'] !== 'Draft',
            'minTerbit' => $target,
            'target'    => $target,
            'maks'      => match ($e['jenis']) { 'pretest' => self::PRETEST_SOAL, 'kuis' => $target, 'latihan' => 100, default => self::TO_MAKS },
            'jumlah'    => $jumlah,
        ];
    }

    /** GET /evaluasi/{id}/soal — Admin & pengampu (termasuk soal TO). */
    public function soal(array $user, int $id): array
    {
        $e = $this->evaluasiKelola($user, $id, true);
        if ($e['jenis'] === 'aktivitas') {
            throw HttpException::validasi(['jenis' => 'Aktivitas Interaktif tidak memakai Kelola Soal. Ubah soal tantangan lewat form aktivitas.']);
        }
        $lengkap = $this->formatLengkap($e);
        return ['item' => array_diff_key($lengkap, ['soal' => 1]), 'soal' => $lengkap['soal'], 'aturan' => $this->aturanSoal($e, count($lengkap['soal']))];
    }

    /** PUT /evaluasi/{id}/soal { soal: [...] } — simpan seluruh daftar soal (simpanSoalItem). */
    public function simpanSoal(array $user, int $id, array $data): array
    {
        $e = $this->evaluasiKelola($user, $id, true);
        if ($e['jenis'] === 'aktivitas') {
            throw HttpException::validasi(['jenis' => 'Aktivitas Interaktif tidak memakai Kelola Soal. Ubah soal tantangan lewat form aktivitas.']);
        }
        if (!is_array($data['soal'] ?? null) || (!array_is_list($data['soal']))) {
            throw HttpException::validasi(['soal' => 'Kirim daftar soal (boleh kosong).']);
        }
        $list = $this->soalMasukan($data['soal']);
        $a = $this->aturanSoal($e, count($list));
        if (count($list) > $a['maks']) {
            throw HttpException::validasi(['soal' => "Maksimal {$a['maks']} soal."]);
        }
        if ($a['terbit'] && count($list) < $a['minTerbit']) {
            $status = $e['status'];
            throw HttpException::validasi(['soal' => match (true) {
                $e['jenis'] === 'pretest' => "Pretest berstatus {$status} harus tepat " . self::PRETEST_SOAL . ' soal. Ubah status ke Draft terlebih dahulu bila ingin mengganti soal.',
                $a['minTerbit'] > 1 => "{$a['label']} berstatus {$status} harus memiliki minimal {$a['minTerbit']} soal. Ubah status ke Draft terlebih dahulu bila ingin mengurangi soal.",
                default => "{$a['label']} berstatus {$status} harus memiliki minimal 1 soal. Ubah status ke Draft terlebih dahulu bila ingin menghapus semua soal.",
            }]);
        }
        if ($list) {
            $err = SoalAturan::validasiDaftar($list);
            if ($err !== '') {
                throw HttpException::validasi(['soal' => $err]);
            }
        }
        $this->transaksi(function () use ($e, $id, $list, $user) {
            $kunci = $this->evaluasi->kunci($id) ?? throw HttpException::notFound('Data tidak ditemukan.');
            if ($kunci['status'] !== $e['status']) {
                throw HttpException::konflik('Status item baru saja diubah pengguna lain. Muat ulang halaman lalu coba lagi.');
            }
            $this->simpanSoalDaftar($id, (int) $e['kelas_id'], $list, (int) $user['id']);
            if ($e['status'] === 'Aktif' && in_array($e['jenis'], self::KOMPONEN, true) && $e['pertemuan_id'] !== null) {
                $this->evaluasi->tandaiKomponen((int) $e['pertemuan_id'], $e['jenis']);
            }
        });
        return $this->soal($user, $id);
    }

    /** Daftar soal masukan → soal ternormalisasi (+ 'id' bila dikirim). */
    private function soalMasukan(array $mentah): array
    {
        $hasil = [];
        foreach (array_values($mentah) as $s) {
            $s = is_array($s) ? $s : [];
            $n = SoalAturan::normalisasi($s);
            $n['id'] = Masukan::bulat($s, 'id');
            $hasil[] = $n;
        }
        return $hasil;
    }

    /**
     * Simpan susunan soal sebuah evaluasi (di dalam transaksi). Soal yang tidak berubah dipakai ulang; soal yang
     * berubah diubah di tempat HANYA bila belum pernah dijawab, milik kelas, dan tidak dipakai item lain —
     * selain itu dibuat versi baru (induk_id → soal lama). Soal lama yang tidak terpakai dibereskan.
     */
    private function simpanSoalDaftar(int $evaluasiId, int $kelasId, array $list, int $pembuat): void
    {
        $lamaIds = $this->soal->idEvaluasi($evaluasiId);
        $lama = [];
        foreach ($this->soal->ambil($lamaIds) as $x) {
            $lama[(int) $x['soal']['id']] = $x;
        }
        $baru = [];
        foreach ($list as $s) {
            $sid = $s['id'] ?? null;
            unset($s['id']);
            if ($sid !== null && isset($lama[$sid]) && !in_array($sid, $baru, true)) {
                $row = $lama[$sid]['soal'];
                $sama = SoalAturan::hash(array_diff_key(SoalAturan::dariBaris($row, $lama[$sid]['opsi']), ['id' => 1, 'ref' => 1])) === SoalAturan::hash($s);
                if ($sama) {
                    $baru[] = $sid;
                    continue;
                }
                if ($row['kelas_id'] === null || $this->soal->sudahDijawab($sid) || $this->soal->dipakaiEvaluasiLain($sid, $evaluasiId)) {
                    $baru[] = $this->soal->tambah($s, $kelasId, $sid, $row['ref_bank'], $pembuat);
                } else {
                    $this->soal->ubah($sid, $s);
                    $baru[] = $sid;
                }
                continue;
            }
            $baru[] = $this->soal->tambah($s, $kelasId, null, null, $pembuat);
        }
        $this->soal->pasang($evaluasiId, $baru);
        $this->soal->bereskanYatim(array_values(array_diff($lamaIds, $baru)));
    }

    // ================================================================== Try Out (jadwal: Admin; Pengajar lihat)

    public function detailTO(array $user, int $id): array
    {
        $e = $this->evaluasiLihat($user, $id);
        if ($e['jenis'] !== 'tryout') {
            throw $user['role'] === 'admin' ? HttpException::notFound('Data TO tidak ditemukan.') : HttpException::forbidden('Anda tidak memiliki akses ke TO ini.');
        }
        return $this->formatLengkap($e);
    }

    public function tambahTO(array $user, array $data): array
    {
        $id = $this->simpanTO($user, null, $data);
        return $this->formatLengkap($this->evaluasi->cari($id));
    }

    public function ubahTO(array $user, int $id, array $data): array
    {
        $this->simpanTO($user, $id, $data);
        return $this->formatLengkap($this->evaluasi->cari($id));
    }

    /** Hapus TO: evaluasi dihapus lunak, subtipe tryout dilepas agar kelas dapat membuat TO jenis itu lagi. */
    public function hapusTO(array $user, int $id): array
    {
        $e = $this->evaluasi->cari($id);
        if (!$e || $e['jenis'] !== 'tryout') {
            throw HttpException::notFound('Data TO tidak ditemukan. Mungkin sudah dihapus.');
        }
        $this->transaksi(function () use ($id, $e) {
            $this->evaluasi->kunci($id) ?? throw HttpException::notFound('Data TO tidak ditemukan. Mungkin sudah dihapus.');
            $this->evaluasi->lepasTryout($id);
            $this->evaluasi->hapusLunak($id, "Try Out {$e['to_jenis']} ({$e['to_tanggal']} {$e['to_waktu']}) — dihapus");
        });
        return ['id' => $id, 'judul' => $e['judul']];
    }

    /** Cakupan TO di kelas: pertemuan nomor dari–sampai; terakhir = tanggal paling akhir (getCakupanTO). */
    private function cakupanTO(int $kelasId, string $jenisTO): ?array
    {
        $c = self::JENIS_TO[$jenisTO];
        $terakhir = null;
        foreach ($this->pertemuan->daftarKelas($kelasId) as $p) {
            if ((int) $p['nomor'] < $c['dari'] || (int) $p['nomor'] > $c['sampai'] || !PertemuanService::tanggalValid((string) $p['tanggal'])) {
                continue;
            }
            if (!$terakhir || $p['tanggal'] > $terakhir['tanggal'] || ($p['tanggal'] === $terakhir['tanggal'] && (int) $p['nomor'] > (int) $terakhir['nomor'])) {
                $terakhir = $p;
            }
        }
        return $terakhir;
    }

    /** Soal TO masih bawaan bank (belum pernah disusun lewat Kelola Soal)? */
    private function toTersusun(array $e): bool
    {
        $bawaan = $this->soal->bankTO((int) $e['mata_pelajaran_id'], (int) $e['dari_pertemuan'], (int) $e['sampai_pertemuan'], (int) $e['target_soal']);
        return $this->soal->idEvaluasi((int) $e['id']) !== $bawaan;
    }

    private function simpanTO(array $user, ?int $id, array $data): int
    {
        $lama = null;
        if ($id !== null) {
            $lama = $this->evaluasi->cari($id);
            if (!$lama || $lama['jenis'] !== 'tryout') {
                throw HttpException::notFound('Data TO tidak ditemukan. Mungkin sudah dihapus.');
            }
        }
        $jenisTO = $lama ? (string) $lama['to_jenis'] : Masukan::teks($data, 'jenis');   // jenis TO tidak berubah saat edit
        if (!isset(self::JENIS_TO[$jenisTO])) {
            throw HttpException::validasi(['jenis' => 'Jenis TO tidak dikenal.']);
        }
        $errors = [];
        $judul = Masukan::teksRapi($data, 'judul');
        if ($judul === '') {
            $errors['judul'] = 'Judul TO wajib diisi.';
        } elseif (Masukan::panjang($judul) < 3) {
            $errors['judul'] = 'Judul TO minimal 3 karakter.';
        } elseif (Masukan::panjang($judul) > 100) {
            $errors['judul'] = 'Judul TO maksimal 100 karakter.';
        }
        $kelasId = Masukan::bulat($data, 'kelasId');
        $kelas = $kelasId !== null ? $this->kelas->cari($kelasId) : null;
        if (!$kelas) {
            $errors['kelasId'] = 'Pilih kelas.';
        } elseif (($ada = $this->evaluasi->toKelas($kelasId, $jenisTO)) && (int) $ada['id'] !== $id) {
            $errors['kelasId'] = "Kelas {$kelas['nama']} sudah memiliki TO {$jenisTO} (\"{$ada['judul']}\").";
        }
        $tanggal = Masukan::teks($data, 'tanggal');
        if ($tanggal === '') {
            $errors['tanggal'] = 'Tanggal TO wajib diisi.';
        } elseif (!PertemuanService::tanggalValid($tanggal)) {
            $errors['tanggal'] = 'Tanggal tidak valid.';
        } elseif ($kelas && ($terakhir = $this->cakupanTO($kelasId, $jenisTO)) && $tanggal < $terakhir['tanggal']) {
            $errors['tanggal'] = "TO {$jenisTO} tidak boleh sebelum Pertemuan {$terakhir['nomor']} (" . PertemuanService::formatTanggal($terakhir['tanggal']) . ').';
        }
        $waktu = Masukan::teks($data, 'waktu');
        if ($waktu === '') {
            $errors['waktu'] = 'Waktu mulai wajib diisi.';
        } elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $waktu)) {
            $errors['waktu'] = 'Waktu mulai tidak valid (format JJ:MM).';
        }
        $err = self::cekBulat($data, 'durasi', 'Durasi', 30, 240, ' menit');
        if ($err) {
            $errors['durasi'] = $err;
        }
        $status = Masukan::teks($data, 'status');
        $tersusun = $lama !== null && $this->toTersusun($lama);
        $jumlahSoal = $tersusun ? count($this->soal->idEvaluasi($id)) : Masukan::bulat($data, 'jumlahSoal');
        if ($tersusun) {
            if ($status !== 'Draft' && ($jumlahSoal < self::TO_MIN || $jumlahSoal > self::TO_MAKS)) {
                $errors['status'] = "TO {$jenisTO} baru dapat dijadwalkan bila memiliki " . self::TO_MIN . '–' . self::TO_MAKS
                    . " soal (sekarang {$jumlahSoal}). Lengkapi lewat Kelola Soal atau simpan sebagai Draft.";
            }
        } else {
            $err = self::cekBulat($data, 'jumlahSoal', 'Jumlah soal', self::TO_MIN, self::TO_MAKS, ' soal');
            if ($err) {
                $errors['jumlahSoal'] = $err;
            }
        }
        if (!in_array($status, self::STATUS['tryout'], true)) {
            $errors['status'] = 'Pilih status TO.';
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }
        $c = self::JENIS_TO[$jenisTO];
        $simpan = ['kelasId' => $kelasId, 'pertemuanId' => null, 'judul' => $judul, 'status' => $status,
            'durasi' => (int) Masukan::bulat($data, 'durasi'), 'target' => (int) $jumlahSoal];
        $to = ['jenis' => $jenisTO, 'tanggal' => $tanggal, 'waktu' => $waktu . ':00', 'dari' => $c['dari'], 'sampai' => $c['sampai']];
        try {
            return $this->transaksi(function () use ($user, $id, $lama, $simpan, $to, $tersusun, $kelas) {
                if ($id === null) {
                    $id = $this->evaluasi->tambah('tryout', $simpan, 0, (int) $user['id']);
                    $this->evaluasi->tambahTryout($id, $simpan['kelasId'], $to);
                } else {
                    $this->evaluasi->kunci($id) ?? throw HttpException::notFound('Data TO tidak ditemukan. Mungkin sudah dihapus.');
                    $this->evaluasi->ubah($id, $simpan);
                    $this->evaluasi->ubahTryout($id, $to);
                }
                // Soal bawaan bank (belum disusun) mengikuti jumlah soal & kelas terbaru (getSoalTO)
                if (!$tersusun) {
                    $this->soal->pasang($id, $this->soal->bankTO((int) $kelas['mata_pelajaran_id'], $to['dari'], $to['sampai'], $simpan['target']));
                }
                return $id;
            });
        } catch (PDOException $e) {
            if (DbGalat::kunciDuplikat($e) === 'uq_tryout_kelas_jenis') {
                throw HttpException::validasi(['kelasId' => "Kelas {$kelas['nama']} sudah memiliki TO {$to['jenis']}."]);
            }
            throw $e;
        }
    }

    // ================================================================== akses

    /**
     * Evaluasi yang boleh DILIHAT staf: Admin semua (404 bila tidak ada); Pengajar kelas yang diampu (403).
     */
    public function evaluasiLihat(array $user, int $id): array
    {
        $e = $this->evaluasi->cari($id);
        if (!$e) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Data tidak ditemukan. Mungkin sudah dihapus.') : HttpException::forbidden('Anda tidak memiliki akses ke data ini.');
        }
        $this->akses->pastikanKelolaKelas($user, (int) $e['kelas_id']);
        return $e;
    }

    /** Staf boleh melihat evaluasi ini (tanpa melempar galat) — dipakai akses gambar kartu aktivitas. */
    public function bolehLihat(array $user, int $id): bool
    {
        try {
            $this->evaluasiLihat($user, $id);
            return true;
        } catch (HttpException) {
            return false;
        }
    }

    /**
     * Evaluasi yang boleh DIKELOLA: Admin; pengampu kelasnya. Jadwal TO hanya Admin (bolehKelolaTO), tetapi soal TO
     * boleh dikelola pengampu ($soalTO = true, sama dengan getItemKelolaSoal).
     */
    public function evaluasiKelola(array $user, int $id, bool $soalTO = false): array
    {
        $e = $this->evaluasiLihat($user, $id);
        if ($e['jenis'] === 'tryout' && !$soalTO && $user['role'] !== 'admin') {
            throw HttpException::forbidden('Jadwal Try Out dikelola oleh Admin. Pengajar hanya dapat melihat jadwal TO.');
        }
        return $e;
    }

    // ================================================================== format & bantu

    /** cekBilanganBulat(): pesan error atau ''. $bawaan dipakai bila isian tidak dikirim. */
    public static function cekBulat(array $data, string $kunci, string $label, int $min, int $maks, string $satuan = '', ?string $bawaan = null): string
    {
        $v = $data[$kunci] ?? $bawaan;
        $teks = is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : '';
        if ($teks === '') {
            return "{$label} wajib diisi.";
        }
        $angka = Masukan::bulat([$kunci => $teks], $kunci);
        if ($angka === null) {
            return "{$label} harus berupa bilangan bulat.";
        }
        return $angka < $min || $angka > $maks ? "{$label} harus antara {$min}–{$maks}{$satuan}." : '';
    }

    private static function id(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    /**
     * Bentuk JSON = objek frontend: evaluasi {jenis: pretest|aktivitas|latihan, instruksi, durasi, soal, tipe, konten,
     * urutan, target}, kuis {deskripsi, jumlahSoal, durasi, soal}, TO {jenis: PTS|PAS, tanggal, waktu, durasi,
     * jumlahSoal, soal}. jenisEvaluasi = pretest|aktivitas|latihan|kuis|tryout.
     */
    public function format(array $e, ?array $soal, ?array $konten, array $tambahan = []): array
    {
        $jenis = $e['jenis'];
        $hasil = ['id' => (int) $e['id'], 'jenisEvaluasi' => $jenis, 'jenis' => $jenis === 'tryout' ? $e['to_jenis'] : $jenis,
            'kelasId' => (int) $e['kelas_id'], 'pertemuanId' => self::id($e['pertemuan_id']), 'judul' => $e['judul'], 'status' => $e['status'],
            'durasi' => (int) $e['durasi_menit']];
        if (in_array($jenis, ['pretest', 'aktivitas', 'latihan'], true)) {
            $hasil['instruksi'] = (string) ($e['instruksi'] ?? '');
        }
        if ($jenis === 'aktivitas') {
            $hasil['durasi'] = 0;
            $hasil['tipe'] = $e['aktivitas_tipe'];
            $hasil['urutan'] = (int) $e['urutan'];
        }
        if ($jenis === 'latihan') {
            $hasil['target'] = (int) ($e['target_soal'] ?? self::LATIHAN_TARGET);
        }
        if ($jenis === 'kuis') {
            $hasil['deskripsi'] = (string) ($e['deskripsi'] ?? '');
            $hasil['jumlahSoal'] = (int) $e['target_soal'];
        }
        if ($jenis === 'tryout') {
            $hasil += ['tanggal' => $e['to_tanggal'], 'waktu' => substr((string) $e['to_waktu'], 0, 5), 'jumlahSoal' => (int) $e['target_soal'],
                'cakupan' => ['dari' => (int) $e['dari_pertemuan'], 'sampai' => (int) $e['sampai_pertemuan']],
                'namaTO' => self::JENIS_TO[$e['to_jenis']]['nama'] ?? ''];
        }
        if ($konten !== null) {
            $hasil['konten'] = $konten;
        }
        if ($soal !== null) {
            $hasil['soal'] = $soal;
            if ($jenis === 'tryout') {
                $hasil['jumlahSoal'] = count($soal);
            }
        }
        return $hasil + $tambahan;
    }
}
