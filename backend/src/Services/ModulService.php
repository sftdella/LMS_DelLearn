<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Core\Request;
use DelLearn\Repositories\AksesRepository;
use DelLearn\Repositories\BerkasRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\ModulRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Repositories\ProgresModulRepository;
use PDO;
use PDOException;

/**
 * Modul pembelajaran + progres modul. Aturan & pesan mengikuti validateModul(), normalisasiModul(),
 * getKontenPertemuanPeserta()/terapkanJadwal(), setProgresModul() dan getPemantauan('modul') di assets/js/script.js.
 *
 * Peserta: hanya modul AKTIF di kelas aktifnya; pertemuan Belum Dimulai → tertutup; Selesai → baca saja.
 * Kunci alur berurutan (Milestone 5): saat pertemuan Berjalan, modul baru terbuka setelah Pretest pertemuannya
 * selesai (AlurService) — detail, file & pencatatan progres ditolak 403 dengan alasan frontend; di daftar isinya disembunyikan.
 */
final class ModulService
{
    use Transaksi;

    public const FORMAT = ['Tulis Materi', 'Upload PDF'];
    public const STATUS = ['Aktif', 'Draft'];
    public const STATUS_PROGRES = ['Sedang dipelajari', 'Selesai'];
    public const BATAS_ISI = 200000;

    public function __construct(
        private readonly PDO $db,
        private readonly ModulRepository $modul,
        private readonly ProgresModulRepository $progres,
        private readonly BerkasRepository $berkas,
        private readonly KelasRepository $kelas,
        private readonly PertemuanRepository $pertemuan,
        private readonly PesertaRepository $peserta,
        private readonly AksesRepository $aksesRepo,
        private readonly AksesService $akses,
        /** @var (\Closure(int $pesertaId, int $modulId, int $pertemuanId): string)|null alasan kunci alur ('' = terbuka) */
        private readonly ?\Closure $kunciAlur = null
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    // ------------------------------------------------------------------ baca

    /** GET /modul[?kelasId=&pertemuanId=] — Admin semua; Pengajar kelas yang diampu; Peserta modul Aktif kelasnya. */
    public function daftar(array $user, Request $r): array
    {
        $filter = [];
        foreach (['kelasId' => 'kelas', 'pertemuanId' => 'pertemuan'] as $q => $f) {
            $v = $r->query($q);
            if ($v !== null && $v !== '') {
                if (!preg_match('/^\d{1,10}$/', $v)) {
                    throw HttpException::validasi([$q => 'Filter tidak valid.']);
                }
                $filter[$f] = (int) $v;
            }
        }
        if ($user['role'] === 'peserta') {
            $kelasAktif = $this->kelas->daftar(['peserta' => (int) $user['peserta_id']])[0]['id'] ?? null;
            if ($kelasAktif === null || (isset($filter['kelas']) && (int) $filter['kelas'] !== (int) $kelasAktif)) {
                return [];
            }
            $list = $this->modul->daftar(['kelas' => (int) $kelasAktif, 'hanyaAktif' => true] + array_intersect_key($filter, ['pertemuan' => 1]));
            $pertemuan = $this->pertemuan->daftarKelas((int) $kelasAktif);
            $progres = $this->progres->milikPeserta((int) $user['peserta_id'], array_map(fn ($m) => (int) $m['id'], $list));
            return array_map(fn ($m) => $this->formatPeserta($m, $this->denganKunci((int) $user['peserta_id'], $m,
                PertemuanService::aksesPeserta(self::idAtauNull($m['pertemuan_id']), $pertemuan)), $progres[(int) $m['id']] ?? null), $list);
        }
        if ($user['role'] === 'pengajar') {
            if (isset($filter['kelas'])) {
                $this->akses->pastikanKelas($user, $filter['kelas']);
            }
            $filter['pengajar'] = (int) $user['pengajar_id'];
        }
        return array_map([self::class, 'format'], $this->modul->daftar($filter));
    }

    public function detail(array $user, int $id): array
    {
        $m = $this->modul->cari($id);
        if ($user['role'] === 'peserta') {
            [$m, $akses] = $this->modulPeserta($user, $id);
            if (!$akses['bolehBaca']) {
                throw HttpException::forbidden($akses['alasan']);
            }
            if ($akses['terkunci']) {
                throw HttpException::forbidden($akses['alasanKunci']);
            }
            return $this->formatPeserta($m, $akses, $this->progres->cari((int) $user['peserta_id'], $id));
        }
        if (!$m) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Modul tidak ditemukan.') : HttpException::forbidden('Anda tidak memiliki akses ke modul ini.');
        }
        $this->akses->pastikanKelas($user, (int) $m['kelas_id']);
        return self::format($m);
    }

