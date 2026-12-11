<?php
/**
 * Bootstrap backend: konfigurasi PHP yang aman, autoload kelas DelLearn\*, dan koneksi database.
 * Dipakai oleh public/index.php.
 */

declare(strict_types=1);

// Kesalahan tidak pernah tampil ke pengguna (dicatat di log server); respons selalu JSON.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('expose_php', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../config/database.php';

// Autoload PSR-4: DelLearn\Core\Router → src/Core/Router.php
spl_autoload_register(static function (string $kelas): void {
    $awalan = 'DelLearn\\';
    if (!str_starts_with($kelas, $awalan)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($kelas, strlen($awalan))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Warning/notice PHP diperlakukan sebagai kesalahan → ditangani penangan pusat (500), bukan bocor ke output
set_error_handler(static function (int $level, string $pesan, string $file, int $baris): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    throw new ErrorException($pesan, 0, $level, $file, $baris);
});

date_default_timezone_set(dellearn_config()['APP_TIMEZONE']);
