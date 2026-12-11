<?php
/**
 * Cek koneksi PHP (PDO) ke dellearn_db. Hanya membaca — tidak mengubah data.
 *
 * Jalankan:  C:\xampp\php\php.exe backend\tests\cek_koneksi.php
 * Keluaran tidak menampilkan password.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

require __DIR__ . '/../config/database.php';

try {
    $pdo = db();
    $info = $pdo->query('SELECT VERSION() AS versi, DATABASE() AS db, CURRENT_USER() AS user_db, NOW() AS waktu_server, @@character_set_connection AS charset')->fetch();
    $tabel = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn();
    $view = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'VIEW'")->fetchColumn();
    $mapel = $pdo->query('SELECT COUNT(*) FROM mata_pelajaran')->fetchColumn();

    $stmt = $pdo->prepare('SELECT nama FROM mata_pelajaran WHERE kode = :kode');
    $stmt->execute(['kode' => 'M']);

    echo "KONEKSI BERHASIL\n";
    printf("  Server     : %s\n", $info['versi']);
    printf("  Database   : %s\n", $info['db']);
    printf("  User       : %s\n", $info['user_db']);
    printf("  Charset    : %s\n", $info['charset']);
    printf("  Waktu DB   : %s (PHP: %s)\n", $info['waktu_server'], date('Y-m-d H:i:s'));
    printf("  Tabel/View : %d / %d\n", $tabel, $view);
    printf("  Mapel      : %d (prepared statement kode M → %s)\n", $mapel, $stmt->fetchColumn() ?: '-');
    exit(0);
} catch (Throwable $e) {
    echo 'KONEKSI GAGAL: ' . $e->getMessage() . "\n";
    exit(1);
}
