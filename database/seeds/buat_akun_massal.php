<?php
/**
 * Pembuatan 90 akun DelLearn sekaligus (1 Admin, 4 Pengajar, 85 Peserta) — M8 Tahap 6f.
 * Pola yang disetujui pemilik (docs/M8-ACCOUNT-CREATION-AUDIT.md):
 *   email    = namapengguna@dellearn.id   (namapengguna = nama profil: huruf kecil, tanpa spasi/karakter lain)
 *   password = password awal diberikan langsung kepada masing-masing pengguna dan wajib diganti saat login
 *              pertama. Aturannya tidak ditulis di repository: bagian rahasianya dibaca dari environment
 *              DELLEARN_AKHIRAN_PASSWORD_AWAL (hanya diketahui pemilik).
 *   username = NIS (peserta), kode pengajar (pengajar), "admin" (admin)
 *   Admin    = admin@dellearn.id / username admin / nama "Administrator DelLearn" (ADMIN_NAMA, ditetapkan pemilik)
 *
 * Mode (dari folder project):
 *   C:\xampp\php\php.exe database\seeds\buat_akun_massal.php                 → PERIKSA (bawaan, hanya membaca)
 *   C:\xampp\php\php.exe database\seeds\buat_akun_massal.php --verifikasi    → periksa hasil setelah dibuat (hanya membaca)
 *   C:\xampp\php\php.exe database\seeds\buat_akun_massal.php --execute       → BUAT akun (satu transaksi)
 *   (--admin-nama="..." opsional sebagai konfirmasi; harus sama persis dengan ADMIN_NAMA, bila berbeda ditolak)
 *
 * Pengaman:
 *   - Database utama (dellearn_db) DIKUNCI: --execute ditolak selama EKSEKUSI_DB_UTAMA_DIIZINKAN = false
 *     (diperiksa dua kali: nama di konfigurasi sebelum koneksi, dan DATABASE() setelah koneksi; tidak peka huruf).
 *     Database lain (salinan uji) boleh, lewat environment DB_NAME/DB_USER/DB_PASS (backend/.env tidak diubah).
 *   - Bentrok email/username, nama yang perlu transliterasi, password awal < 8 karakter, jumlah profil ≠ 85/4,
 *     profil yang sudah punya akun, atau akun sebagian sudah ada → TIDAK ada yang dibuat (laporkan dulu).
 *   - Dijalankan ulang setelah lengkap → tidak membuat apa pun (exit 0). Keadaan sebagian → ditolak.
 *   - Satu transaksi; sebelum COMMIT diperiksa: 90 akun, hash bcrypt cocok, wajib_ganti_password = 1,
 *     profil terhubung ke ID yang benar, dan isi profil (termasuk updated_at) tidak berubah sedikit pun.
 *   - Password & email TIDAK pernah dicetak; laporan hanya berisi jumlah dan ID. Tidak ada file kredensial.
 * Kode keluar: 0 berhasil/siap, 1 ada masalah, 2 argumen salah, 3 ditolak pengaman, 4 proses lain sedang berjalan.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

/** Ubah menjadi true HANYA setelah pemilik menyetujui pembuatan akun pada database utama; kembalikan ke false sesudahnya. */
const EKSEKUSI_DB_UTAMA_DIIZINKAN = false;
const DB_UTAMA = 'dellearn_db';
const JUMLAH_PESERTA = 85;
const JUMLAH_PENGAJAR = 4;
const DOMAIN = 'dellearn.id';
const ADMIN_LOKAL = 'admin';
const ADMIN_USERNAME = 'admin';
const ADMIN_NAMA = 'Administrator DelLearn';      // ditetapkan pemilik (Tahap 6f, validasi akhir)
/**
 * Email login yang bagian lokalnya berbeda dari email profil, DISETUJUI pemilik (email profil tetap, tidak diubah).
 * Rencana pola harus menghasilkan email yang sama persis; bila tidak, eksekusi dibatalkan.
 */
