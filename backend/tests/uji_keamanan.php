<?php
/**
 * Uji keamanan lanjutan (hardening M2): akses file lewat Apache (PATH_INFO, manipulasi path, .git/.claude),
 * perbedaan waktu respons login, session idle timeout, dan garbage collection session.
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_keamanan.php
 *   C:\xampp\php\php.exe backend\tests\uji_keamanan.php --apache=http://localhost/dellearn
 *
 * --apache=URL  : URL root project di Apache (Alias /dellearn). Tanpa opsi ini, uji akses file DILEWATI
 *                 (server PHP bawaan tidak membaca .htaccess) dan dilaporkan sebagai DILEWATI, bukan lulus.
 * Uji idle timeout menunggu ±2,5 menit. Akun uji sementara (@uji.invalid) dihapus di akhir.
 */

declare(strict_types=1);

require __DIR__ . '/_klien.php';
require __DIR__ . '/../config/database.php';

$apache = null;
$bagian = 'ABCD';   // --bagian=BD untuk menjalankan sebagian (bagian lain dilaporkan DILEWATI)
foreach ($argv as $a) {
    if (str_starts_with($a, '--apache=')) {
        $apache = rtrim(substr($a, 9), '/');
    } elseif (str_starts_with($a, '--bagian=')) {
        $bagian = strtoupper(substr($a, 9));
    }
}
$dilewati = 0;
$jalan = function (string $b) use ($bagian, &$dilewati): bool {
    if (str_contains($bagian, $b)) {
        return true;
    }
    echo "  [LEWAT] bagian {$b} tidak dipilih (--bagian={$bagian})\n";
    $dilewati++;
    return false;
};

/** Jalankan PHP CLI tanpa shell (aman dari aturan tanda kutip cmd.exe). Hasil: stdout+stderr. */
function jalankanPhp(array $arg): string
{
    $p = proc_open(array_merge([PHP_BINARY], $arg), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipa, null, null, ['bypass_shell' => true]);
    $out = stream_get_contents($pipa[1]) . stream_get_contents($pipa[2]);
    proc_close($p);
    return $out;
}

