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
 * Data pengajar. Aturan & pesan mengikuti validatePengajar()/deletePengajar() di assets/js/script.js.
 * Kode PGJ-xxx dibentuk dari ID baris (lihat PengajarRepository::tambah), bukan "terbesar + 1".
 */
final class PengajarService
{
    use Transaksi;

    public const STATUS = ['Aktif', 'Tidak Aktif'];
    private const POLA_EMAIL = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/u';

    public function __construct(
        private readonly PDO $db,
        private readonly PengajarRepository $pengajar,
        private readonly KelasRepository $kelas
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    /** GET /pengajar (Admin) */
    public function daftar(): array
    {
        $list = $this->pengajar->daftar();
        $kelas = $this->pengajar->kelasDiampu();
        return array_map(fn ($p) => self::format($p, $kelas[(int) $p['id']] ?? [], true), $list);
    }

    /** GET /pengajar/{id}: Admin, atau pengajar itu sendiri */
    public function detail(array $user, int $id): array
    {
        $admin = $user['role'] === 'admin';
        if (!$admin && !($user['role'] === 'pengajar' && (int) $user['pengajar_id'] === $id)) {
            throw HttpException::forbidden('Anda tidak memiliki akses ke data pengajar ini.');
        }
        $p = $this->pengajar->cari($id) ?? throw HttpException::notFound('Pengajar tidak ditemukan.');
        return self::format($p, $this->pengajar->kelasDiampu([$id])[$id] ?? [], $admin);
    }

    public function tambah(array $data): array
    {
        $id = $this->simpan(null, $data);
        return $this->detail(['role' => 'admin'], $id);
    }

    public function ubah(int $id, array $data): array
    {
        $this->simpan($id, $data);
        return $this->detail(['role' => 'admin'], $id);
    }

    /** Hapus lunak; ditolak bila masih mengampu kelas (kelas tidak boleh kehilangan pengajarnya). */
    public function hapus(int $id): array
    {
        return $this->transaksi(function () use ($id) {
            $p = $this->pengajar->kunci($id) ?? throw HttpException::notFound('Pengajar tidak ditemukan.');
            $kelas = $this->pengajar->kelasDiampu([$id], true)[$id] ?? [];
            if ($kelas) {
                $nama = implode(', ', array_column($kelas, 'nama'));
                throw new HttpException(409, "Pengajar \"{$p['nama']}\" tidak dapat dihapus karena masih mengampu " . count($kelas)
                    . " kelas ({$nama}). Ganti pengajar kelas tersebut di Data Kelas terlebih dahulu.");
            }
            $this->pengajar->hapusLunak($id);
            return ['id' => $id, 'nama' => $p['nama']];
        });
    }

    private function simpan(?int $id, array $data): int
    {
        $nama = Masukan::teksRapi($data, 'nama');
        $gelar = Masukan::teks($data, 'gelar');
        $nip = (string) preg_replace('/\s+/u', ' ', Masukan::teks($data, 'nip'));
        $nipAngka = str_replace(' ', '', $nip);
        $email = mb_strtolower(Masukan::teks($data, 'email'));
        $mapelNama = Masukan::teks($data, 'mapel');
        $status = Masukan::teks($data, 'status');
        $mapel = $mapelNama !== '' ? $this->kelas->mapelByNama($mapelNama) : null;

        try {
            return $this->transaksi(function () use ($id, $nama, $gelar, $nip, $nipAngka, $email, $mapel, $status) {
                if ($id !== null && !$this->pengajar->kunci($id)) {
                    throw HttpException::notFound('Pengajar tidak ditemukan.');
                }
                $errors = [];
                if ($nama === '') {
                    $errors['nama'] = 'Nama pengajar wajib diisi.';
                } elseif (Masukan::panjang($nama) < 3) {
                    $errors['nama'] = 'Nama pengajar minimal 3 karakter.';
                } elseif (Masukan::panjang($nama) > 100) {
                    $errors['nama'] = 'Nama pengajar maksimal 100 karakter.';
                } elseif (!Masukan::namaOrangSah($nama)) {
                    $errors['nama'] = Masukan::PESAN_NAMA_ORANG;
                } elseif ($this->pengajar->dipakai('nama', $nama, $id)) {
                    $errors['nama'] = 'Nama pengajar sudah terdaftar.';
                }
                if (Masukan::panjang($gelar) > 20) {
                    $errors['gelar'] = 'Gelar maksimal 20 karakter.';
                }
                if ($nip !== '') {
                    if (!preg_match('/^\d{18}$/', $nipAngka)) {
                        $errors['nip'] = 'NIP harus berisi 18 digit angka (spasi boleh).';
                    } elseif (Masukan::panjang($nip) > 25) {
                        $errors['nip'] = 'NIP maksimal 25 karakter (termasuk spasi).';
                    } elseif ($this->pengajar->dipakai('nip', $nipAngka, $id)) {
                        $errors['nip'] = 'NIP sudah digunakan pengajar lain.';
                    }
                }
                if ($email === '') {
                    $errors['email'] = 'Email wajib diisi.';
                } elseif (!preg_match(self::POLA_EMAIL, $email)) {
                    $errors['email'] = 'Format email tidak valid (contoh: nama@dellearn.id).';
                } elseif (Masukan::panjang($email) > 191) {
                    $errors['email'] = 'Email maksimal 191 karakter.';
                } elseif ($this->pengajar->dipakai('email', $email, $id)) {
                    $errors['email'] = 'Email sudah digunakan pengajar lain.';
                }
                if (!$mapel) {
                    $errors['mapel'] = 'Pilih mata pelajaran.';
                }
                if (!in_array($status, self::STATUS, true)) {
                    $errors['status'] = 'Pilih status pengajar.';
                } elseif ($status === 'Tidak Aktif' && $id !== null) {
                    // Dibaca dengan kunci: admin lain tidak dapat menugaskan pengajar ini ke kelas aktif di saat yang sama
                    $aktif = array_filter($this->pengajar->kelasDiampu([$id], true)[$id] ?? [], fn ($k) => $k['status'] === 'Aktif');
                    if ($aktif) {
                        $errors['status'] = 'Pengajar masih mengampu ' . count($aktif) . ' kelas aktif. Ganti pengajar kelas tersebut di Data Kelas terlebih dahulu.';
                    }
                }
                if ($errors) {
                    throw HttpException::validasi($errors);
                }
                $simpan = ['nama' => $nama, 'gelar' => $gelar, 'nip' => $nip, 'email' => $email, 'mapelId' => (int) $mapel['id'], 'status' => $status];
                if ($id === null) {
                    return $this->pengajar->tambah($simpan);
                }
                $this->pengajar->ubah($id, $simpan);
                return $id;
            });
        } catch (PDOException $e) {
            // Penyimpanan bersamaan: UNIQUE database yang memutuskan
            $pesan = match (DbGalat::kunciDuplikat($e)) {
                'uq_pengajar_nama'  => ['nama' => 'Nama pengajar sudah terdaftar.'],
                'uq_pengajar_email' => ['email' => 'Email sudah digunakan pengajar lain.'],
                'uq_pengajar_nip'   => ['nip' => 'NIP sudah digunakan pengajar lain.'],
                default             => null,
            };
            if ($pesan) {
                throw HttpException::validasi($pesan);
            }
            throw $e;
        }
    }

    /** Bentuk JSON = objek pengajar frontend + kelas yang diampu (+ status akun untuk Admin). */
    public static function format(array $p, array $kelasDiampu, bool $untukAdmin): array
    {
        $hasil = [
            'id'          => (int) $p['id'],
            'kode'        => $p['kode'],
            'nama'        => $p['nama'],
            'gelar'       => (string) ($p['gelar'] ?? ''),
            'nip'         => (string) ($p['nip'] ?? ''),
            'email'       => $p['email'],
            'mapel'       => $p['mapel'],
            'mapelId'     => (int) $p['mata_pelajaran_id'],
            'status'      => $p['status'],
            'kelasDiampu' => $kelasDiampu,
        ];
        if ($untukAdmin) {
            $hasil['punyaAkun'] = $p['user_id'] !== null;
        }
        return $hasil;
    }
}
