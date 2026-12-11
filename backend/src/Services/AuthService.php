<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\HttpException;
use DelLearn\Core\Session;
use DelLearn\Repositories\UserRepository;

/**
 * Logika autentikasi — SATU-SATUNYA tempat login, logout, dan penentuan "siapa yang login".
 * Role & profil selalu dibaca dari database, bukan dari session lama atau isi request.
 */
final class AuthService
{
    /**
     * Hash bcrypt pembanding untuk akun yang tidak ditemukan. Dibuat SEKALI (password_hash dari 32 byte acak
     * yang dibuang, cost 10 = PASSWORD_DEFAULT di PHP 8.1), sehingga jalur "akun tidak ada" hanya menjalankan
     * satu password_verify() — biayanya sama dengan jalur "password salah". Bila PHP dinaikkan dan biaya bawaan
     * berubah, uji backend/tests/uji_keamanan.php (bagian B) akan gagal sebagai pengingat untuk membuat ulang hash ini.
     */
    public const HASH_PEMBANDING = '$2y$10$T00lF5/JIZyNUaxy69AVOuFROgJ1YuXhdUnITLHW63rv.993TPBdq';

    private ?array $penggunaCache = null;
    private bool $sudahDicek = false;

    /** Password umum yang ditolak sebagai password baru (dibandingkan tanpa membedakan huruf besar/kecil). */
    private const PASSWORD_UMUM = ['password', 'password1', 'password123', '12345678', '123456789', '1234567890',
        'qwerty123', 'qwertyuiop', 'abcd1234', 'abc12345', 'admin123', 'dellearn', 'dellearn123', 'iloveyou1'];

    public function __construct(private readonly UserRepository $users, private readonly PembatasLogin $pembatas)
    {
    }