// =====================================================================
// A. Akses file lewat Apache
// =====================================================================
echo "== A. Akses file & manipulasi path (Apache) ==\n";
if (!$jalan('A')) {
    // dilewati
} elseif ($apache === null) {
    echo "  [LEWAT] Tidak ada --apache=URL: uji .htaccess memerlukan Apache\n";
    $dilewati++;
} else {
    $k = new KlienUji($apache);
    // Ditolak = bukan 2xx/3xx, dan isi tidak memperlihatkan kode/konfigurasi/rahasia
    $tolak = function (string $path) use ($k): void {
        $r = $k->kirim('GET', $path);
        $bocor = preg_match('/<\?php|DB_PASS|password_hash|\[core\]|repositoryformatversion|"permissions"|namespace DelLearn/i', $r['body']) === 1;
        cek("Tertutup: {$path}", $r['status'] >= 400 && $r['status'] < 500 && !$bocor, (string) $r['status']);
    };
    $boleh = function (string $path, int $kode = 200) use ($k): void {
        $r = $k->kirim('GET', $path);
        cek("Terbuka: {$path}", $r['status'] === $kode, (string) $r['status']);
    };

    // API di public/ tetap berfungsi
    $r = $k->kirim('GET', '/backend/public/health');
    cek('API: /backend/public/health → 200 JSON', $r['status'] === 200 && formatSukses($r), (string) $r['status']);
    $r = $k->kirim('GET', '/backend/public/auth/me');
    cek('API: /backend/public/auth/me → 401 JSON', $r['status'] === 401 && formatGagal($r));
    $r = $k->kirim('GET', '/backend/public/tidak-ada');
    cek('API: alamat tak dikenal → 404 JSON', $r['status'] === 404 && formatGagal($r));

    // File & folder internal backend
    foreach (['/backend/', '/backend/.env', '/backend/.env.example', '/backend/.htaccess', '/backend/public/.htaccess',
        '/backend/config/database.php', '/backend/config/', '/backend/src/bootstrap.php', '/backend/src/Core/Router.php',
        '/backend/src/routes.php', '/backend/src/Services/AuthService.php', '/backend/tests/uji_auth.php', '/backend/tests/_klien.php',
        '/backend/storage/', '/backend/storage/sessions/'] as $p) {
        $tolak($p);
    }
    // PATH_INFO bypass: URL berakhiran /backend/public tetapi file yang dijalankan berada di luar public/
    foreach (['/backend/src/bootstrap.php/backend/public', '/backend/src/bootstrap.php/backend/public/health',
        '/backend/src/Core/Router.php/backend/public/', '/backend/tests/uji_auth.php/backend/public',
        '/backend/config/database.php/backend/public', '/backend/.env/backend/public',
        '/backend/src/bootstrap.php/x/backend/public/index.php'] as $p) {
        $tolak($p);
    }
    // Manipulasi path: huruf besar (sistem file Windows tidak membedakan), traversal, encoding, garis miring ganda
    foreach (['/BACKEND/src/bootstrap.php', '/Backend/Src/bootstrap.php/backend/public', '/backend/SRC/Core/Router.php',
        '/backend/public/../src/bootstrap.php', '/backend/public/%2e%2e/src/bootstrap.php', '/backend/public/..%2fsrc/bootstrap.php',
        '/backend/public/%2e%2e%2f%2e%2e%2fbackend/.env', '/backend//src//bootstrap.php', '/backend/./src/bootstrap.php',
        '/backend/public/./../config/database.php', '/backend/%73rc/bootstrap.php'] as $p) {
        $tolak($p);
    }
    // database/
    foreach (['/database/schema.sql', '/database/seeds/002_bank_soal.sql', '/database/seeds/buat_akun.php',
        '/database/seeds/buat_akun.php/export-localstorage.html', '/DATABASE/seeds/002_bank_soal.sql',
        '/database/migrations/import_localstorage.php', '/database/migrations/ekspor/', '/database/tests/uji_database.php',
        '/database/.htaccess'] as $p) {
        $tolak($p);
    }
    // .git, .claude, dotfile di root
    foreach (['/.git/config', '/.git/HEAD', '/.git/', '/.GIT/config', '/%2egit/config', '/.git/index', '/.claude/settings.json',
        '/.claude/settings.local.json', '/.CLAUDE/settings.json', '/.gitignore', '/.gitattributes', '/.htaccess'] as $p) {
        $tolak($p);
    }
    // Yang memang harus tetap dapat dibuka
    foreach (['/index.html', '/pages/login.html', '/assets/css/style.css', '/assets/js/script.js', '/database/migrations/export-localstorage.html'] as $p) {
        $boleh($p);
    }
}

// =====================================================================
// Data uji + server PHP bawaan untuk bagian B–D
// =====================================================================
$pdo = db();
$hapusAkunUji = fn () => $pdo->exec("DELETE FROM users WHERE email LIKE '%@uji.invalid'");
$hapusAkunUji();
$jumlahUserAwal = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$pw = 'Uji!' . bin2hex(random_bytes(9));
$pdo->prepare("INSERT INTO users (username, email, password_hash, role, nama) VALUES ('uji-keamanan', 'uji-keamanan@uji.invalid', ?, 'admin', 'UJI Keamanan')")
    ->execute([password_hash($pw, PASSWORD_DEFAULT)]);

