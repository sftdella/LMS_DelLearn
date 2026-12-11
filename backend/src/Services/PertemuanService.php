<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PertemuanRepository;
use PDO;
use PDOException;

/**
 * Pertemuan + akses berbasis jadwal. Aturan & pesan mengikuti validatePertemuan(), jadwalPertemuan(),
 * statusPertemuan(), aturAksesPertemuan() dan deletePertemuan() di assets/js/script.js.
 * Status efektif dihitung dengan TANGGAL SERVER (zona waktu aplikasi, Asia/Jakarta), bukan tanggal perangkat.
 */
final class PertemuanService
{
    use Transaksi;

    public const STATUS = ['Belum Dimulai', 'Berjalan', 'Selesai'];
    public const MODE = ['otomatis', 'manual'];
    public const KOMPONEN = ['pretest', 'modul', 'aktivitas', 'latihan', 'kuis'];
    public const DURASI_HARI = 7;

    public function __construct(
        private readonly PDO $db,
        private readonly PertemuanRepository $pertemuan,
        private readonly KelasRepository $kelas,
        private readonly AksesService $akses
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    /** GET /kelas/{id}/pertemuan — semua yang boleh mengakses kelas (Admin, pengampu, peserta aktif). */
    public function daftar(array $user, int $kelasId): array
    {
        $this->akses->pastikanKelas($user, $kelasId);
        $list = $this->pertemuan->daftarKelas($kelasId);
        return array_map(fn ($p) => $this->format($p, $list), $list);
    }

    public function detail(array $user, int $id): array
    {
        $p = $this->cariBoleh($user, $id);
        $this->akses->pastikanKelas($user, (int) $p['kelas_id']);
        return $this->format($p, $this->pertemuan->daftarKelas((int) $p['kelas_id']));
    }

    /** POST /kelas/{id}/pertemuan — Admin atau pengampu kelas. */
    public function tambah(array $user, int $kelasId, array $data): array
    {
        $this->akses->pastikanKelolaKelas($user, $kelasId);
        $id = $this->simpan($kelasId, null, null, $data);
        return $this->detail($user, $id);
    }

    public function ubah(array $user, int $id, array $data): array
    {
        $p = $this->cariBoleh($user, $id);
        $this->akses->pastikanKelolaKelas($user, (int) $p['kelas_id']);
        $this->simpan((int) $p['kelas_id'], $id, $p['mode_akses'], $data);
        return $this->detail($user, $id);
    }

    /** PUT /pertemuan/{id}/akses — { modeAkses: otomatis|manual, status } (status wajib untuk manual). Tanggal tidak diubah. */
    public function aturAkses(array $user, int $id, array $data): array
    {
        $p = $this->cariBoleh($user, $id);
        $this->akses->pastikanKelolaKelas($user, (int) $p['kelas_id']);
        $mode = Masukan::teks($data, 'modeAkses');
        $status = Masukan::teks($data, 'status');
        if (!in_array($mode, self::MODE, true) || ($mode === 'manual' && !in_array($status, self::STATUS, true))) {
            throw HttpException::validasi(
                array_filter(['modeAkses' => in_array($mode, self::MODE, true) ? null : 'Pilih mode akses.',
                    'status' => $mode === 'manual' && !in_array($status, self::STATUS, true) ? 'Pilih status pertemuan.' : null]),
                'Pilih mode akses dan status yang valid.'
            );
        }
        $this->pertemuan->aturAkses($id, $mode, $mode === 'manual' ? $status : null);
        return $this->detail($user, $id);
    }

    /** Hapus lunak; konten (modul/evaluasi/tugas) dilepas dari pertemuan, tidak dihapus. */
    public function hapus(array $user, int $id): array
    {
        $p = $this->cariBoleh($user, $id);
        $this->akses->pastikanKelolaKelas($user, (int) $p['kelas_id']);
        return $this->transaksi(function () use ($id) {
            $this->pertemuan->kunci($id) ?? throw HttpException::notFound('Pertemuan tidak ditemukan.');
            $dilepas = $this->pertemuan->lepasKonten($id);
            $this->pertemuan->hapusLunak($id);
            return ['id' => $id, 'kontenDilepas' => $dilepas];
        });
    }

    /** Pertemuan yang ada; bila tidak ada: Admin 404, lainnya 403 (keberadaan tidak dibocorkan). */
    private function cariBoleh(array $user, int $id): array
    {
        $p = $this->pertemuan->cari($id);
        if (!$p) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Pertemuan tidak ditemukan.')
                : HttpException::forbidden('Anda tidak memiliki akses ke pertemuan ini.');
        }
        return $p;
    }