const EMAIL_LOGIN_DISETUJUI = [
    'pengajar#2' => ['email' => 'rinawulandari@dellearn.id', 'username' => 'pgj-002', 'emailProfil' => 'rina.w@dellearn.id'],   // Rina Wulandari
];
const POLA_USERNAME = '/^[a-z0-9._-]{3,50}$/';   // sama dengan AuthController / buat_akun.php

require __DIR__ . '/../../backend/config/database.php';
require_once __DIR__ . '/../../backend/src/Core/Masukan.php';

$opsi = getopt('', ['execute', 'verifikasi', 'admin-nama:']);
$execute = array_key_exists('execute', $opsi);
$verifikasi = array_key_exists('verifikasi', $opsi);
$adminNama = isset($opsi['admin-nama']) ? trim((string) preg_replace('/\s+/u', ' ', (string) $opsi['admin-nama'])) : null;
if ($execute && $verifikasi) {
    fwrite(STDERR, "Pilih salah satu: --execute atau --verifikasi.\n");
    exit(2);
}
$mode = $execute ? 'EXECUTE' : ($verifikasi ? 'VERIFIKASI' : 'PERIKSA');
$dbName = dellearn_config()['DB_NAME'];
// Nama database MariaDB di Windows tidak peka huruf besar/kecil (lower_case_table_names=1) → bandingkan huruf kecil + trim
$dbUtama = static fn (?string $n): bool => strtolower(trim((string) $n)) === DB_UTAMA;
// Pengaman database utama: ditolak SEBELUM koneksi database dibuka
if ($execute && $dbUtama($dbName) && !EKSEKUSI_DB_UTAMA_DIIZINKAN) {
    fwrite(STDERR, "DITOLAK: pembuatan akun pada database utama dikunci (EKSEKUSI_DB_UTAMA_DIIZINKAN = false).\n");
    exit(3);
}

// Bagian rahasia password awal: hanya dari environment, tidak pernah ditulis di file atau dicetak
$akhiranPassword = getenv('DELLEARN_AKHIRAN_PASSWORD_AWAL');
if (!is_string($akhiranPassword) || $akhiranPassword === '') {
    fwrite(STDERR, "Environment DELLEARN_AKHIRAN_PASSWORD_AWAL belum diisi (nilainya hanya diketahui pemilik).\n");
    exit(2);
}
$passwordAwal = static fn (string $lokal): string => $lokal . $akhiranPassword;

$masalah = [];   // menghalangi eksekusi
$catatan = [];   // informasi untuk pemilik (tidak menghalangi)
$tulis = static fn (string $s) => fwrite(STDOUT, $s . "\n");

/** namapengguna dari nama profil. null = perlu keputusan pemilik (huruf non-ASCII, tidak ditebak). */
function lokalDariNama(string $nama): ?string
{
    if (preg_match('/[^\x20-\x7E]/', $nama)) {
        return null;
    }
    $lokal = (string) preg_replace('/[^a-z0-9]/', '', strtolower($nama));
    return $lokal !== '' ? $lokal : null;
}