$server = [];
try {
    // =====================================================================
    // B. Perbedaan waktu respons login
    // =====================================================================
    echo "== B. Waktu respons login (timing) ==\n";
    if ($jalan('B')) {
        require_once __DIR__ . '/../src/Services/AuthService.php';
        $const = 'DelLearn\Services\AuthService::HASH_PEMBANDING';
        $ada = defined($const);
        $h = $ada ? constant($const) : '';
        cek('Hash pembanding bcrypt valid, dibuat sekali (konstanta), biaya = PASSWORD_DEFAULT', $ada
            && password_get_info($h)['algoName'] === 'bcrypt' && !password_needs_rehash($h, PASSWORD_DEFAULT));
    // Uji waktu respons mengirim ±93 login gagal: pembatas login (T-1) dilonggarkan KHUSUS server uji ini,
    // agar yang diukur tetap jalur "password salah" vs "email tidak terdaftar" (keduanya juga mencatat percobaan gagal).
    // Pembatas sendiri diuji terpisah (pengujian Tahap 6f).
    [$url, $server[]] = mulaiServerUji(8097, ['LOGIN_BATAS_AKUN' => '10000', 'LOGIN_BATAS_IP' => '100000']);
    $N = 30;
    $ukur = function (string $email, string $sandi) use ($url): float {
        $c = new KlienUji($url);
        $tok = $c->csrf();
        $t0 = hrtime(true);
        $r = $c->kirim('POST', '/auth/login', ['email' => $email, 'password' => $sandi], ['X-CSRF-Token' => $tok]);
        $ms = (hrtime(true) - $t0) / 1e6;
        if ($r['status'] !== 401) {
            throw new RuntimeException("Login uji timing tidak 401 ({$r['status']})");
        }
        return $ms;
    };
    for ($i = 0; $i < 3; $i++) {   // pemanasan
        $ukur('uji-keamanan@uji.invalid', 'salah-salah');
    }
    $salah = $takAda = $salah2 = [];
    for ($i = 0; $i < $N; $i++) {   // diselang-seling agar gangguan sistem terbagi rata
        $salah[] = $ukur('uji-keamanan@uji.invalid', 'salah-salah');
        $takAda[] = $ukur('tidak-ada-' . $i . '@uji.invalid', 'salah-salah');
        $salah2[] = $ukur('uji-keamanan@uji.invalid', 'salah-lagi');
    }
    $stat = function (array $x): array {
        sort($x);
        $n = count($x);
        $rata = array_sum($x) / $n;
        $sd = sqrt(array_sum(array_map(fn ($v) => ($v - $rata) ** 2, $x)) / ($n - 1));
        return ['median' => $x[intdiv($n, 2)], 'p25' => $x[intdiv($n, 4)], 'p75' => $x[intdiv(3 * $n, 4)], 'rata' => $rata, 'sd' => $sd];
    };
    $a = $stat($salah);
    $b = $stat($takAda);
    $c0 = $stat($salah2);
    $fmt = fn ($s) => sprintf('median %.1f ms (p25 %.1f, p75 %.1f), rata %.1f ± %.1f', $s['median'], $s['p25'], $s['p75'], $s['rata'], $s['sd']);
    echo "  password salah (akun ada)   : {$fmt($a)}\n";
    echo "  email tidak terdaftar        : {$fmt($b)}\n";
    echo "  pembanding: password salah #2: {$fmt($c0)}\n";
    $selisih = abs($a['median'] - $b['median']);
    $derau = abs($a['median'] - $c0['median']);
    // Welch t: seberapa jauh beda rata-rata dibanding sebarannya
    $t = ($a['rata'] - $b['rata']) / sqrt($a['sd'] ** 2 / $N + $b['sd'] ** 2 / $N);
    printf("  selisih median %.1f ms (derau antar-kelompok sejenis %.1f ms), Welch t = %.2f\n", $selisih, $derau, $t);
    cek('Selisih median ≤ 10 ms dan ≤ 15% (tidak ada beda sistematis yang terlihat)', $selisih <= 10 && $selisih <= 0.15 * $a['median'], sprintf('%.1f ms', $selisih));
    }

    // =====================================================================
    // C. Session idle timeout (batas 1 menit pada server uji)
    // =====================================================================
    echo "== C. Session idle timeout ==\n";
    if ($jalan('C')) {
    $sAktif = 0;
    [$urlIdle, $server[]] = mulaiServerUji(8098, ['SESSION_IDLE_MINUTES' => '1']);
    $diam = new KlienUji($urlIdle);
    $diam->login('uji-keamanan@uji.invalid', $pw);
    $aktif = new KlienUji($urlIdle);
    $aktif->login('uji-keamanan@uji.invalid', $pw);
    $awal = $diam->kirim('GET', '/auth/me')['status'] === 200 && $aktif->kirim('GET', '/auth/me')['status'] === 200;
    echo "  menunggu 70 detik (klien 'aktif' mengirim request tiap 23 detik)...\n";
    for ($i = 0; $i < 3; $i++) {
        sleep(23);
        $sAktif = $aktif->kirim('GET', '/auth/me')['status'];
    }
    sleep(2);
    $r = $diam->kirim('GET', '/auth/me');
    cek('Tidak aktif > batas → 401 (session kedaluwarsa ditolak)', $awal && $r['status'] === 401);
    cek('Aktif sebelum batas habis → tetap login', $sAktif === 200);
    $r = $diam->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => 'apa-saja']);
    cek('Session kedaluwarsa tidak dapat dipakai untuk aksi (logout) → 403/401', in_array($r['status'], [401, 403], true));
    }

    // =====================================================================
    // D. Garbage collection session
    // =====================================================================
    echo "== D. Garbage collection session ==\n";
    if ($jalan('D')) {
    $phpCek = <<<'PHP'
        require $argv[1];
        DelLearn\Core\Session::get('x');
        echo json_encode(['gc' => (int) ini_get('session.gc_maxlifetime'), 'path' => session_save_path(), 'idle' => DelLearn\Core\Session::batasMenit()]);
        session_destroy();
        PHP;
    $bootstrap = realpath(__DIR__ . '/../src/bootstrap.php');
    $hasil = jalankanPhp(['-r', $phpCek, $bootstrap]);
    $info = json_decode(trim($hasil), true) ?: ['keluaran' => substr($hasil, 0, 150)];
    $folderSesi = realpath(__DIR__ . '/../storage/sessions') ?: '(belum ada)';
    cek('gc_maxlifetime aplikasi ≥ batas idle', ($info['gc'] ?? 0) >= ($info['idle'] ?? 999) * 60, json_encode($info));
    cek('Session DelLearn disimpan di folder sendiri (backend/storage/sessions), bukan folder bersama XAMPP',
        isset($info['path']) && realpath($info['path']) === realpath(__DIR__ . '/../storage/sessions'), (string) ($info['path'] ?? ''));

    [$urlGc, $server[]] = mulaiServerUji(8099);
    $kg = new KlienUji($urlGc);
    $kg->login('uji-keamanan@uji.invalid', $pw);
    $id = rawurldecode((string) $kg->sesi());   // nama file memakai karakter asli (cookie: "," → %2C)
    cek('File session login ada di backend/storage/sessions', is_file("{$folderSesi}/sess_{$id}"));
    sleep(2);
    // Aplikasi lain di XAMPP menjalankan GC dengan batas 1 detik di folder bersama (C:\xampp\tmp)
    $bersama = (string) ini_get('session.save_path');
    jalankanPhp(['-d', "session.save_path={$bersama}", '-d', 'session.gc_maxlifetime=1', '-r', 'session_start(); session_gc(); session_destroy();']);
    $st = $kg->kirim('GET', '/auth/me')['status'];
    clearstatcache();   // hasil is_file() sebelumnya di-cache PHP; tanpa ini file yang terhapus tetap terbaca "ada"
    cek('GC aplikasi lain (batas 1 dtk, folder bersama) tidak menghapus session DelLearn', $st === 200 && is_file("{$folderSesi}/sess_{$id}"), "/auth/me → {$st}");
    // GC DelLearn sendiri dengan batas aplikasi: session yang baru dipakai tidak dihapus
    jalankanPhp(['-r', 'require $argv[1]; DelLearn\Core\Session::get("x"); session_gc(); session_destroy();', $bootstrap]);
    cek('GC DelLearn (batas aplikasi) tidak menghapus session yang masih aktif', $kg->kirim('GET', '/auth/me')['status'] === 200);
    }
} catch (Throwable $e) {
    cek('Uji berjalan tanpa kesalahan', false, $e->getMessage());
} finally {
    foreach ($server as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
        }
    }
    echo "== E. Pembersihan ==\n";
    $hapusAkunUji();
    cek('Akun uji dihapus; jumlah users kembali seperti semula', (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === $jumlahUserAwal);
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
if ($dilewati) {
    echo "\nCatatan: {$dilewati} bagian DILEWATI (bukan lulus).\n";
}
selesaiUji();