    private function simpan(int $kelasId, ?int $id, ?string $modeLama, array $data): int
    {
        $nomorTerisi = Masukan::terisi($data, 'nomor');
        $nomor = Masukan::bulat($data, 'nomor');
        $judul = Masukan::teksRapi($data, 'judul');
        $tanggal = Masukan::teks($data, 'tanggal');
        $adaMode = array_key_exists('modeAkses', $data);
        $mode = $adaMode ? Masukan::teks($data, 'modeAkses') : ($modeLama ?? 'otomatis');
        $status = Masukan::teks($data, 'status');
        $komponenMasuk = is_array($data['komponen'] ?? null) ? $data['komponen'] : [];
        // Disimpan sesuai urutan baku; kunci yang tidak dikenal diabaikan (sama dengan normalisasiPertemuan)
        $komponen = array_values(array_filter(self::KOMPONEN, fn ($k) => in_array($k, $komponenMasuk, true)));
        $kelas = $this->kelas->cari($kelasId);

        $errors = [];
        if (!$nomorTerisi) {
            $errors['nomor'] = 'Nomor pertemuan wajib diisi.';
        } elseif ($nomor === null || $nomor < 1 || $nomor > 30) {
            $errors['nomor'] = 'Nomor pertemuan harus bilangan bulat 1–30.';
        } elseif ($this->pertemuan->nomorDipakai($kelasId, $nomor, $id)) {
            $errors['nomor'] = "Pertemuan {$nomor} sudah ada di kelas {$kelas['nama']}.";
        }
        if ($judul === '') {
            $errors['judul'] = 'Topik pertemuan wajib diisi.';
        } elseif (Masukan::panjang($judul) < 3) {
            $errors['judul'] = 'Topik pertemuan minimal 3 karakter.';
        } elseif (Masukan::panjang($judul) > 80) {
            $errors['judul'] = 'Topik pertemuan maksimal 80 karakter.';
        }
        if ($tanggal === '') {
            $errors['tanggal'] = 'Tanggal pertemuan wajib diisi.';
        } elseif (!self::tanggalValid($tanggal)) {
            $errors['tanggal'] = 'Tanggal tidak valid.';
        }
        if (!in_array($mode, self::MODE, true)) {
            $errors['modeAkses'] = 'Pilih mode akses.';
        }
        if (!in_array($status, self::STATUS, true)) {
            $errors['status'] = 'Pilih status pertemuan.';
        } elseif ($mode !== 'otomatis' && $status === 'Selesai' && count($komponen) < count(self::KOMPONEN)) {
            $errors['komponen'] = 'Pertemuan berstatus Selesai harus memiliki kelima komponen (Pretest sampai Kuis).';
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }

        $simpan = ['nomor' => $nomor, 'judul' => $judul, 'tanggal' => $tanggal, 'status' => $status, 'modeAkses' => $mode, 'komponen' => $komponen];
        try {
            return $this->transaksi(function () use ($kelasId, $id, $simpan) {
                if ($id === null) {
                    return $this->pertemuan->tambah($kelasId, $simpan);
                }
                $this->pertemuan->kunci($id) ?? throw HttpException::notFound('Pertemuan tidak ditemukan.');
                $this->pertemuan->ubah($id, $simpan);
                return $id;
            });
        } catch (PDOException $e) {
            // Dua pengguna menyimpan nomor yang sama bersamaan: UNIQUE (kelas, nomor) yang memutuskan
            if (DbGalat::kunciDuplikat($e) === 'uq_pertemuan_nomor') {
                throw HttpException::validasi(['nomor' => "Pertemuan {$nomor} sudah ada di kelas {$kelas['nama']}."]);
            }
            throw $e;
        }
    }

    /** "2026-09-05" → "5 September 2026" (sama dengan formatTanggal() frontend). */
    public static function formatTanggal(string $t): string
    {
        $bulan = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        return self::tanggalValid($t) ? (int) substr($t, 8, 2) . ' ' . $bulan[(int) substr($t, 5, 2) - 1] . ' ' . substr($t, 0, 4) : $t;
    }

