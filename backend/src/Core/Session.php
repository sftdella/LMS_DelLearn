<?php

declare(strict_types=1);

namespace DelLearn\Core;

/**
 * Session PHP dengan pengaturan aman (tidak bergantung pada php.ini):
 * cookie HttpOnly, SameSite=Lax, Secure bila HTTPS, strict mode (ID dari luar ditolak),
 * nama cookie khusus, batas waktu tidak aktif. Isi session: user_id, csrf, waktu aktivitas — tidak pernah password.
 *
 * Dua hal berbeda:
 *  - MASA BERLAKU (aturan aplikasi): session ditolak bila tidak aktif > SESSION_IDLE_MINUTES. Dicek di setiap
 *    request lewat penanda '_aktif' — pasti dan tepat waktu.
 *  - GARBAGE COLLECTION (pembersihan PHP): sesekali PHP menghapus FILE session yang tidak diubah lebih lama dari
 *    session.gc_maxlifetime. Ini hanya bersih-bersih, bukan aturan keamanan. Agar GC tidak menghapus session
 *    yang masih berlaku, gc_maxlifetime ≥ batas idle, dan file session DelLearn disimpan di folder sendiri
 *    (SESSION_PATH) — folder bersama XAMPP (C:\xampp\tmp) juga dibersihkan aplikasi lain dengan batasnya sendiri.
 */
final class Session
{
    public const NAMA = 'DELLEARNSESSID';

    /** true setelah hancurkan(): sisa request tidak boleh membuat session baru. */
    private static bool $dihancurkan = false;

    /** Dimulai otomatis saat session pertama kali dipakai (endpoint tanpa session tidak membuat cookie). */
    public static function mulai(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = Request::koneksiHttps();   // termasuk HTTPS yang diakhiri proxy Vercel (TRUST_PROXY=1)
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        if (PHP_VERSION_ID < 80400) {
            // PHP 8.4+ menandai kedua pengaturan ini usang (deprecated → ditolak penangan galat aplikasi);
            // bawaan PHP 8.4+ sudah ID acak 128 bit dari CSPRNG.
            ini_set('session.sid_length', '48');
            ini_set('session.sid_bits_per_character', '6');
        }
        // GC tidak boleh menghapus session yang masih dalam batas idle (+ jeda 10 menit)
        ini_set('session.gc_maxlifetime', (string) (self::batasMenit() * 60 + 600));
        if (self::driver() === 'database') {
            // Container Vercel: session di MySQL agar login bertahan saat instance berganti/dimulai ulang
            session_set_save_handler(new SesiDatabase(db(), self::batasMenit() * 60 + 600), true);
        } else {
            session_save_path(self::folder());
        }
        session_name(self::NAMA);
        session_set_cookie_params([
            'lifetime' => 0,          // cookie hilang saat browser ditutup
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Batas waktu tidak aktif
        $batas = self::batasMenit() * 60;
        $terakhir = $_SESSION['_aktif'] ?? null;
        if (is_int($terakhir) && time() - $terakhir > $batas) {
            self::kosongkan();
            session_regenerate_id(true);
        }
        $_SESSION['_aktif'] = time();
    }

    public static function batasMenit(): int
    {
        $menit = (int) (dellearn_config()['SESSION_IDLE_MINUTES'] ?? 120);
        return $menit > 0 ? $menit : 120;
    }

    /**
     * file (bawaan, XAMPP) atau database (tabel sesi_php). Pada DEPLOY_SERVERLESS=1 file session akan hilang saat
     * instance berganti → ditolak tegas, bukan diam-diam membuat pengguna ter-logout.
     */
    public static function driver(): string
    {
        $c = dellearn_config();
        $driver = $c['SESSION_DRIVER'] === 'database' ? 'database' : 'file';
        if ($driver === 'file' && $c['DEPLOY_SERVERLESS'] === '1') {
            throw new \RuntimeException('DEPLOY_SERVERLESS=1 mewajibkan SESSION_DRIVER=database.');
        }
        return $driver;
    }

    /** Folder file session DelLearn (SESSION_PATH relatif terhadap backend/ atau absolut); dibuat bila belum ada. */
    public static function folder(): string
    {
        $c = (string) (dellearn_config()['SESSION_PATH'] ?? 'storage/sessions');
        $folder = preg_match('#^([A-Za-z]:)?[\\\\/]#', $c) ? $c : dirname(__DIR__, 2) . '/' . trim($c, '/\\');
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException('Folder session tidak dapat dibuat.');
        }
        return $folder;
    }

    public static function get(string $kunci): mixed
    {
        if (self::$dihancurkan) {
            return null;
        }
        self::mulai();
        return $_SESSION[$kunci] ?? null;
    }

    public static function set(string $kunci, mixed $nilai): void
    {
        if (self::$dihancurkan) {
            return;
        }
        self::mulai();
        $_SESSION[$kunci] = $nilai;
    }

    /**
     * Dipanggil setelah login berhasil: ID session baru, file session lama dihapus, isi session lama
     * (termasuk token CSRF sebelum login) dibuang — mencegah session fixation.
     */
    public static function regenerasi(): void
    {
        self::mulai();
        session_regenerate_id(true);
        $_SESSION = ['_aktif' => time()];
    }

    private static function kosongkan(): void
    {
        $_SESSION = [];
    }

    /** Logout: kosongkan data, hapus cookie (atribut sama dengan saat dibuat), hancurkan session di server. */
    public static function hancurkan(): void
    {
        self::mulai();
        self::kosongkan();
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
        session_destroy();
        self::$dihancurkan = true;
    }
}
