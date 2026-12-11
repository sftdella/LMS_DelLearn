<?php
/**
 * Uji fondasi API: routing, 404/405, format JSON, error handling, header keamanan.
 * Tidak memerlukan akun dan TIDAK mengubah data.
 *
 * Jalankan:  C:\xampp\php\php.exe backend\tests\uji_api.php
 *            C:\xampp\php\php.exe backend\tests\uji_api.php --url=http://localhost/dellearn/backend/public
 */

declare(strict_types=1);

require __DIR__ . '/_klien.php';

[$url, $server] = siapkanServer($argv, 8091);
$serverRusak = null;
echo "API: {$url}\n";
try {
    $k = new KlienUji($url);

    echo "== 1. Endpoint & routing ==\n";
    $r = $k->kirim('GET', '/health');
    cek('GET /health → 200 + format sukses', $r['status'] === 200 && formatSukses($r) && ($r['json']['data']['status'] ?? '') === 'ok');
    cek('GET /health tidak membuat cookie session', empty($r['header']['set-cookie']));
    $r = $k->kirim('GET', '/auth/csrf');
    cek('GET /auth/csrf → 200 + token 64 hex', $r['status'] === 200 && preg_match('/^[0-9a-f]{64}$/', $r['json']['data']['csrfToken'] ?? '') === 1);
    foreach (['/auth/me' => 401, '/akses/kelas/1' => 401, '/akses/peserta/1' => 401, '/sistem/status' => 401] as $p => $kode) {
        $r = (new KlienUji($url))->kirim('GET', $p);
        cek("GET {$p} tersedia (dilindungi → {$kode})", $r['status'] === $kode && formatGagal($r));
    }

    echo "== 2. Endpoint tidak dikenal (404) ==\n";
    foreach (['/tidak-ada', '/auth', '/auth/login/extra', '/akses/kelas/abc', '/akses/kelas/'] as $p) {
        $r = $k->kirim('GET', $p);
        cek("GET {$p} → 404", $r['status'] === 404 && formatGagal($r), (string) $r['status']);
    }
    // Di luar public/: server PHP bawaan → 404 dari router; Apache → 403 dari .htaccess. Isi file tidak boleh terbaca.
    $r = $k->kirim('GET', '/../config/database.php');
    cek('GET /../config/database.php tidak dapat dijangkau (403/404, isi tidak bocor)', in_array($r['status'], [403, 404], true)
        && !str_contains($r['body'], 'DB_PASS') && !str_contains($r['body'], '<?php'), (string) $r['status']);

    echo "== 3. Method tidak sesuai (405) ==\n";
    foreach ([['GET', '/auth/login'], ['GET', '/auth/logout'], ['POST', '/auth/me'], ['DELETE', '/health'], ['PUT', '/akses/kelas/1'], ['PATCH', '/auth/csrf']] as [$m, $p]) {
        $r = $k->kirim($m, $p);
        cek("{$m} {$p} → 405 + header Allow", $r['status'] === 405 && formatGagal($r) && !empty($r['header']['allow']), $r['header']['allow'][0] ?? '-');
    }

    echo "== 4. Validasi request JSON ==\n";
    $token = $k->csrf();
    $r = $k->kirim('POST', '/auth/login', null, ['X-CSRF-Token' => $token], '{"email": "rusak"');
    cek('JSON rusak → 400', $r['status'] === 400 && formatGagal($r), $r['json']['pesan'] ?? '');
    $r = $k->kirim('POST', '/auth/login', null, ['X-CSRF-Token' => $token, 'Content-Type' => 'text/plain'], 'email=a&password=b');
    cek('Content-Type bukan JSON → 415', $r['status'] === 415 && formatGagal($r));
    $r = $k->kirim('POST', '/auth/login', null, ['X-CSRF-Token' => $token], '["a","b"]');
    cek('JSON array (bukan objek) → 400', $r['status'] === 400 && formatGagal($r));
    $r = $k->kirim('POST', '/auth/login', null, ['X-CSRF-Token' => $token], json_encode(['email' => str_repeat('a', 1_100_000)]));
    cek('Body > 1 MB → 413', $r['status'] === 413 && formatGagal($r));
    $r = $k->kirim('POST', '/auth/login', ['email' => ['a'], 'password' => 123], ['X-CSRF-Token' => $token]);
    cek('Tipe data salah → 422 dengan errors per field', $r['status'] === 422 && formatGagal($r) && isset($r['json']['errors']['email'], $r['json']['errors']['password']));

    echo "== 5. Header keamanan ==\n";
    $r = $k->kirim('GET', '/health');
    $hd = $r['header'];
    cek('Content-Type application/json; charset=utf-8', ($hd['content-type'][0] ?? '') === 'application/json; charset=utf-8');
    cek('X-Content-Type-Options, X-Frame-Options, CSP, Cache-Control no-store',
        ($hd['x-content-type-options'][0] ?? '') === 'nosniff' && ($hd['x-frame-options'][0] ?? '') === 'DENY'
        && str_contains($hd['content-security-policy'][0] ?? '', "default-src 'none'") && ($hd['cache-control'][0] ?? '') === 'no-store');
    cek('Tanpa header X-Powered-By (versi PHP tidak dibocorkan)', empty($hd['x-powered-by']));
    cek('Tanpa header CORS (API hanya untuk origin yang sama)', empty($hd['access-control-allow-origin']));

    echo "== 6. Error ditangani tanpa membocorkan detail internal ==\n";
    if ($server !== null) {
        // Server kedua dengan password database SALAH (hanya untuk uji ini; .env tidak diubah)
        [$urlRusak, $serverRusak] = mulaiServerUji(8093, ['DB_PASS' => 'password-salah-uji']);
        $kr = new KlienUji($urlRusak);
        $r = $kr->kirim('GET', '/health');
        $bocor = preg_match('/SQLSTATE|Access denied|dellearn_app|PDO|\.php|Stack|#0 /i', $r['body']) === 1;
        cek('Database tidak dapat dihubungi → 503 + pesan umum', $r['status'] === 503 && formatGagal($r), $r['json']['pesan'] ?? '');
        cek('Respons error tanpa SQLSTATE / user DB / path file / stack trace', !$bocor);
        $r = $kr->kirim('GET', '/tidak-ada');
        cek('Saat database mati, alamat salah tetap 404 (koneksi DB tidak dibuka sia-sia)', $r['status'] === 404);
        $r = $kr->kirim('POST', '/auth/login', ['email' => 'a@uji.invalid', 'password' => 'x'], ['X-CSRF-Token' => $kr->csrf()]);
        cek('Login saat database mati → 503 tanpa detail', $r['status'] === 503 && !preg_match('/SQLSTATE|Access denied/i', $r['body']));
    } else {
        echo "  [INFO ] Uji database mati hanya dijalankan dengan server PHP bawaan (tanpa --url)\n";
    }
    echo "== 7. Router: perlindungan bawaan (deklarasi rute) ==\n";
    require_once __DIR__ . '/../src/bootstrap.php';
    $mwPalsu = static fn ($q, $lanjut) => $lanjut($q);
    $router = new DelLearn\Core\Router(Closure::fromCallable($mwPalsu), Closure::fromCallable($mwPalsu));
    (require __DIR__ . '/../src/routes.php')($router, new DelLearn\Layanan());   // tidak membuka koneksi DB
    $rute = $router->daftarRute();
    $kunci = fn ($r) => "{$r['method']} {$r['pola']}";
    // DAFTAR IZIN rute publik — rute publik baru harus ditambahkan di sini secara sadar
    $izinPublik = ['GET /health', 'GET /auth/csrf', 'POST /auth/login'];
    $publik = array_map($kunci, array_filter($rute, fn ($r) => $r['akses'] === 'publik'));
    sort($publik);
    $harap = $izinPublik;
    sort($harap);
    cek('Rute publik persis sesuai daftar izin (tidak ada rute yang diam-diam publik)', $publik === $harap, implode(', ', $publik));
    $tanpaCsrf = array_map($kunci, array_filter($rute, fn ($r) => $r['method'] !== 'GET' && !$r['csrf']));
    cek('Semua POST/PUT/PATCH/DELETE otomatis ber-CSRF (termasuk login publik)', $tanpaCsrf === [] && in_array(true, array_column($rute, 'csrf'), true), implode(', ', $tanpaCsrf));
    $aksesSah = array_filter($rute, fn ($r) => !in_array($r['akses'], ['publik', 'login', 'role'], true) || ($r['akses'] === 'role' && $r['role'] === []));
    cek('Setiap rute punya tingkat akses yang jelas (publik/login/role)', $aksesSah === []);
    $status = array_values(array_filter($rute, fn ($r) => $kunci($r) === 'GET /sistem/status'))[0] ?? null;
    cek('GET /sistem/status dideklarasikan khusus role admin', $status !== null && $status['akses'] === 'role' && $status['role'] === ['admin']);
    $logout = array_values(array_filter($rute, fn ($r) => $kunci($r) === 'POST /auth/logout'))[0] ?? null;
    cek('POST /auth/logout = wajib login + CSRF', $logout !== null && $logout['akses'] === 'login' && $logout['csrf'] === true);
    $ditolak = function (callable $f): bool {
        try {
            $f();
            return false;
        } catch (InvalidArgumentException) {
            return true;
        }
    };
    $rUji = new DelLearn\Core\Router(Closure::fromCallable($mwPalsu), Closure::fromCallable($mwPalsu));
    cek('Router menolak method tidak didukung (mis. TRACE)', $ditolak(fn () => $rUji->publik('TRACE', '/x', $mwPalsu)));
    cek('Router menolak role tidak dikenal / kosong', $ditolak(fn () => $rUji->role(['superadmin'], 'GET', '/x', $mwPalsu)) && $ditolak(fn () => $rUji->role([], 'GET', '/y', $mwPalsu)));
    $rUji->login('GET', '/z', $mwPalsu);
    cek('Router menolak rute ganda (method + alamat sama)', $ditolak(fn () => $rUji->publik('GET', '/z', $mwPalsu)));
    cek('Router tidak punya cara mendaftarkan rute tanpa tingkat akses', !method_exists($rUji, 'get') && !method_exists($rUji, 'post') && !method_exists($rUji, 'tambah'));

    echo "== 8. CSRF otomatis lewat HTTP ==\n";
    $kh = new KlienUji($url);
    foreach ([['POST', '/auth/login', ['email' => 'a@uji.invalid', 'password' => 'x']], ['POST', '/auth/logout', []]] as [$m, $p, $b]) {
        $r = $kh->kirim($m, $p, $b);
        cek("{$m} {$p} tanpa token → 403 (sebelum login/validasi diproses)", $r['status'] === 403 && formatGagal($r));
    }
} catch (Throwable $e) {
    cek('Uji berjalan tanpa kesalahan', false, $e->getMessage());
} finally {
    foreach ([$server, $serverRusak] as $p) {
        if (is_resource($p)) {
            proc_terminate($p);
        }
    }
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
selesaiUji();
