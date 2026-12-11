<?php
/**
 * Membuat akun login DelLearn (Admin / Pengajar / Peserta) dengan password_hash().
 * Password TIDAK ditulis di file mana pun: dibaca dari environment DELLEARN_PASSWORD atau diketik saat diminta.
 *
 * Contoh (dari folder project):
 *   C:\xampp\php\php.exe database\seeds\buat_akun.php --role=admin --email=admin@dellearn.id --nama="Administrator DelLearn" --username=admin
 *   C:\xampp\php\php.exe database\seeds\buat_akun.php --role=pengajar --email=pengajar@dellearn.id --nama="Andi Saputra" --pengajar-id=1
 *   C:\xampp\php\php.exe database\seeds\buat_akun.php --role=peserta --email=peserta@dellearn.id --nama="Seftia Della" --peserta-id=1
 * Tambahkan --dry-run untuk mencoba tanpa menyimpan (transaksi di-rollback).
 * Akun baru dibuat dengan wajib_ganti_password = 1 (harus mengganti password saat login pertama).
 * Untuk 90 akun sekaligus (pola email/password yang disetujui) gunakan buat_akun_massal.php.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

require __DIR__ . '/../../backend/config/database.php';
require_once __DIR__ . '/../../backend/src/Core/Masukan.php';   // aturan nama orang yang sama dengan API

$opsi = getopt('', ['role:', 'email:', 'nama:', 'username::', 'pengajar-id::', 'peserta-id::', 'dry-run']);
$role = $opsi['role'] ?? '';
$email = strtolower(trim((string) ($opsi['email'] ?? '')));
$nama = trim((string) ($opsi['nama'] ?? ''));
$username = isset($opsi['username']) && $opsi['username'] !== false ? strtolower(trim((string) $opsi['username'])) : null;
$pengajarId = isset($opsi['pengajar-id']) ? (int) $opsi['pengajar-id'] : null;
$pesertaId = isset($opsi['peserta-id']) ? (int) $opsi['peserta-id'] : null;
$dryRun = array_key_exists('dry-run', $opsi);

$err = [];
if (!in_array($role, ['admin', 'pengajar', 'peserta'], true)) {
    $err[] = '--role harus admin, pengajar, atau peserta';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $err[] = '--email tidak valid';
}
$nama = (string) preg_replace('/\s+/u', ' ', $nama);
if (mb_strlen($nama) < 3) {
    $err[] = '--nama minimal 3 karakter';
} elseif (mb_strlen($nama) > 100) {
    $err[] = '--nama maksimal 100 karakter';
} elseif (!\DelLearn\Core\Masukan::namaOrangSah($nama)) {
    $err[] = '--nama: ' . \DelLearn\Core\Masukan::PESAN_NAMA_ORANG;
}
if (mb_strlen($email) > 191) {
    $err[] = '--email maksimal 191 karakter';
}
// Sama dengan aturan ID Pengguna di form login (AuthController)
if ($username !== null && !preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
    $err[] = '--username 3–50 karakter: huruf kecil, angka, titik, garis bawah, atau tanda hubung';
}
if ($role === 'pengajar' && !$pengajarId) {
    $err[] = 'akun pengajar wajib --pengajar-id (ID di tabel pengajar)';
}
if ($role === 'peserta' && !$pesertaId) {
    $err[] = 'akun peserta wajib --peserta-id (ID di tabel peserta)';
}
if ($err) {
    fwrite(STDERR, "Galat:\n  - " . implode("\n  - ", $err) . "\n");
    exit(2);
}

$password = getenv('DELLEARN_PASSWORD');
if ($password === false || $password === '') {
    fwrite(STDOUT, 'Password (min. 8 karakter): ');
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
if (strlen($password) < 8) {
    fwrite(STDERR, "Password minimal 8 karakter.\n");
    exit(2);
}
// bcrypt (PASSWORD_DEFAULT) hanya memakai 72 byte pertama: password lebih panjang ditolak agar tidak terpotong diam-diam
if (strlen($password) > 72) {
    fwrite(STDERR, "Password maksimal 72 byte (karakter non-ASCII dihitung lebih dari 1 byte).\n");
    exit(2);
}

try {
    $pdo = db();
    $pdo->beginTransaction();
    // Akun baru wajib mengganti password saat login pertama (perubahan 003)
    $st = $pdo->prepare('INSERT INTO users (username, email, password_hash, role, nama, wajib_ganti_password) VALUES (:username, :email, :hash, :role, :nama, 1)');
    $st->execute(['username' => $username, 'email' => $email, 'hash' => password_hash($password, PASSWORD_DEFAULT), 'role' => $role, 'nama' => $nama]);
    $userId = (int) $pdo->lastInsertId();

    if ($role !== 'admin') {
        $tabel = $role === 'pengajar' ? 'pengajar' : 'peserta';
        $idProfil = $role === 'pengajar' ? $pengajarId : $pesertaId;
        // updated_at = updated_at: menghubungkan akun tidak dianggap mengubah data profil
        $st = $pdo->prepare("UPDATE {$tabel} SET user_id = :user, updated_at = updated_at WHERE id = :id AND user_id IS NULL AND deleted_at IS NULL");
        $st->execute(['user' => $userId, 'id' => $idProfil]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException("{$tabel} #{$idProfil} tidak ditemukan atau sudah punya akun.");
        }
    }

    $hash = $pdo->query("SELECT password_hash FROM users WHERE id = {$userId}")->fetchColumn();
    $cocok = password_verify($password, (string) $hash);
    if ($dryRun) {
        $pdo->rollBack();
        echo "DRY-RUN: akun dapat dibuat (user #{$userId}, role {$role}); hash diverifikasi: " . ($cocok ? 'ya' : 'TIDAK') . ". Tidak ada yang disimpan.\n";
    } else {
        $pdo->commit();
        echo "Akun dibuat: user #{$userId} ({$role}) {$email}. Password disimpan sebagai hash.\n";
    }
    exit($cocok ? 0 : 1);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pesan = $e instanceof PDOException && str_contains($e->getMessage(), 'Duplicate') ? 'Email atau username sudah dipakai akun lain.' : $e->getMessage();
    fwrite(STDERR, "Gagal: {$pesan}\n");
    exit(1);
}
