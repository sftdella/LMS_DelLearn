<?php
/**
 * DelLearn — koneksi database (PDO, MySQL/MariaDB).
 *
 * Konfigurasi diambil dari environment variable atau file backend/.env
 * (lihat backend/.env.example). Kredensial TIDAK ditulis di file ini.
 *
 * Pemakaian:
 *   require __DIR__ . '/../config/database.php';
 *   $pdo = db();
 *   $stmt = $pdo->prepare('SELECT * FROM kelas WHERE id = :id');
 *   $stmt->execute(['id' => $id]);
 *
 * Aturan:
 *   - Selalu gunakan prepared statement (prepare + execute) untuk data dari pengguna.
 *   - Proses yang mengubah beberapa tabel sekaligus dibungkus transaksi:
 *       db_transaksi(function (PDO $pdo) { ... });
 */

declare(strict_types=1);

/**
 * Konfigurasi aplikasi: nilai environment variable mengalahkan isi backend/.env.
 *
 * @return array<string, string>
 */
function dellearn_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $bawaan = [
        'APP_ENV'      => 'production',
        'APP_TIMEZONE' => 'Asia/Jakarta',
        'DB_HOST'      => '127.0.0.1',
        'DB_PORT'      => '3306',
        'DB_NAME'      => 'dellearn_db',
        'DB_USER'      => '',
        'DB_PASS'      => '',
        'DB_CHARSET'   => 'utf8mb4',
        'STORAGE_PATH' => 'storage/uploads',
        'SESSION_IDLE_MINUTES' => '120',
        'SESSION_PATH' => 'storage/sessions',
        // Pembatas login gagal (T-1). Bawaan aman; boleh diubah lewat environment/.env bila perlu.
        'LOGIN_BATAS_AKUN'    => '5',    // gagal per akun / identitas dalam satu jendela → dikunci
        'LOGIN_BATAS_IP'      => '50',   // gagal per alamat IP dalam satu jendela → dikunci (longgar: satu jaringan sekolah)
        'LOGIN_JENDELA_MENIT' => '15',
        'LOGIN_KUNCI_MENIT'   => '15',
        // Deployment serverless/container (Vercel). Bawaan = perilaku XAMPP lama (file lokal).
        'DEPLOY_SERVERLESS'   => '0',      // 1 = filesystem container tidak permanen → wajib session database, Blob, kunci dari env
        'SESSION_DRIVER'      => 'file',   // file | database (tabel sesi_php)
        'STORAGE_DRIVER'      => 'lokal',  // lokal | blob (Vercel Blob privat)
        'BLOB_READ_WRITE_TOKEN' => '',
        'BLOB_PREFIX'         => 'uploads',
        'BLOB_API_VERSION'    => '13',
        'KUNCI_PENGERJAAN'    => '',       // 64+ karakter hex; kosong = file storage/rahasia/kunci_pengerjaan.key
        'TRUST_PROXY'         => '0',      // 1 = percayai X-Forwarded-Proto / X-Real-IP dari proxy (Vercel)
        'DB_SSL_CA'           => '',       // path sertifikat CA database online (absolut atau relatif terhadap backend/)
    ];

    $dariFile = [];
    $envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
    if (is_readable($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $baris) {
            $baris = trim($baris);
            if ($baris === '' || $baris[0] === '#' || strpos($baris, '=') === false) {
                continue;
            }
            [$kunci, $nilai] = array_map('trim', explode('=', $baris, 2));
            // Hapus tanda kutip pembungkus ("..." atau '...')
            if (strlen($nilai) >= 2 && ($nilai[0] === '"' || $nilai[0] === "'") && substr($nilai, -1) === $nilai[0]) {
                $nilai = substr($nilai, 1, -1);
            }
            $dariFile[$kunci] = $nilai;
        }
    }

    $config = [];
    foreach ($bawaan as $kunci => $nilai) {
        $env = getenv($kunci);
        $config[$kunci] = $env !== false ? $env : ($dariFile[$kunci] ?? $nilai);
    }
    return $config;
}

/**
 * Koneksi PDO tunggal (dibuat sekali per request).
 *
 * @throws RuntimeException bila koneksi gagal (pesan umum; rincian hanya ke log server)
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $c = dellearn_config();
    date_default_timezone_set($c['APP_TIMEZONE']);

    if ($c['DB_USER'] === '') {
        throw new RuntimeException('Konfigurasi database belum diisi. Salin backend/.env.example menjadi backend/.env.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $c['DB_HOST'],
        (int) $c['DB_PORT'],
        $c['DB_NAME'],
        $c['DB_CHARSET']
    );

    // Selisih zona waktu PHP (mis. +07:00) agar NOW() MySQL = waktu lokal aplikasi
    $offset = (new DateTimeImmutable('now'))->format('P');

    // PHP 8.4+: Pdo\Mysql::ATTR_*; PDO::MYSQL_ATTR_* usang (deprecated) sejak PHP 8.5
    $mysql = static fn (string $n): int => defined("Pdo\\Mysql::ATTR_{$n}") ? constant("Pdo\\Mysql::ATTR_{$n}") : constant("PDO::MYSQL_ATTR_{$n}");
    $opsi = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,   // prepared statement asli di server
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        $mysql('INIT_COMMAND')       => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '{$offset}'",
    ];
    // Database online: koneksi TLS dengan verifikasi sertifikat server (CA dari penyedia database)
    if ($c['DB_SSL_CA'] !== '') {
        $ca = preg_match('#^([A-Za-z]:)?[\\\\/]#', $c['DB_SSL_CA']) ? $c['DB_SSL_CA'] : dirname(__DIR__) . '/' . ltrim($c['DB_SSL_CA'], '/\\');
        if (!is_readable($ca)) {
            throw new RuntimeException('Sertifikat CA database (DB_SSL_CA) tidak ditemukan.');
        }
        $opsi[$mysql('SSL_CA')] = $ca;
        $opsi[$mysql('SSL_VERIFY_SERVER_CERT')] = true;
    }

    try {
        $pdo = new PDO($dsn, $c['DB_USER'], $c['DB_PASS'], $opsi);
    } catch (PDOException $e) {
        // Jangan bocorkan host/user/password ke pengguna; rincian ke log server saja
        error_log('[DelLearn] Koneksi database gagal: ' . $e->getMessage());
        throw new RuntimeException('Tidak dapat terhubung ke database.', 0, $e);
    }

    return $pdo;
}

/**
 * Jalankan $kerja di dalam transaksi. Commit bila sukses, rollback bila ada exception.
 *
 * @template T
 * @param callable(PDO): T $kerja
 * @return T
 */
function db_transaksi(callable $kerja)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $hasil = $kerja($pdo);
        $pdo->commit();
        return $hasil;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