    /** Dipakai BerkasService: boleh membaca modul ini (termasuk file-nya)? */
    public function bolehBaca(array $user, int $modulId): bool
    {
        try {
            $this->detail($user, $modulId);
            return true;
        } catch (HttpException) {
            return false;
        }
    }

    // ------------------------------------------------------------------ kelola (Admin & pengampu)

    public function tambah(array $user, array $data): array
    {
        $id = $this->simpan($user, null, $data);
        return self::format($this->modul->cari($id));
    }

    public function ubah(array $user, int $id, array $data): array
    {
        $this->simpan($user, $id, $data);
        return self::format($this->modul->cari($id));
    }

    /** Hapus lunak. Progres peserta & file tidak dihapus (riwayat tetap ada). */
    public function hapus(array $user, int $id): array
    {
        $m = $this->modulKelola($user, $id);
        $this->transaksi(function () use ($id) {
            $this->modul->kunci($id) ?? throw HttpException::notFound('Modul tidak ditemukan.');
            $this->modul->hapusLunak($id);
        });
        return ['id' => $id, 'judul' => $m['judul']];
    }

    private function simpan(array $user, ?int $id, array $data): int
    {
        if ($id !== null) {
            $this->modulKelola($user, $id);   // boleh mengelola kelas ASAL modul (dan kelas tujuan diperiksa di bawah)
        }
        $kelasId = Masukan::bulat($data, 'kelasId');
        $kelas = $kelasId !== null ? $this->kelas->cari($kelasId) : null;
        $errors = [];
        if (!$kelas) {
            $errors['kelasId'] = 'Pilih kelas.';
        } else {
            $this->akses->pastikanKelolaKelas($user, $kelasId);   // 403 bila bukan kelas yang diampu
        }
        $judul = Masukan::teksRapi($data, 'judul');
        $deskripsi = Masukan::teks($data, 'deskripsi');
        $format = Masukan::teks($data, 'format');
        $status = Masukan::teks($data, 'status');
        $pdf = $format === 'Upload PDF';
        $isi = $pdf ? '' : Masukan::teks($data, 'isi');
        $contoh = $pdf ? '' : Masukan::teks($data, 'contoh');
        $rangkuman = $pdf ? '' : Masukan::teks($data, 'rangkuman');
        $pertemuanId = Masukan::bulat($data, 'pertemuanId');
        $fileId = $pdf ? Masukan::bulat($data, 'fileId') : null;
        $gambarId = $pdf ? null : Masukan::bulat($data, 'gambarId');
        $keterangan = $pdf ? '' : Masukan::teks($data, 'gambarKeterangan');

        if ($judul === '') {
            $errors['judul'] = 'Judul modul wajib diisi.';
        } elseif (Masukan::panjang($judul) < 3) {
            $errors['judul'] = 'Judul modul minimal 3 karakter.';
        } elseif (Masukan::panjang($judul) > 100) {
            $errors['judul'] = 'Judul modul maksimal 100 karakter.';
        } elseif ($kelas && $this->modul->judulDipakai($kelasId, $judul, $id)) {
            $errors['judul'] = 'Judul modul sudah digunakan di kelas ini.';
        }
        $pertemuan = $pertemuanId !== null ? $this->pertemuan->cari($pertemuanId) : null;
        if (!$pertemuan) {
            $errors['pertemuanId'] = 'Pilih pertemuan.';
        } elseif ($kelas && (int) $pertemuan['kelas_id'] !== $kelasId) {
            $errors['pertemuanId'] = 'Pertemuan tidak termasuk kelas yang dipilih.';
        }
        if ($deskripsi === '') {
            $errors['deskripsi'] = 'Deskripsi wajib diisi.';
        } elseif (Masukan::panjang($deskripsi) < 10) {
            $errors['deskripsi'] = 'Deskripsi minimal 10 karakter.';
        } elseif (Masukan::panjang($deskripsi) > 300) {
            $errors['deskripsi'] = 'Deskripsi maksimal 300 karakter.';
        }
        if (!in_array($format, self::FORMAT, true)) {
            $errors['format'] = 'Pilih format modul.';
        } elseif (!$pdf) {
            if (Masukan::panjang($isi) < 20) {
                $errors['isi'] = 'Isi materi wajib diisi (minimal 20 karakter).';
            } elseif (Masukan::panjang($isi) > self::BATAS_ISI) {
                $errors['isi'] = 'Isi materi maksimal 200.000 karakter.';
            }
            if (Masukan::panjang($contoh) > 2000) {
                $errors['contoh'] = 'Contoh maksimal 2000 karakter.';
            }
            if (Masukan::panjang($rangkuman) > 1000) {
                $errors['rangkuman'] = 'Rangkuman maksimal 1000 karakter.';
            }
            if ($gambarId !== null && !$this->berkasBoleh($user, $gambarId, $id, false)) {
                $errors['gambarId'] = 'Gambar tidak ditemukan. Unggah ulang gambar.';
            }
            if (Masukan::panjang($keterangan) > 150) {
                $errors['gambarKeterangan'] = 'Keterangan gambar maksimal 150 karakter.';
            }
        } elseif ($fileId === null) {
            $errors['fileId'] = 'Pilih file PDF.';
        } elseif (!$this->berkasBoleh($user, $fileId, $id, true)) {
            $errors['fileId'] = 'File tidak ditemukan. Unggah ulang file.';
        }
        if (!in_array($status, self::STATUS, true)) {
            $errors['status'] = 'Pilih status modul.';
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }

        $simpan = ['kelasId' => $kelasId, 'pertemuanId' => $pertemuanId, 'judul' => $judul, 'deskripsi' => $deskripsi, 'format' => $format,
            'isi' => $isi, 'contoh' => $contoh, 'rangkuman' => $rangkuman, 'status' => $status];
        try {
            return $this->transaksi(function () use ($user, $id, $simpan, $pdf, $fileId, $gambarId, $keterangan) {
                if ($id === null) {
                    $id = $this->modul->tambah($simpan, (int) $user['id']);
                } else {
                    $this->modul->kunci($id) ?? throw HttpException::notFound('Modul tidak ditemukan.');
                    $this->modul->ubah($id, $simpan);
                }
                // Hanya file sesuai format yang dipasang (seperti normalisasiModul): PDF ↔ gambar saling meniadakan
                $this->modul->pasangFile($id, 'pdf', $pdf ? $fileId : null);
                $this->modul->pasangFile($id, 'gambar', $pdf ? null : $gambarId, $keterangan);
                return $id;
            });
        } catch (PDOException $e) {
            if (DbGalat::kunciDuplikat($e) === 'uq_modul_judul') {
                throw HttpException::validasi(['judul' => 'Judul modul sudah digunakan di kelas ini.']);
            }
            throw $e;
        }
    }