    /**
     * Akses PESERTA ke isi sebuah pertemuan (sama dengan aksesPertemuan() + terapkanJadwal() frontend):
     *   Belum Dimulai → tertutup; Berjalan → boleh dibaca & dicatat; Selesai → boleh dibaca (read-only), tidak dicatat.
     * Konten tanpa pertemuan (dilepas) → selalu boleh.
     *
     * @param list<array> $list pertemuan satu kelas
     * @return array{status: string, bolehBaca: bool, bolehCatat: bool, alasan: string}
     */
    public static function aksesPeserta(?int $pertemuanId, array $list): array
    {
        $p = null;
        foreach ($list as $x) {
            if ((int) $x['id'] === $pertemuanId) {
                $p = $x;
            }
        }
        if ($pertemuanId === null || $p === null) {
            return ['status' => 'Berjalan', 'bolehBaca' => true, 'bolehCatat' => true, 'alasan' => ''];
        }
        $status = self::statusEfektif($p, $list);
        $j = self::jadwal($p, $list);
        $manual = $p['mode_akses'] === 'manual';
        $alasan = match ($status) {
            'Berjalan'      => '',
            'Belum Dimulai' => "Pertemuan {$p['nomor']} belum dimulai" . ($j && !$manual ? ' — dibuka ' . self::formatTanggal($j['mulai']) : '') . '.',
            default         => "Pertemuan {$p['nomor']} sudah selesai" . ($j && !$manual ? ' (' . self::formatTanggal($j['selesai']) . ')' : '')
                . '. Materi tetap dapat dibaca; progres belajar tidak lagi dicatat.',
        };
        return ['status' => $status, 'bolehBaca' => $status !== 'Belum Dimulai', 'bolehCatat' => $status === 'Berjalan', 'alasan' => $alasan];
    }

    /** "YYYY-MM-DD" dan tanggalnya benar-benar ada (sama dengan tanggalValid() frontend). */
    public static function tanggalValid(string $t): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function tambahHari(string $tanggal, int $hari): string
    {
        return (new \DateTimeImmutable($tanggal))->modify(($hari >= 0 ? '+' : '') . $hari . ' day')->format('Y-m-d');
    }

    /**
     * Jadwal: mulai = tanggal; selesai = 1 hari sebelum pertemuan berikutnya di kelas yang sama, maksimal 7 hari.
     *
     * @param list<array> $list pertemuan satu kelas
     * @return array{mulai: string, selesai: string}|null
     */
    public static function jadwal(array $p, array $list): ?array
    {
        if (!self::tanggalValid((string) $p['tanggal'])) {
            return null;
        }
        $berikut = null;
        foreach ($list as $x) {
            if ((int) $x['id'] !== (int) $p['id'] && $x['tanggal'] > $p['tanggal'] && ($berikut === null || $x['tanggal'] < $berikut)) {
                $berikut = $x['tanggal'];
            }
        }
        $maks = self::tambahHari($p['tanggal'], self::DURASI_HARI - 1);
        $sebelumBerikut = $berikut !== null ? self::tambahHari($berikut, -1) : $maks;
        return ['mulai' => $p['tanggal'], 'selesai' => $sebelumBerikut < $maks ? $sebelumBerikut : $maks];
    }

    /** Status efektif: manual → status tersimpan; otomatis → dari tanggal hari ini (server). */
    public static function statusEfektif(array $p, array $list, ?string $hari = null): string
    {
        if ($p['mode_akses'] === 'manual' && in_array($p['status'], self::STATUS, true)) {
            return $p['status'];
        }
        $j = self::jadwal($p, $list);
        if (!$j) {
            return in_array($p['status'], self::STATUS, true) ? $p['status'] : 'Belum Dimulai';
        }
        $hari ??= date('Y-m-d');
        return $hari < $j['mulai'] ? 'Belum Dimulai' : ($hari <= $j['selesai'] ? 'Berjalan' : 'Selesai');
    }

    /** Bentuk JSON = objek pertemuan frontend + statusEfektif & jadwal yang dihitung server. */
    private function format(array $p, array $list): array
    {
        $komponen = $p['komponen_siap'] === '' || $p['komponen_siap'] === null ? [] : explode(',', $p['komponen_siap']);
        return [
            'id'            => (int) $p['id'],
            'kelasId'       => (int) $p['kelas_id'],
            'nomor'         => (int) $p['nomor'],
            'judul'         => $p['judul'],
            'tanggal'       => $p['tanggal'],
            'status'        => $p['status'],
            'modeAkses'     => $p['mode_akses'],
            'komponen'      => array_values(array_filter(self::KOMPONEN, fn ($k) => in_array($k, $komponen, true))),
            'statusEfektif' => self::statusEfektif($p, $list),
            'jadwal'        => self::jadwal($p, $list),
        ];
    }
}
