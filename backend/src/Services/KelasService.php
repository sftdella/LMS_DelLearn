<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PengajarRepository;
use PDO;
use PDOException;

/**
 * Kelas & mata pelajaran. Aturan validasi dan pesannya mengikuti validateKelas() di assets/js/script.js.
 * Kode kelas = kode mapel + angka tingkat (mis. "M8"), tidak unik (keputusan pemilik A1); nama kelas unik.
 */
final class KelasService
{
    use Transaksi;

    public const TINGKAT = ['SMP Kelas 7' => 7, 'SMP Kelas 8' => 8, 'SMP Kelas 9' => 9];
    public const STATUS = ['Aktif', 'Tidak Aktif'];

    public function __construct(
        private readonly PDO $db,
        private readonly KelasRepository $kelas,
        private readonly PengajarRepository $pengajar,
        private readonly AksesService $akses
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    /** @return list<array> */
    public function mapel(): array
    {
        return array_map(fn ($m) => ['id' => (int) $m['id'], 'kode' => $m['kode'], 'nama' => $m['nama'], 'ikon' => $m['ikon']], $this->kelas->semuaMapel());
    }

    /** Daftar kelas sesuai role: Admin semua, Pengajar yang diampu, Peserta kelas aktifnya. */
    public function daftar(array $user): array
    {
        $filter = match ($user['role']) {
            'admin'    => null,
            'pengajar' => ['pengajar' => (int) $user['pengajar_id']],
            default    => ['peserta' => (int) $user['peserta_id']],
        };
        return array_map([self::class, 'format'], $this->kelas->daftar($filter));
    }

    public function detail(array $user, int $id): array
    {
        $this->akses->pastikanKelas($user, $id);
        return self::format($this->kelas->cari($id) ?? throw HttpException::notFound('Kelas tidak ditemukan.'));
    }

    public function tambah(array $data): array
    {
        $id = $this->simpan(null, $data);
        return self::format($this->kelas->cari($id));
    }

    public function ubah(int $id, array $data): array
    {
        if (!$this->kelas->cari($id)) {
            throw HttpException::notFound('Kelas tidak ditemukan.');
        }
        $this->simpan($id, $data);
        return self::format($this->kelas->cari($id));
    }

    /** Hapus lunak. Peserta kelas ini menjadi "Belum ada kelas" (riwayat keanggotaan = Keluar). Data lain tetap. */
    public function hapus(int $id): array
    {
        return $this->transaksi(function () use ($id) {
            $k = $this->kelas->kunci($id) ?? throw HttpException::notFound('Kelas tidak ditemukan.');
            $keluar = $this->kelas->hapusLunak($id);
            return ['id' => $id, 'nama' => $k['nama'], 'pesertaDilepas' => $keluar];
        });
    }

    /** Validasi + simpan dalam satu transaksi (kunci: pengajar → kelas, agar kapasitas & status pengajar konsisten). */
    private function simpan(?int $id, array $data): int
    {
        $nama = Masukan::teks($data, 'nama');
        $keterangan = Masukan::teks($data, 'keterangan');
        $mapelNama = Masukan::teks($data, 'mapel');
        $tingkatTeks = Masukan::teks($data, 'tingkat');
        $status = Masukan::teks($data, 'status');
        $pengajarId = Masukan::bulat($data, 'pengajarId');
        $kapasitasTerisi = Masukan::terisi($data, 'kapasitas');
        $kapasitas = Masukan::bulat($data, 'kapasitas');
        $mapel = $mapelNama !== '' ? $this->kelas->mapelByNama($mapelNama) : null;

        try {
            return $this->transaksi(function () use ($id, $nama, $keterangan, $mapel, $tingkatTeks, $status, $pengajarId, $kapasitasTerisi, $kapasitas) {
                $errors = [];
                $pengajar = $pengajarId !== null ? $this->pengajar->kunci($pengajarId) : null;
                $lama = $id !== null ? $this->kelas->kunci($id) : null;
                if ($id !== null && !$lama) {
                    throw HttpException::notFound('Kelas tidak ditemukan.');
                }

                if ($nama === '') {
                    $errors['nama'] = 'Nama kelas wajib diisi.';
                } elseif (Masukan::panjang($nama) < 3) {
                    $errors['nama'] = 'Nama kelas minimal 3 karakter.';
                } elseif (Masukan::panjang($nama) > 100) {
                    $errors['nama'] = 'Nama kelas maksimal 100 karakter.';
                } elseif ($this->kelas->namaDipakai($nama, $id)) {
                    $errors['nama'] = 'Nama kelas sudah digunakan oleh kelas lain.';
                }
                if (!$mapel) {
                    $errors['mapel'] = 'Pilih mata pelajaran.';
                }
                if (!isset(self::TINGKAT[$tingkatTeks])) {
                    $errors['tingkat'] = 'Pilih tingkat kelas.';
                }
                // Pengajar wajib ada. Pengajar Tidak Aktif hanya boleh bila memang pengajar lama kelas ini.
                if (!$pengajar) {
                    $errors['pengajarId'] = 'Pilih pengajar.';
                } elseif ($pengajar['status'] !== 'Aktif' && !($lama && (int) $lama['pengajar_id'] === (int) $pengajar['id'])) {
                    $errors['pengajarId'] = "Pengajar \"{$pengajar['nama']}\" berstatus Tidak Aktif.";
                }
                if (!in_array($status, self::STATUS, true)) {
                    $errors['status'] = 'Pilih status kelas.';
                }
                if (Masukan::panjang($keterangan) > 255) {
                    $errors['keterangan'] = 'Keterangan maksimal 255 karakter.';
                }
                // Jumlah peserta tidak diisi manual (dihitung). Kapasitas ≥ peserta terdaftar.
                $terdaftar = $id !== null ? $this->kelas->jumlahPesertaTerkunci($id) : 0;
                if (!$kapasitasTerisi) {
                    $errors['kapasitas'] = 'Kapasitas wajib diisi.';
                } elseif ($kapasitas === null) {
                    $errors['kapasitas'] = 'Kapasitas harus berupa bilangan bulat.';
                } elseif ($kapasitas <= 0) {
                    $errors['kapasitas'] = 'Kapasitas harus lebih dari 0.';
                } elseif ($kapasitas > 65535) {
                    $errors['kapasitas'] = 'Kapasitas terlalu besar.';
                } elseif ($kapasitas < $terdaftar) {
                    $errors['kapasitas'] = "Kapasitas tidak boleh lebih kecil dari jumlah peserta terdaftar ({$terdaftar} peserta).";
                }
                if ($errors) {
                    throw HttpException::validasi($errors);
                }

                $simpan = [
                    'kode' => $mapel['kode'] . self::TINGKAT[$tingkatTeks], 'nama' => $nama, 'mapelId' => (int) $mapel['id'],
                    'tingkat' => self::TINGKAT[$tingkatTeks], 'keterangan' => $keterangan, 'pengajarId' => (int) $pengajar['id'],
                    'kapasitas' => $kapasitas, 'status' => $status,
                ];
                if ($id === null) {
                    return $this->kelas->tambah($simpan);
                }
                $this->kelas->ubah($id, $simpan);
                return $id;
            });
        } catch (PDOException $e) {
            // Dua admin menyimpan nama yang sama bersamaan: UNIQUE database yang memutuskan
            if (DbGalat::kunciDuplikat($e) === 'uq_kelas_nama') {
                throw HttpException::validasi(['nama' => 'Nama kelas sudah digunakan oleh kelas lain.']);
            }
            throw $e;
        }
    }

    /** Bentuk JSON = objek kelas frontend (getAllKelas). */
    public static function format(array $k): array
    {
        return [
            'id'         => (int) $k['id'],
            'kode'       => $k['kode'],
            'nama'       => $k['nama'],
            'mapel'      => $k['mapel'],
            'mapelId'    => (int) $k['mata_pelajaran_id'],
            'tingkat'    => 'SMP Kelas ' . (int) $k['tingkat'],
            'keterangan' => (string) ($k['keterangan'] ?? ''),
            'pengajarId' => $k['pengajar_id'] !== null ? (int) $k['pengajar_id'] : null,
            'pengajar'   => $k['pengajar_nama'] ?? 'Belum ditentukan',
            'kapasitas'  => (int) $k['kapasitas'],
            'peserta'    => (int) $k['peserta'],
            'status'     => $k['status'],
        ];
    }
}