try {
    $pdo = db();
    // Pengaman kedua: database yang BENAR-BENAR terhubung (bukan hanya nama di konfigurasi)
    $dbTerhubung = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($execute && $dbUtama($dbTerhubung) && !EKSEKUSI_DB_UTAMA_DIIZINKAN) {
        fwrite(STDERR, "DITOLAK: pembuatan akun pada database utama dikunci (EKSEKUSI_DB_UTAMA_DIIZINKAN = false).\n");
        exit(3);
    }
    $tulis("DelLearn — pembuatan akun massal | mode {$mode} | database " . ($dbUtama($dbTerhubung) ? 'UTAMA' : 'salinan uji'));

    // ---------- 0. Struktur yang dibutuhkan (perubahan 003) ----------
    $adaKolom = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'users' AND column_name = 'wajib_ganti_password'")->fetchColumn() === 1;
    if (!$adaKolom) {
        fwrite(STDERR, "Kolom users.wajib_ganti_password belum ada. Jalankan perubahan 003 terlebih dahulu.\n");
        exit(3);
    }

    // ---------- 1. Rencana akun dari tabel profil ----------
    $profil = [
        'pengajar' => $pdo->query('SELECT * FROM pengajar WHERE deleted_at IS NULL ORDER BY id')->fetchAll(),
        'peserta'  => $pdo->query('SELECT * FROM peserta WHERE deleted_at IS NULL ORDER BY id')->fetchAll(),
    ];
    if (count($profil['peserta']) !== JUMLAH_PESERTA || count($profil['pengajar']) !== JUMLAH_PENGAJAR) {
        $masalah[] = sprintf('Jumlah profil %d peserta / %d pengajar, diharapkan %d / %d.', count($profil['peserta']),
            count($profil['pengajar']), JUMLAH_PESERTA, JUMLAH_PENGAJAR);
    }

    $rencana = [];   // daftar akun: role, profil_id, lokal, email, username, nama
    // Nama Admin sudah ditetapkan (ADMIN_NAMA). --admin-nama hanya boleh sebagai konfirmasi dan harus sama persis.
    if ($adminNama !== null && $adminNama !== ADMIN_NAMA) {
        fwrite(STDERR, '--admin-nama berbeda dari nama Admin yang ditetapkan ("' . ADMIN_NAMA . "\"). Tidak ada yang dibuat.\n");
        exit(2);
    }
    $rencana[] = ['role' => 'admin', 'profil_id' => null, 'lokal' => ADMIN_LOKAL, 'username' => ADMIN_USERNAME, 'nama' => ADMIN_NAMA];
    foreach (['pengajar' => 'kode', 'peserta' => 'nis'] as $role => $kolomUsername) {
        foreach ($profil[$role] as $p) {
            $id = (int) $p['id'];
            $lokal = lokalDariNama((string) $p['nama']);
            if ($lokal === null) {
                $masalah[] = "{$role} #{$id}: nama memuat huruf non-ASCII atau tidak menghasilkan identitas; perlu keputusan pemilik.";
                continue;
            }
            $username = strtolower(trim((string) $p[$kolomUsername]));
            if (!preg_match(POLA_USERNAME, $username)) {
                $masalah[] = "{$role} #{$id}: {$kolomUsername} tidak memenuhi aturan ID Pengguna.";
            }
            $nama = (string) $p['nama'];
            if (mb_strlen($nama) < 3 || mb_strlen($nama) > 100 || !\DelLearn\Core\Masukan::namaOrangSah($nama)) {
                $masalah[] = "{$role} #{$id}: nama profil tidak memenuhi aturan nama akun.";
            }
            if ($p['status'] !== 'Aktif') {
                $catatan[] = "{$role} #{$id}: profil berstatus {$p['status']} (akun dibuat, tetapi tidak dapat login sampai profil Aktif).";
            }
            $setuju = EMAIL_LOGIN_DISETUJUI["{$role}#{$id}"] ?? null;
            if ($setuju !== null) {
                if ($setuju['email'] !== $lokal . '@' . DOMAIN || $setuju['username'] !== $username || $setuju['emailProfil'] !== strtolower((string) $p['email'])) {
                    $masalah[] = "{$role} #{$id}: pemetaan email login yang disetujui tidak cocok dengan data profil sekarang; periksa manual.";
                } else {
                    $catatan[] = "{$role} #{$id}: email login mengikuti pola nama (DISETUJUI pemilik, cocok dengan pemetaan yang disetujui); email profil tetap, tidak diubah.";
                }
            } elseif (str_replace('.', '', strtolower(strstr((string) $p['email'], '@', true) ?: '')) !== $lokal) {
                $masalah[] = "{$role} #{$id}: email login pola berbeda dari email profil dan belum disetujui pemilik.";
            }
            $rencana[] = ['role' => $role, 'profil_id' => $id, 'lokal' => $lokal, 'username' => $username, 'nama' => $nama];
        }
    }
    foreach ($rencana as &$r) {
        $r['email'] = $r['lokal'] . '@' . DOMAIN;
        $panjang = strlen($passwordAwal($r['lokal']));
        if ($panjang < 8 || $panjang > 72) {
            $masalah[] = "{$r['role']} " . ($r['profil_id'] !== null ? "#{$r['profil_id']}" : '') . ": password awal pola {$panjang} karakter (harus 8–72).";
        }
        if (strlen($r['email']) > 191 || !filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
            $masalah[] = "{$r['role']} " . ($r['profil_id'] !== null ? "#{$r['profil_id']}" : '') . ': email pola tidak valid.';
        }
    }
    unset($r);

    // Bentrok di dalam rencana (email & username) — dilaporkan dengan ID, tanpa menebak pengganti
    foreach (['email', 'username'] as $kolom) {
        $kelompok = [];
        foreach ($rencana as $r) {
            $kelompok[$r[$kolom]][] = $r['role'] . ($r['profil_id'] !== null ? " #{$r['profil_id']}" : '');
        }
        foreach ($kelompok as $daftar) {
            if (count($daftar) > 1) {
                $masalah[] = "Bentrok {$kolom} di antara: " . implode(', ', $daftar) . '. Tidak dibuat otomatis; perlu keputusan pemilik.';
            }
        }
    }

    // ---------- 2. Keadaan users saat ini ----------
    $cariUser = $pdo->prepare('SELECT id, email, username, role, nama, deleted_at, wajib_ganti_password, password_hash FROM users
        WHERE email = :e OR (username IS NOT NULL AND username = :u)');
    $profilTerhubung = 0;
    $sudahAda = [];      // rencana yang akunnya sudah ada & cocok
    $bentrokDb = [];
    foreach ($rencana as $i => $r) {
        $cariUser->execute(['e' => $r['email'], 'u' => $r['username']]);
        $ada = $cariUser->fetchAll();
        if (!$ada) {
            continue;
        }
        $cocok = count($ada) === 1 && $ada[0]['email'] === $r['email'] && $ada[0]['username'] === $r['username']
            && $ada[0]['role'] === $r['role'] && $ada[0]['deleted_at'] === null;
        if ($cocok && $r['profil_id'] !== null) {
            $st = $pdo->prepare("SELECT user_id FROM {$r['role']} WHERE id = ?");
            $st->execute([$r['profil_id']]);
            $cocok = (int) $st->fetchColumn() === (int) $ada[0]['id'];
        }
        if ($cocok) {
            $sudahAda[$i] = $ada[0];
        } else {
            $bentrokDb[] = $r['role'] . ($r['profil_id'] !== null ? " #{$r['profil_id']}" : '');
        }
    }
    foreach ($profil as $role => $daftar) {
        foreach ($daftar as $p) {
            $profilTerhubung += (int) ($p['user_id'] !== null);
        }
    }
    $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($bentrokDb) {
        $masalah[] = 'Email/username pola sudah dipakai akun lain (atau akun tidak terhubung ke profil yang benar): '
            . implode(', ', $bentrokDb) . '.';
    }
    $keadaan = match (true) {
        count($sudahAda) === 0 && $profilTerhubung === 0 => 'KOSONG',
        count($sudahAda) === count($rencana) && $profilTerhubung === count($rencana) - 1 => 'LENGKAP',
        default => 'SEBAGIAN',
    };
    if ($keadaan === 'SEBAGIAN' && !$verifikasi) {
        $masalah[] = sprintf('Keadaan sebagian: %d dari %d akun pola sudah ada, %d profil sudah terhubung. Tidak ada yang dibuat; periksa manual.',
            count($sudahAda), count($rencana), $profilTerhubung);
    }

    $hitungRole = array_count_values(array_column($rencana, 'role'));
    $tulis(sprintf('Rencana: %d akun (admin %d, pengajar %d, peserta %d) | users sekarang: %d | profil sudah terhubung: %d | keadaan: %s',
        count($rencana), $hitungRole['admin'] ?? 0, $hitungRole['pengajar'] ?? 0, $hitungRole['peserta'] ?? 0, $totalUsers, $profilTerhubung, $keadaan));
    $tulis('Email & username unik di dalam rencana: ' . (count(array_unique(array_column($rencana, 'email'))) === count($rencana)
        && count(array_unique(array_column($rencana, 'username'))) === count($rencana) ? 'ya' : 'TIDAK')
        . sprintf(' (duplikat email %d, duplikat username %d, bentrok dengan akun yang ada %d)',
            count($rencana) - count(array_unique(array_column($rencana, 'email'))),
            count($rencana) - count(array_unique(array_column($rencana, 'username'))), count($bentrokDb)));
    $tulis('Admin: nama "' . ADMIN_NAMA . '", username ' . ADMIN_USERNAME . '; semua akun wajib ganti password saat login pertama.');

    // ---------- 3. VERIFIKASI (setelah dibuat) ----------
    if ($verifikasi) {
        $hasil = ['akun_ada' => count($sudahAda), 'wajib_ganti_aktif' => 0, 'masih_password_awal' => 0, 'hash_bcrypt' => 0];
        foreach ($sudahAda as $i => $u) {
            $hasil['wajib_ganti_aktif'] += (int) $u['wajib_ganti_password'];
            $hasil['hash_bcrypt'] += (int) (password_get_info($u['password_hash'])['algoName'] === 'bcrypt');
            $hasil['masih_password_awal'] += (int) password_verify($passwordAwal($rencana[$i]['lokal']), $u['password_hash']);
        }
        $tulis('Verifikasi: ' . json_encode($hasil));
        $ok = $keadaan === 'LENGKAP' && !$masalah && $hasil['hash_bcrypt'] === count($rencana);
        foreach ($masalah as $m) {
            $tulis("MASALAH: {$m}");
        }
        $tulis($ok ? 'HASIL: 90 akun lengkap dan terhubung dengan benar.' : 'HASIL: belum lengkap / ada masalah.');
        exit($ok ? 0 : 1);
    }

    foreach ($catatan as $c) {
        $tulis("CATATAN: {$c}");
    }
    foreach ($masalah as $m) {
        $tulis("MASALAH: {$m}");
    }

    // ---------- 4. PERIKSA ----------
    if (!$execute) {
        if ($keadaan === 'LENGKAP' && !$masalah) {
            $tulis('HASIL: semua akun sudah dibuat sebelumnya; --execute tidak akan mengubah apa pun.');
            exit(0);
        }
        $tulis($masalah ? 'HASIL: TIDAK SIAP — selesaikan masalah di atas dulu.' : 'HASIL: SIAP dibuat (belum ada yang ditulis).');
        exit($masalah ? 1 : 0);
    }

    // ---------- 5. EXECUTE ----------
    if ($masalah) {
        $tulis('HASIL: DIBATALKAN — tidak ada yang ditulis.');
        exit(1);
    }
    if ($keadaan === 'LENGKAP') {
        $tulis('HASIL: semua akun sudah ada; tidak ada yang dibuat (aman dijalankan ulang).');
        exit(0);
    }
    if ((int) $pdo->query("SELECT GET_LOCK('dellearn_buat_akun_massal', 0)")->fetchColumn() !== 1) {
        fwrite(STDERR, "Proses pembuatan akun lain sedang berjalan.\n");
        exit(4);
    }

    $pdo->beginTransaction();
    // Kunci & potret isi profil sebelum dihubungkan (dibandingkan lagi sebelum COMMIT)
    $potret = static function (PDO $pdo, bool $kunci): array {
        $hasil = [];
        foreach (['pengajar', 'peserta'] as $t) {
            foreach ($pdo->query("SELECT * FROM {$t} ORDER BY id" . ($kunci ? ' FOR UPDATE' : ''))->fetchAll() as $b) {
                unset($b['user_id']);
                $hasil["{$t}#{$b['id']}"] = $b;
            }
        }
        return $hasil;
    };
    $sebelum = $potret($pdo, true);
    $insert = $pdo->prepare('INSERT INTO users (username, email, password_hash, role, nama, status, wajib_ganti_password)
        VALUES (:username, :email, :hash, :role, :nama, \'Aktif\', 1)');
    $dibuat = [];
    foreach ($rencana as $r) {
        $insert->execute(['username' => $r['username'], 'email' => $r['email'], 'hash' => password_hash($passwordAwal($r['lokal']), PASSWORD_DEFAULT),
            'role' => $r['role'], 'nama' => $r['nama']]);
        $userId = (int) $pdo->lastInsertId();
        if ($r['profil_id'] !== null) {
            $st = $pdo->prepare("UPDATE {$r['role']} SET user_id = :user, updated_at = updated_at
                WHERE id = :id AND user_id IS NULL AND deleted_at IS NULL");
            $st->execute(['user' => $userId, 'id' => $r['profil_id']]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException("{$r['role']} #{$r['profil_id']} tidak dapat dihubungkan (sudah punya akun / terhapus).");
            }
        }
        $dibuat[] = ['user_id' => $userId] + $r;
    }

    // Verifikasi di dalam transaksi, sebelum COMMIT
    $galat = [];
    if (count($dibuat) !== JUMLAH_PESERTA + JUMLAH_PENGAJAR + 1) {
        $galat[] = 'jumlah akun dibuat ' . count($dibuat);
    }
    $baca = $pdo->prepare('SELECT u.email, u.username, u.role, u.nama, u.status, u.wajib_ganti_password, u.password_hash,
            pg.id AS pengajar_id, ps.id AS peserta_id
        FROM users u LEFT JOIN pengajar pg ON pg.user_id = u.id LEFT JOIN peserta ps ON ps.user_id = u.id WHERE u.id = ?');
    foreach ($dibuat as $d) {
        $baca->execute([$d['user_id']]);
        $u = $baca->fetch();
        $profilId = $d['role'] === 'pengajar' ? $u['pengajar_id'] : ($d['role'] === 'peserta' ? $u['peserta_id'] : null);
        $ok = $u && $u['email'] === $d['email'] && $u['username'] === $d['username'] && $u['role'] === $d['role'] && $u['nama'] === $d['nama']
            && $u['status'] === 'Aktif' && (int) $u['wajib_ganti_password'] === 1
            && password_get_info($u['password_hash'])['algoName'] === 'bcrypt' && password_verify($passwordAwal($d['lokal']), $u['password_hash'])
            && ($d['profil_id'] === null ? $u['pengajar_id'] === null && $u['peserta_id'] === null : (int) $profilId === $d['profil_id']);
        if (!$ok) {
            $galat[] = "akun {$d['role']}" . ($d['profil_id'] !== null ? " #{$d['profil_id']}" : '') . ' tidak sesuai';
        }
    }
    $sesudah = $potret($pdo, false);
    if ($sesudah !== $sebelum) {
        $galat[] = 'isi profil pengajar/peserta berubah (termasuk updated_at)';
    }
    if ($galat) {
        $pdo->rollBack();
        fwrite(STDERR, "DIBATALKAN (ROLLBACK, tidak ada yang tersimpan): " . implode('; ', $galat) . "\n");
        exit(1);
    }
    $pdo->commit();
    $pdo->query("SELECT RELEASE_LOCK('dellearn_buat_akun_massal')");
    $hitung = array_count_values(array_column($dibuat, 'role'));
    $tulis(sprintf('HASIL: %d akun dibuat (admin %d, pengajar %d, peserta %d); semua wajib ganti password; profil tidak berubah.',
        count($dibuat), $hitung['admin'] ?? 0, $hitung['pengajar'] ?? 0, $hitung['peserta'] ?? 0));
    exit(0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Pesan PDO dapat memuat nilai baris (mis. email pada "Duplicate entry"): tidak dicetak apa adanya
    $pesan = $e instanceof PDOException
        ? (str_contains($e->getMessage(), 'Duplicate') ? 'email atau username sudah dipakai akun lain' : 'kesalahan database (kode ' . ($e->errorInfo[1] ?? '?') . ')')
        : $e->getMessage();
    fwrite(STDERR, "GAGAL (ROLLBACK, tidak ada yang tersimpan): {$pesan}\n");
    exit(1);
}