    /**
     * Berkas boleh dipasang ke modul: ada isinya, jenisnya sesuai, diunggah pengguna ini ATAU sudah terpasang
     * di modul ini, dan tidak dipakai di tempat lain (satu berkas = satu pemilik; mencegah "meminjam" file orang lain).
     */
    private function berkasBoleh(array $user, int $berkasId, ?int $modulId, bool $pdf): bool
    {
        $b = $this->berkas->cari($berkasId);
        if (!$b || $b['path_simpan'] === null) {
            return false;
        }
        $jenisCocok = $pdf ? $b['mime'] === 'application/pdf' : str_starts_with((string) $b['mime'], 'image/');
        $milikModul = $modulId !== null && in_array($modulId, array_map(fn ($m) => (int) $m['id'], $this->berkas->modulPemakai($berkasId)), true);
        return $jenisCocok && ((int) $b['diunggah_oleh'] === (int) $user['id'] || $milikModul) && !$this->berkas->dipakaiDiLuar($berkasId, $modulId);
    }

    /** Modul yang boleh DIKELOLA pengguna ini (Admin: 404 bila tidak ada; pengajar lain: 403). */
    private function modulKelola(array $user, int $id): array
    {
        $m = $this->modul->cari($id);
        if (!$m) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Modul tidak ditemukan.') : HttpException::forbidden('Anda tidak memiliki akses ke modul ini.');
        }
        $this->akses->pastikanKelolaKelas($user, (int) $m['kelas_id']);
        return $m;
    }

    // ------------------------------------------------------------------ progres

    /**
     * PUT /modul/{id}/progres (Peserta) — sama dengan setProgresModul(): hanya dicatat saat pertemuan Berjalan;
     * modul yang sudah Selesai tidak turun status. Hasil: { progres, dicatat, alasan }.
     */
    public function catatProgres(array $user, int $id, array $data): array
    {
        $status = Masukan::teks($data, 'status');
        if (!in_array($status, self::STATUS_PROGRES, true)) {
            throw HttpException::validasi(['status' => 'Pilih status progres: Sedang dipelajari atau Selesai.']);
        }
        [, $akses] = $this->modulPeserta($user, $id);
        if (!$akses['bolehBaca']) {
            throw HttpException::forbidden($akses['alasan']);
        }
        if ($akses['terkunci']) {
            throw HttpException::forbidden($akses['alasanKunci']);
        }
        $pid = (int) $user['peserta_id'];
        if (!$akses['bolehCatat']) {
            return ['progres' => self::formatProgres($this->progres->cari($pid, $id)), 'dicatat' => false, 'alasan' => $akses['alasan']];
        }
        return $this->transaksi(function () use ($pid, $id, $status) {
            $lama = $this->progres->cari($pid, $id, true);
            if ($lama && $lama['status'] === 'Selesai' && $status !== 'Selesai') {
                return ['progres' => self::formatProgres($lama), 'dicatat' => false, 'alasan' => 'Modul sudah ditandai selesai.'];
            }
            if ($lama) {
                $this->progres->ubah((int) $lama['id'], $status);
            } else {
                try {
                    $this->progres->tambah($pid, $id, $status);
                } catch (PDOException $e) {
                    if (DbGalat::kunciDuplikat($e) !== 'uq_progres') {
                        throw $e;
                    }
                    // Dua tab membuka modul bersamaan: baris sudah dibuat request lain → ubah saja
                    $this->progres->ubah((int) $this->progres->cari($pid, $id, true)['id'], $status);
                }
            }
            return ['progres' => self::formatProgres($this->progres->cari($pid, $id)), 'dicatat' => true, 'alasan' => ''];
        });
    }

    /**
     * GET /modul/{id}/progres (Admin & pengampu) — pemantauan modul seperti getPemantauan('modul'):
     * peserta aktif kelas + peserta yang sudah pindah kelas tetapi punya progres di modul ini.
     */
    public function pemantauan(array $user, int $id): array
    {
        $m = $this->modul->cari($id);
        if (!$m) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Modul tidak ditemukan.') : HttpException::forbidden('Anda tidak memiliki akses ke modul ini.');
        }
        $this->akses->pastikanKelolaKelas($user, (int) $m['kelas_id']);
        $kelasId = (int) $m['kelas_id'];
        $rekam = $this->progres->daftarModul($id);
        $dariKelas = $this->peserta->daftar(['kelas' => $kelasId]);
        $ada = array_map(fn ($p) => (int) $p['id'], $dariKelas);
        $pindah = [];
        foreach (array_keys($rekam) as $pid) {
            if (!in_array($pid, $ada, true) && ($p = $this->peserta->cari($pid))) {
                $pindah[] = $p;
            }
        }
        $baris = array_map(function ($p) use ($rekam, $kelasId) {
            $r = $rekam[(int) $p['id']] ?? null;
            return [
                'peserta'     => ['id' => (int) $p['id'], 'nis' => $p['nis'], 'nama' => $p['nama']],
                'kelasId'     => $p['kelas_id'] !== null ? (int) $p['kelas_id'] : null,
                'status'      => !$r ? 'Belum Membuka' : ($r['status'] === 'Selesai' ? 'Selesai' : 'Sedang Dipelajari'),
                'dibuka'      => self::waktu($r['dibuka_pada'] ?? null),
                'selesai'     => self::waktu($r['selesai_pada'] ?? null),
                'pindahKelas' => $p['kelas_id'] === null || (int) $p['kelas_id'] !== $kelasId,
            ];
        }, [...$dariKelas, ...$pindah]);
        $hitung = fn (string $s) => count(array_filter($baris, fn ($b) => $b['status'] === $s));
        return [
            'modul'      => ['id' => $id, 'judul' => $m['judul'], 'kelasId' => $kelasId, 'pertemuanId' => self::idAtauNull($m['pertemuan_id']), 'status' => $m['status']],
            'statusList' => ['Belum Membuka', 'Sedang Dipelajari', 'Selesai'],
            'baris'      => $baris,
            'ringkasan'  => ['terdaftar' => count($dariKelas), 'sudah' => $hitung('Selesai'), 'sedang' => $hitung('Sedang Dipelajari'),
                'belum' => count($baris) - $hitung('Selesai') - $hitung('Sedang Dipelajari')],
        ];
    }

    // ------------------------------------------------------------------ bantu

    /**
     * Modul untuk PESERTA: Aktif, di kelas aktifnya. Selain itu 403 (keberadaan modul lain tidak dibocorkan).
     *
     * @return array{0: array, 1: array} [modul, akses jadwal]
     */
    private function modulPeserta(array $user, int $id): array
    {
        $m = $this->modul->cari($id);
        if (!$m || $m['status'] !== 'Aktif' || !$this->aksesRepo->pesertaTerdaftar((int) $user['peserta_id'], (int) $m['kelas_id'])) {
            throw HttpException::forbidden('Anda tidak memiliki akses ke modul ini.');
        }
        return [$m, $this->denganKunci((int) $user['peserta_id'], $m,
            PertemuanService::aksesPeserta(self::idAtauNull($m['pertemuan_id']), $this->pertemuan->daftarKelas((int) $m['kelas_id'])))];
    }

    /** Akses jadwal + kunci alur berurutan (hanya saat pertemuan Berjalan; Belum Dimulai/Selesai diatur jadwal). */
    private function denganKunci(int $pesertaId, array $m, array $akses): array
    {
        $alasan = $akses['bolehCatat'] && $m['pertemuan_id'] !== null && $this->kunciAlur !== null
            ? ($this->kunciAlur)($pesertaId, (int) $m['id'], (int) $m['pertemuan_id']) : '';
        return $akses + ['terkunci' => $alasan !== '', 'alasanKunci' => $alasan];
    }

    private static function idAtauNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    /** DATETIME → "YYYY-MM-DDTHH:MM:SS" (format waktu frontend). */
    private static function waktu(?string $v): ?string
    {
        return $v === null ? null : str_replace(' ', 'T', $v);
    }

    private static function formatProgres(?array $p): ?array
    {
        return $p ? ['status' => $p['status'], 'dibuka' => self::waktu($p['dibuka_pada']), 'selesai' => self::waktu($p['selesai_pada'])] : null;
    }

    /** Bentuk JSON = objek modul frontend; file/gambar berupa metadata + URL unduh berizin. */
    public static function format(array $m): array
    {
        return [
            'id'          => (int) $m['id'],
            'kelasId'     => (int) $m['kelas_id'],
            'pertemuanId' => self::idAtauNull($m['pertemuan_id']),
            'judul'       => $m['judul'],
            'deskripsi'   => $m['deskripsi'],
            'format'      => $m['format'],
            'isi'         => (string) ($m['isi'] ?? ''),
            'contoh'      => (string) ($m['contoh'] ?? ''),
            'rangkuman'   => (string) ($m['rangkuman'] ?? ''),
            'file'        => $m['pdf_id'] !== null ? ['id' => (int) $m['pdf_id'], 'nama' => $m['pdf_nama'], 'ukuran' => (int) $m['pdf_ukuran'],
                'tipe' => (string) $m['pdf_mime'], 'url' => '/berkas/' . (int) $m['pdf_id']] : null,
            'gambar'      => $m['gambar_id'] !== null ? ['id' => (int) $m['gambar_id'], 'nama' => $m['gambar_nama'], 'ukuran' => (int) $m['gambar_ukuran'],
                'tipe' => (string) $m['gambar_mime'], 'keterangan' => (string) ($m['gambar_keterangan'] ?? ''), 'url' => '/berkas/' . (int) $m['gambar_id']] : null,
            'status'      => $m['status'],
        ];
    }

    /** Untuk peserta: + akses jadwal & progres miliknya; isi/file disembunyikan bila belum boleh dibaca. */
    private function formatPeserta(array $m, array $akses, ?array $progres): array
    {
        $hasil = self::format($m);
        if (!$akses['bolehBaca'] || !empty($akses['terkunci'])) {
            $hasil = array_merge($hasil, ['isi' => '', 'contoh' => '', 'rangkuman' => '', 'file' => null, 'gambar' => null]);
        }
        $hasil['akses'] = $akses;
        $hasil['progres'] = self::formatProgres($progres);
        return $hasil;
    }
}