    /**
     * Login. Hasil: data akun (dari DB). Gagal → HttpException dengan pesan aman.
     * Pesan untuk email tidak terdaftar dan password salah SENGAJA sama.
     * Terlalu banyak gagal (per akun/identitas atau per IP) → 429 sebelum password diperiksa (PembatasLogin).
     */
    public function login(string $identitas, string $password, string $ip): array
    {
        $akun = $this->users->cariUntukLogin($identitas);
        $kunci = PembatasLogin::kunci($akun !== null ? (int) $akun['id'] : null, $identitas, $ip);
        $this->pembatas->pastikanTidakTerkunci($kunci);
        // Akun tidak ada → tetap SATU password_verify terhadap hash pembanding (biaya sama dengan password salah),
        // sehingga email terdaftar tidak mudah ditebak dari lama waktu respons. Tanpa jeda buatan.
        $cocok = password_verify($password, $akun['password_hash'] ?? self::HASH_PEMBANDING);
        if ($akun === null || !$cocok) {
            $this->pembatas->catatGagal($kunci);
            throw new HttpException(401, 'Email atau password salah.');
        }
        // Status akun & status profil (Pengajar/Peserta "Tidak Aktif", keputusan T-9) diperiksa SETELAH password benar,
        // agar status akun tidak bocor ke orang lain
        if ($akun['status'] !== 'Aktif' || !$this->profilAktif($akun)) {
            throw HttpException::forbidden('Akun Anda tidak aktif. Hubungi Admin.');
        }
        $this->pastikanProfil($akun);
        $this->pembatas->berhasil($kunci);

        if (password_needs_rehash($akun['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->perbaruiHash((int) $akun['id'], password_hash($password, PASSWORD_DEFAULT));
        }
        $this->users->catatLogin((int) $akun['id']);

        $this->mulaiSesi((int) $akun['id']);
        $this->penggunaCache = $akun;
        $this->sudahDicek = true;
        return $akun;
    }

    /**
     * Ganti password akun yang sedang login (wajib untuk akun dengan password awal).
     * Password lama salah dihitung oleh PembatasLogin seperti login gagal. Berhasil → hash bcrypt baru,
     * penanda wajib ganti dihapus, ID session & token CSRF diganti. Hasil: data akun terbaru.
     */
    public function gantiPassword(array $akun, string $lama, string $baru, string $konfirmasi, string $ip): array
    {
        $id = (int) $akun['id'];
        $kunci = PembatasLogin::kunci($id, '', $ip);
        $this->pembatas->pastikanTidakTerkunci($kunci);

        $errors = $this->periksaPasswordBaru($akun, $lama, $baru, $konfirmasi);
        if ($errors) {
            throw HttpException::validasi($errors, 'Periksa kembali isian password.');
        }
        if (!password_verify($lama, $akun['password_hash'])) {
            $this->pembatas->catatGagal($kunci);
            throw HttpException::validasi(['passwordLama' => 'Password lama salah.'], 'Periksa kembali isian password.');
        }
        if (!$this->users->gantiPassword($id, $akun['password_hash'], password_hash($baru, PASSWORD_DEFAULT))) {
            throw HttpException::konflik('Password akun ini baru saja diubah. Muat ulang halaman lalu coba lagi.');
        }
        $this->pembatas->berhasil($kunci);

        $this->mulaiSesi($id);   // session lama (yang memakai password awal) tidak berlaku lagi
        $baruDariDb = $this->users->cariById($id);
        if ($baruDariDb === null) {
            throw HttpException::unauthorized();
        }
        $this->penggunaCache = $baruDariDb;
        $this->sudahDicek = true;
        return $baruDariDb;
    }

    /**
     * Aturan password baru. Hasil: pesan per kolom (kosong = sah). Password lama diperiksa terpisah
     * (setelah aturan ini) agar isian yang jelas salah tidak menambah hitungan gagal.
     *
     * @return array<string, string>
     */
    private function periksaPasswordBaru(array $akun, string $lama, string $baru, string $konfirmasi): array
    {
        $errors = [];
        if ($lama === '') {
            $errors['passwordLama'] = 'Password lama wajib diisi.';
        } elseif (strlen($lama) > 1024) {
            $errors['passwordLama'] = 'Password lama terlalu panjang.';
        }
        $kecil = mb_strtolower($baru);
        $lokal = mb_strtolower(strstr((string) $akun['email'], '@', true) ?: (string) $akun['email']);
        $username = mb_strtolower((string) ($akun['username'] ?? ''));
        $mengandung = static fn (string $bagian) => mb_strlen($bagian) >= 4 && str_contains($kecil, $bagian);
        if ($baru === '') {
            $errors['passwordBaru'] = 'Password baru wajib diisi.';
        } elseif (mb_strlen($baru) < 8) {
            $errors['passwordBaru'] = 'Password baru minimal 8 karakter.';
        } elseif (strlen($baru) > 72) {
            $errors['passwordBaru'] = 'Password baru maksimal 72 byte (sekitar 72 huruf biasa).';
        } elseif (trim($baru) !== $baru) {
            $errors['passwordBaru'] = 'Password baru tidak boleh diawali atau diakhiri spasi.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $baru)) {
            $errors['passwordBaru'] = 'Password baru berisi karakter yang tidak diizinkan.';
        } elseif (!preg_match('/\p{L}/u', $baru) || !preg_match('/\p{N}/u', $baru)) {
            $errors['passwordBaru'] = 'Password baru harus memuat huruf dan angka.';
        } elseif ($baru === $lama) {
            $errors['passwordBaru'] = 'Password baru harus berbeda dari password lama.';
        } elseif ($mengandung($lokal) || $mengandung($username)) {
            $errors['passwordBaru'] = 'Password baru tidak boleh memuat email atau ID Pengguna Anda.';
        } elseif (in_array($kecil, self::PASSWORD_UMUM, true)) {
            $errors['passwordBaru'] = 'Password baru terlalu mudah ditebak. Gunakan kombinasi lain.';
        }
        if ($konfirmasi !== $baru) {
            $errors['konfirmasiPassword'] = 'Konfirmasi password tidak sama dengan password baru.';
        }
        return $errors;
    }

    /** Session baru untuk akun ini: ID session diganti (cegah session fixation) + token CSRF baru. */
    private function mulaiSesi(int $id): void
    {
        Session::regenerasi();
        Session::set('user_id', $id);
        Session::set('login_pada', time());
        CsrfService::buatBaru();
    }

    /**
     * Pengguna yang sedang login (atau null). Setiap request akun dibaca ulang dari DB:
     * akun yang dihapus/dinonaktifkan langsung kehilangan session-nya.
     */
    public function pengguna(): ?array
    {
        if ($this->sudahDicek) {
            return $this->penggunaCache;
        }
        $this->sudahDicek = true;
        $id = Session::get('user_id');
        if (!is_int($id)) {
            return null;
        }
        $akun = $this->users->cariById($id);
        if (!$akun || $akun['status'] !== 'Aktif' || !$this->profilLengkap($akun) || !$this->profilAktif($akun)) {
            Session::hancurkan();
            return null;
        }
        return $this->penggunaCache = $akun;
    }

    public function logout(): void
    {
        Session::hancurkan();
        $this->penggunaCache = null;
        $this->sudahDicek = true;
    }

    /** Data akun yang aman dikirim ke frontend (tanpa password/hash). */
    public static function publik(array $akun): array
    {
        return [
            'id'            => (int) $akun['id'],
            'nama'          => $akun['nama'],
            'email'         => $akun['email'],
            'username'      => $akun['username'],
            'role'          => $akun['role'],
            'pengajarId'    => $akun['pengajar_id'] !== null ? (int) $akun['pengajar_id'] : null,
            'pesertaId'     => $akun['peserta_id'] !== null ? (int) $akun['peserta_id'] : null,
            'loginTerakhir' => $akun['login_terakhir'],
            'wajibGantiPassword' => (int) ($akun['wajib_ganti_password'] ?? 0) === 1,
        ];
    }

    private function profilLengkap(array $akun): bool
    {
        return match ($akun['role']) {
            'pengajar' => $akun['pengajar_id'] !== null,
            'peserta'  => $akun['peserta_id'] !== null,
            default    => true,
        };
    }

    /** Pengajar/Peserta berstatus "Tidak Aktif" tidak boleh login walau akun login-nya Aktif (keputusan pemilik T-9). */
    private function profilAktif(array $akun): bool
    {
        return match ($akun['role']) {
            'pengajar' => ($akun['pengajar_status'] ?? null) === 'Aktif',
            'peserta'  => ($akun['peserta_status'] ?? null) === 'Aktif',
            default    => true,
        };
    }

    /** Akun Pengajar/Peserta wajib terhubung ke datanya; tanpa itu batas akses kelas tidak dapat ditentukan. */
    private function pastikanProfil(array $akun): void
    {
        if (!$this->profilLengkap($akun)) {
            throw HttpException::forbidden('Akun belum terhubung ke data ' . $akun['role'] . '. Hubungi Admin.');
        }
    }
}
