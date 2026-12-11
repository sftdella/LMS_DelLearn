<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Core\Request;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PesertaRepository;
use PDO;
use PDOException;

/**
 * Data peserta + keanggotaan kelas. Aturan & pesan mengikuti validatePeserta()/addPeserta() di assets/js/script.js.
 * Pindah kelas lewat PUT /peserta/{id} (isian kelasId) — keputusan pemilik C. Riwayat keanggotaan lama = "Keluar".
 *
 * Kebersamaan: NIS dihitung di bawah kunci bernama 'dellearn:nis' + UNIQUE nis (diulang bila bentrok);
 * kapasitas diperiksa setelah baris kelas tujuan dikunci. Urutan kunci: kunci NIS → peserta → kelas.
 */
final class PesertaService
{
    use Transaksi;

    public const STATUS = ['Aktif', 'Tidak Aktif'];
    public const GENDER = ['Laki-laki', 'Perempuan'];
    private const KUNCI_NIS = 'dellearn:nis';
    private const POLA_EMAIL = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/u';

    public function __construct(
        private readonly PDO $db,
        private readonly PesertaRepository $peserta,
        private readonly KelasRepository $kelas,
        private readonly AksesService $akses
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    /** GET /peserta[?kelasId=ID|none] — Admin semua; Pengajar peserta aktif di kelas yang diampu; Peserta dirinya. */
    public function daftar(array $user, Request $r): array
    {
        $kelasQ = $r->query('kelasId');
        $filter = [];
        if ($kelasQ !== null && $kelasQ !== '') {
            if ($kelasQ === 'none') {
                $filter['tanpaKelas'] = true;
            } elseif (preg_match('/^\d{1,10}$/', $kelasQ)) {
                $filter['kelas'] = (int) $kelasQ;
            } else {
                throw HttpException::validasi(['kelasId' => 'Filter kelas tidak valid.']);
            }
        }
        if ($user['role'] === 'pengajar') {
            if (isset($filter['kelas'])) {
                $this->akses->pastikanKelas($user, $filter['kelas']);
            }
            $filter['pengajar'] = (int) $user['pengajar_id'];
        } elseif ($user['role'] === 'peserta') {
            $filter = ['peserta' => (int) $user['peserta_id']];
        }
        $admin = $user['role'] === 'admin';
        return array_map(fn ($p) => self::format($p, $admin), $this->peserta->daftar($filter));
    }

    /** GET /kelas/{id}/peserta — Admin & pengampu kelas (bukan sesama peserta). */
    public function daftarKelas(array $user, int $kelasId): array
    {
        if ($this->akses->pastikanKelas($user, $kelasId) === 'anggota') {
            throw HttpException::forbidden('Anda tidak memiliki akses ke daftar peserta kelas ini.');
        }
        $admin = $user['role'] === 'admin';
        return array_map(fn ($p) => self::format($p, $admin), $this->peserta->daftar(['kelas' => $kelasId]));
    }

    /** GET /peserta/{id} — aturan AksesService::pastikanPeserta. */
    public function detail(array $user, int $id): array
    {
        $this->akses->pastikanPeserta($user, $id);
        $p = $this->peserta->cari($id) ?? throw HttpException::notFound('Peserta tidak ditemukan.');
        return self::format($p, $user['role'] === 'admin');
    }

    public function tambah(array $data): array
    {
        $d = $this->bacaInput($data);
        for ($coba = 1; ; $coba++) {
            if (!$this->peserta->ambilKunci(self::KUNCI_NIS)) {
                throw new HttpException(409, 'Data sedang diubah pengguna lain. Silakan coba lagi.');
            }
            try {
                $id = $this->transaksi(function () use ($d) {
                    $errors = $this->validasi($d, null);
                    $kelasId = $this->periksaKelas($d, null, $errors);
                    if ($errors) {
                        throw HttpException::validasi($errors);
                    }
                    $id = $this->peserta->tambah($this->peserta->nisBaru(), $d);
                    if ($kelasId !== null) {
                        $this->peserta->masukkan($id, $kelasId);
                    }
                    return $id;
                });
                return self::format($this->peserta->cari($id), true);
            } catch (PDOException $e) {
                $kunci = DbGalat::kunciDuplikat($e);
                if ($kunci === 'uq_peserta_nis' && $coba < 3) {
                    continue;   // NIS bentrok dengan penyimpanan lain (mis. data yang dimasukkan di luar API) → hitung ulang
                }
                $this->ubahDuplikat($e);
                throw $e;
            } finally {
                $this->peserta->lepasKunci(self::KUNCI_NIS);
            }
        }
    }

    public function ubah(int $id, array $data): array
    {
        $d = $this->bacaInput($data);
        try {
            $this->transaksi(function () use ($id, $d) {
                $this->peserta->kunci($id) ?? throw HttpException::notFound('Peserta tidak ditemukan.');
                $lama = $this->peserta->kelasAktifTerkunci($id);
                $errors = $this->validasi($d, $id);
                $baru = $this->periksaKelas($d, $lama, $errors);
                if ($errors) {
                    throw HttpException::validasi($errors);
                }
                $this->peserta->ubah($id, $d);
                if ($baru !== $lama) {   // pindah kelas: riwayat lama "Keluar", keanggotaan baru "Aktif"
                    $this->peserta->keluarkan($id);
                    if ($baru !== null) {
                        $this->peserta->masukkan($id, $baru);
                    }
                }
            });
        } catch (PDOException $e) {
            $this->ubahDuplikat($e);
            throw $e;
        }
        return self::format($this->peserta->cari($id), true);
    }

    /** Hapus lunak; keanggotaan aktif → Keluar. Nilai & riwayat pengerjaan TIDAK dihapus. */
    public function hapus(int $id): array
    {
        return $this->transaksi(function () use ($id) {
            $p = $this->peserta->kunci($id) ?? throw HttpException::notFound('Peserta tidak ditemukan.');
            $this->peserta->keluarkan($id);
            $this->peserta->hapusLunak($id);
            return ['id' => $id, 'nama' => $p['nama']];
        });
    }

    private function bacaInput(array $data): array
    {
        return [
            'nama'       => Masukan::teksRapi($data, 'nama'),
            'email'      => mb_strtolower(Masukan::teks($data, 'email')),
            'sekolah'    => Masukan::teks($data, 'sekolah'),
            'status'     => Masukan::teks($data, 'status'),
            'gender'     => Masukan::teks($data, 'gender'),
            'adaKelas'   => array_key_exists('kelasId', $data),
            'kelasNull'  => array_key_exists('kelasId', $data) && $data['kelasId'] === null,
            'kelasId'    => Masukan::bulat($data, 'kelasId'),
        ];
    }

    /** @return array<string, string> */
    private function validasi(array $d, ?int $id): array
    {
        $errors = [];
        if ($d['nama'] === '') {
            $errors['nama'] = 'Nama peserta wajib diisi.';
        } elseif (Masukan::panjang($d['nama']) < 3) {
            $errors['nama'] = 'Nama peserta minimal 3 karakter.';
        } elseif (Masukan::panjang($d['nama']) > 100) {
            $errors['nama'] = 'Nama peserta maksimal 100 karakter.';
        } elseif (!Masukan::namaOrangSah($d['nama'])) {
            $errors['nama'] = Masukan::PESAN_NAMA_ORANG;
        }
        if ($d['email'] === '') {
            $errors['email'] = 'Email wajib diisi.';
        } elseif (!preg_match(self::POLA_EMAIL, $d['email'])) {
            $errors['email'] = 'Format email tidak valid (contoh: nama@email.com).';
        } elseif (Masukan::panjang($d['email']) > 191) {
            $errors['email'] = 'Email maksimal 191 karakter.';
        } elseif ($this->peserta->emailDipakai($d['email'], $id)) {
            $errors['email'] = 'Email sudah digunakan peserta lain.';
        }
        if (Masukan::panjang($d['sekolah']) > 60) {
            $errors['sekolah'] = 'Asal sekolah maksimal 60 karakter.';
        }
        if (!in_array($d['status'], self::STATUS, true)) {
            $errors['status'] = 'Pilih status peserta.';
        }
        if ($d['gender'] !== '' && !in_array($d['gender'], self::GENDER, true)) {
            $errors['gender'] = 'Pilih gender: Laki-laki atau Perempuan.';
        }
        return $errors;
    }

    /**
     * Kelas tujuan: null = "Belum ada kelas". Bila berganti kelas, baris kelas tujuan dikunci lalu kapasitas diperiksa.
     * Peserta yang sudah berada di kelas itu tidak dihitung "penuh" (sama dengan frontend).
     */
    private function periksaKelas(array $d, ?int $lama, array &$errors): ?int
    {
        if (!$d['adaKelas'] || (!$d['kelasNull'] && $d['kelasId'] === null)) {
            $errors['kelasId'] = 'Pilih kelas bimbel atau "Belum ada kelas".';
            return null;
        }
        if ($d['kelasNull']) {
            return null;
        }
        $k = $this->kelas->kunci($d['kelasId']);
        if (!$k) {
            $errors['kelasId'] = 'Kelas tidak ditemukan.';
            return null;
        }
        if ($d['kelasId'] !== $lama) {
            $terdaftar = $this->kelas->jumlahPesertaTerkunci($d['kelasId']);
            if ($terdaftar >= (int) $k['kapasitas']) {
                $errors['kelasId'] = "Kelas \"{$k['nama']}\" sudah penuh ({$terdaftar}/{$k['kapasitas']} peserta).";
            }
        }
        return $d['kelasId'];
    }

    private function ubahDuplikat(PDOException $e): void
    {
        $kunci = DbGalat::kunciDuplikat($e);
        if ($kunci === 'uq_peserta_email') {
            throw HttpException::validasi(['email' => 'Email sudah digunakan peserta lain.']);
        }
        if ($kunci === 'uq_kp_satu_kelas_aktif') {
            throw new HttpException(409, 'Data sedang diubah pengguna lain. Silakan coba lagi.');
        }
    }

    /** Bentuk JSON = objek peserta frontend (+ status akun untuk Admin). */
    public static function format(array $p, bool $untukAdmin): array
    {
        $hasil = [
            'id'      => (int) $p['id'],
            'nis'     => $p['nis'],
            'nama'    => $p['nama'],
            'email'   => $p['email'],
            'sekolah' => (string) ($p['sekolah'] ?? ''),
            'kelasId' => $p['kelas_id'] !== null ? (int) $p['kelas_id'] : null,
            'status'  => $p['status'],
            'gender'  => (string) ($p['gender'] ?? ''),
        ];
        if ($untukAdmin) {
            $hasil['punyaAkun'] = $p['user_id'] !== null;
        }
        return $hasil;
    }
}
