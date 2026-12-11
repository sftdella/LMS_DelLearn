<?php
/**
 * Uji autentikasi, session, CSRF, role, dan akses kelas/peserta lewat HTTP.
 *
 * Jalankan:  C:\xampp\php\php.exe backend\tests\uji_auth.php
 *            C:\xampp\php\php.exe backend\tests\uji_auth.php --url=http://localhost/dellearn/backend/public
 *
 * DATA UJI SEMENTARA: dibuat di awal (email @uji.invalid, nama/kode berawalan "UJI", password acak yang
 * tidak disimpan di mana pun) dan DIHAPUS di akhir (blok finally), juga bila uji gagal di tengah jalan.
 * Data lain di database tidak disentuh. Nilai AUTO_INCREMENT tabel terkait akan maju (sifat InnoDB).
 */

declare(strict_types=1);

require __DIR__ . '/_klien.php';
require __DIR__ . '/../config/database.php';

$pdo = db();
$q = function (string $sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
};

/** Hapus semua data uji (penanda: @uji.invalid / "UJI"). Urutan mengikuti foreign key. */
$bersihkan = function () use ($q): int {
    $n = 0;
    $n += $q("DELETE kp FROM kelas_peserta kp JOIN peserta p ON p.id = kp.peserta_id WHERE p.email LIKE '%@uji.invalid' AND p.nis LIKE 'UJI-%'")->rowCount();
    $n += $q("DELETE FROM peserta WHERE email LIKE '%@uji.invalid' AND nis LIKE 'UJI-%'")->rowCount();
    $n += $q("DELETE k FROM kelas k JOIN pengajar pg ON pg.id = k.pengajar_id WHERE pg.email LIKE '%@uji.invalid' AND k.nama LIKE 'UJI %'")->rowCount();
    $n += $q("DELETE FROM pengajar WHERE email LIKE '%@uji.invalid' AND kode LIKE 'UJI-%'")->rowCount();
    $n += $q("DELETE FROM users WHERE email LIKE '%@uji.invalid'")->rowCount();
    return $n;
};

$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta'];
$hitung = fn () => array_map(fn ($t) => (int) $q("SELECT COUNT(*) FROM `{$t}`")->fetchColumn(), array_combine($tabel, $tabel));

$sisa = $bersihkan();
if ($sisa > 0) {
    echo "Catatan: {$sisa} baris data uji lama (penanda @uji.invalid) dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();

[$url, $server] = siapkanServer($argv, 8092);
echo "API: {$url}\n";

try {
    // ---------- data uji ----------
    $pw = [];
    $akun = function (string $kode, string $role, string $status = 'Aktif', bool $hapus = false) use ($q, $pdo, &$pw): int {
        $pw[$kode] = 'Uji!' . bin2hex(random_bytes(9));
        $q('INSERT INTO users (username, email, password_hash, role, nama, status, deleted_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$kode, "{$kode}@uji.invalid", password_hash($pw[$kode], PASSWORD_DEFAULT), $role, 'UJI ' . $kode, $status, $hapus ? date('Y-m-d H:i:s') : null]);
        return (int) $pdo->lastInsertId();
    };
    $uAdmin = $akun('uji-admin', 'admin');
    $uPgA = $akun('uji-pengajar-a', 'pengajar');
    $uPgB = $akun('uji-pengajar-b', 'pengajar');
    $uPsA = $akun('uji-peserta-a', 'peserta');
    $uPsB = $akun('uji-peserta-b', 'peserta');
    $akun('uji-nonaktif', 'admin', 'Nonaktif');
    $akun('uji-terhapus', 'admin', 'Aktif', true);
    $akun('uji-tanpa-profil', 'pengajar');
    $uDimatikan = $akun('uji-dimatikan', 'admin');

    $pengajar = function (int $user, string $kode) use ($q, $pdo): int {
        $q('INSERT INTO pengajar (user_id, kode, nama, email, mata_pelajaran_id) VALUES (?, ?, ?, ?, 1)', [$user, $kode, "UJI Pengajar {$kode}", strtolower($kode) . '@uji.invalid']);
        return (int) $pdo->lastInsertId();
    };
    $pgA = $pengajar($uPgA, 'UJI-PGA');
    $pgB = $pengajar($uPgB, 'UJI-PGB');
    $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, pengajar_id, kapasitas) VALUES ('M8', 'UJI Kelas A', 1, 8, ?, 10)", [$pgA]);
    $kelasA = (int) $pdo->lastInsertId();
    $q("INSERT INTO kelas (kode, nama, mata_pelajaran_id, tingkat, pengajar_id, kapasitas) VALUES ('M8', 'UJI Kelas B', 1, 8, ?, 10)", [$pgB]);
    $kelasB = (int) $pdo->lastInsertId();
    $peserta = function (?int $user, string $nis) use ($q, $pdo): int {
        $q('INSERT INTO peserta (user_id, nis, nama, email) VALUES (?, ?, ?, ?)', [$user, $nis, "UJI Peserta {$nis}", strtolower($nis) . '@uji.invalid']);
        return (int) $pdo->lastInsertId();
    };
    $psA = $peserta($uPsA, 'UJI-PSA');
    $psB = $peserta($uPsB, 'UJI-PSB');
    // Peserta A: aktif di kelas A, pernah di kelas B (riwayat Keluar). Peserta B: aktif di kelas B.
    $q("INSERT INTO kelas_peserta (kelas_id, peserta_id, status, keluar_pada) VALUES (?, ?, 'Keluar', NOW())", [$kelasB, $psA]);
    $q("INSERT INTO kelas_peserta (kelas_id, peserta_id) VALUES (?, ?), (?, ?)", [$kelasA, $psA, $kelasB, $psB]);
    $tidakAda = 2_000_000_000;

    // ================================================================= LOGIN
    echo "== 1. Login ==\n";
    $k = new KlienUji($url);
    $k->kirim('GET', '/auth/csrf');
    $sesiAwal = $k->sesi();
    $r = $k->login('uji-admin@uji.invalid', $pw['uji-admin']);
    $user = $r['json']['data']['user'] ?? [];
    cek('Login akun valid → 200 + data user', $r['status'] === 200 && formatSukses($r) && ($user['role'] ?? '') === 'admin' && ($user['id'] ?? 0) === $uAdmin);
    // Kunci "password"/"password_hash" atau nilai hash tidak boleh ada (nama field wajibGantiPassword bukan password)
    cek('Respons login tanpa password / hash', !preg_match('/"password(_hash)?"|\$2y\$/i', $r['body']) && !str_contains($r['body'], $pw['uji-admin'])
        && ($user['wajibGantiPassword'] ?? null) === false);
    cek('Respons login berisi token CSRF baru', preg_match('/^[0-9a-f]{64}$/', $r['json']['data']['csrfToken'] ?? '') === 1);
    $sc = implode(' | ', $r['header']['set-cookie'] ?? []);
    cek('Session terbentuk (cookie DELLEARNSESSID)', $k->sesi() !== null);
    cek('Session ID berubah setelah login (session_regenerate_id)', $sesiAwal !== null && $k->sesi() !== $sesiAwal);
    cek('Cookie HttpOnly + SameSite=Lax (tanpa Secure di HTTP)', stripos($sc, 'httponly') !== false && stripos($sc, 'samesite=lax') !== false && stripos($sc, 'secure') === false, $sc);
    $lama = new KlienUji($url);
    $lama->cookie = ['DELLEARNSESSID' => $sesiAwal];
    cek('Session ID lama (sebelum login) tidak dapat dipakai', $lama->kirim('GET', '/auth/me')['status'] === 401);
    cek('login_terakhir tercatat di database', $q('SELECT login_terakhir IS NOT NULL FROM users WHERE id = ?', [$uAdmin])->fetchColumn() == 1);

    $r = (new KlienUji($url))->login('uji-admin', $pw['uji-admin']);
    cek('Login memakai ID Pengguna (username) juga berhasil', $r['status'] === 200);
    $r = (new KlienUji($url))->login('UJI-Admin@UJI.invalid', $pw['uji-admin']);
    cek('Email tidak membedakan huruf besar/kecil', $r['status'] === 200);

    $salah = (new KlienUji($url))->login('uji-admin@uji.invalid', 'password-salah');
    $takAda = (new KlienUji($url))->login('tidak-terdaftar@uji.invalid', 'apa-saja-123');
    cek('Password salah → 401', $salah['status'] === 401 && formatGagal($salah), $salah['json']['pesan'] ?? '');
    cek('Email tidak terdaftar → 401', $takAda['status'] === 401 && formatGagal($takAda));
    cek('Pesan password salah = pesan email tidak terdaftar (email tidak dapat ditebak)', ($salah['json']['pesan'] ?? 1) === ($takAda['json']['pesan'] ?? 2));
    $kg = new KlienUji($url);
    $kg->login('uji-admin@uji.invalid', 'password-salah');
    cek('Login gagal tidak membuat session login', $kg->kirim('GET', '/auth/me')['status'] === 401);

    $r = (new KlienUji($url))->login('', '');
    cek('Input kosong → 422 dengan errors email & password', $r['status'] === 422 && isset($r['json']['errors']['email'], $r['json']['errors']['password']));
    $kb = new KlienUji($url);
    $r = $kb->kirim('POST', '/auth/login', [], ['X-CSRF-Token' => $kb->csrf()]);
    cek('Body tanpa field → 422', $r['status'] === 422 && isset($r['json']['errors']['email'], $r['json']['errors']['password']));
    $r = (new KlienUji($url))->login('bukan email!', 'x');
    cek('Format email / ID tidak valid → 422', $r['status'] === 422 && isset($r['json']['errors']['email']));
    $r = (new KlienUji($url))->login("' OR '1'='1", "' OR '1'='1");
    cek('Percobaan SQL injection ditolak (bukan login)', in_array($r['status'], [401, 422], true));

    $r = (new KlienUji($url))->login('uji-nonaktif@uji.invalid', $pw['uji-nonaktif']);
    cek('Akun Nonaktif (password benar) → 403', $r['status'] === 403 && formatGagal($r), $r['json']['pesan'] ?? '');
    $r = (new KlienUji($url))->login('uji-nonaktif@uji.invalid', 'salah-salah');
    cek('Akun Nonaktif + password salah → 401 (status akun tidak bocor)', $r['status'] === 401);
    $r = (new KlienUji($url))->login('uji-terhapus@uji.invalid', $pw['uji-terhapus']);
    cek('Akun yang dihapus (soft delete) → 401', $r['status'] === 401);
    $r = (new KlienUji($url))->login('uji-tanpa-profil@uji.invalid', $pw['uji-tanpa-profil']);
    cek('Akun Pengajar tanpa data pengajar → 403', $r['status'] === 403, $r['json']['pesan'] ?? '');

    // ================================================================= SESSION
    echo "== 2. Session ==\n";
    $r = (new KlienUji($url))->kirim('GET', '/auth/me');
    cek('GET /auth/me sebelum login → 401', $r['status'] === 401 && formatGagal($r));
    $r = $k->kirim('GET', '/auth/me');
    cek('GET /auth/me setelah login → identitas pengguna', $r['status'] === 200 && ($r['json']['data']['user']['email'] ?? '') === 'uji-admin@uji.invalid' && !str_contains($r['body'], 'password'));
    $palsu = new KlienUji($url);
    $palsu->cookie = ['DELLEARNSESSID' => str_repeat('a', 48)];
    cek('Session ID karangan → 401', $palsu->kirim('GET', '/auth/me')['status'] === 401);

    $sesiLogin = $k->sesi();
    $tokenLogin = $r['json']['data']['csrfToken'];
    $r = $k->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => $tokenLogin]);
    $hapusCookie = implode(' | ', $r['header']['set-cookie'] ?? []);
    cek('Logout → 200', $r['status'] === 200 && formatSukses($r));
    cek('Logout menghapus cookie session', str_contains($hapusCookie, 'DELLEARNSESSID=') && preg_match('/expires=|max-age=0/i', $hapusCookie) === 1, $hapusCookie);
    $ulang = new KlienUji($url);
    $ulang->cookie = ['DELLEARNSESSID' => $sesiLogin];
    cek('Session lama tidak dapat dipakai lagi setelah logout', $ulang->kirim('GET', '/auth/me')['status'] === 401);
    $r = $ulang->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => $tokenLogin]);
    cek('Token CSRF lama tidak berlaku setelah logout', $r['status'] === 403);
    $kl = new KlienUji($url);
    $r = $kl->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => $kl->csrf()]);
    cek('Logout tanpa login (token valid) → 401', $r['status'] === 401);

    // Akun dinonaktifkan Admin saat masih login → session langsung tidak berlaku
    $kd = new KlienUji($url);
    $kd->login('uji-dimatikan@uji.invalid', $pw['uji-dimatikan']);
    $awalOk = $kd->kirim('GET', '/auth/me')['status'] === 200;
    $q("UPDATE users SET status = 'Nonaktif' WHERE id = ?", [$uDimatikan]);
    cek('Akun dinonaktifkan saat login → request berikutnya 401', $awalOk && $kd->kirim('GET', '/auth/me')['status'] === 401);

    // ================================================================= CSRF
    echo "== 3. CSRF ==\n";
    $kc = new KlienUji($url);
    $tokenPraLogin = $kc->csrf();
    $r = $kc->kirim('POST', '/auth/login', ['email' => 'uji-admin@uji.invalid', 'password' => $pw['uji-admin']]);
    cek('Login tanpa token CSRF → 403', $r['status'] === 403 && formatGagal($r));
    $r = $kc->kirim('POST', '/auth/login', ['email' => 'uji-admin@uji.invalid', 'password' => $pw['uji-admin']], ['X-CSRF-Token' => str_repeat('0', 64)]);
    cek('Login dengan token CSRF salah → 403', $r['status'] === 403);
    $lain = (new KlienUji($url))->csrf();
    $r = $kc->kirim('POST', '/auth/login', ['email' => 'uji-admin@uji.invalid', 'password' => $pw['uji-admin']], ['X-CSRF-Token' => $lain]);
    cek('Token CSRF milik session lain → 403', $r['status'] === 403);
    $r = $kc->kirim('POST', '/auth/login', ['email' => 'uji-admin@uji.invalid', 'password' => $pw['uji-admin']], ['X-CSRF-Token' => $tokenPraLogin]);
    $tokenBaru = $r['json']['data']['csrfToken'] ?? '';
    cek('Login dengan token CSRF benar → 200', $r['status'] === 200);
    cek('Token CSRF diganti setelah login', $tokenBaru !== '' && $tokenBaru !== $tokenPraLogin);
    $r = $kc->kirim('POST', '/auth/logout', []);
    cek('Logout tanpa token → 403 (tetap login)', $r['status'] === 403 && $kc->kirim('GET', '/auth/me')['status'] === 200);
    $r = $kc->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => $tokenPraLogin]);
    cek('Logout dengan token sebelum login → 403', $r['status'] === 403);
    $r = $kc->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => strtoupper($tokenBaru)]);
    cek('Logout dengan token yang diubah (huruf besar) → 403', $r['status'] === 403);
    $r = $kc->kirim('POST', '/auth/logout', [], ['X-CSRF-Token' => $tokenBaru]);
    cek('Logout dengan token benar → 200', $r['status'] === 200);
    cek('GET tidak mengubah data: GET /auth/logout → 405', (new KlienUji($url))->kirim('GET', '/auth/logout')['status'] === 405);

    // ================================================================= ROLE & AKSES
    echo "== 4. Role & akses ==\n";
    $tamu = new KlienUji($url);
    foreach (['/sistem/status', "/akses/kelas/{$kelasA}", "/akses/peserta/{$psA}"] as $p) {
        cek("Belum login: GET {$p} → 401", $tamu->kirim('GET', $p)['status'] === 401);
    }

    $admin = new KlienUji($url);
    $admin->login('uji-admin@uji.invalid', $pw['uji-admin']);
    $r = $admin->kirim('GET', '/sistem/status');
    cek('Admin: GET /sistem/status → 200', $r['status'] === 200 && ($r['json']['data']['database']['terhubung'] ?? false) === true);
    $r = $admin->kirim('GET', "/akses/kelas/{$kelasA}");
    cek('Admin: akses kelas mana pun → 200 (peran admin)', $r['status'] === 200 && ($r['json']['data']['peran'] ?? '') === 'admin' && $admin->kirim('GET', "/akses/kelas/{$kelasB}")['status'] === 200);
    cek('Admin: kelas tidak ada → 404', $admin->kirim('GET', "/akses/kelas/{$tidakAda}")['status'] === 404);
    cek('Admin: data peserta mana pun → 200', $admin->kirim('GET', "/akses/peserta/{$psB}")['status'] === 200);
    cek('Admin: peserta tidak ada → 404', $admin->kirim('GET', "/akses/peserta/{$tidakAda}")['status'] === 404);

    $pgk = new KlienUji($url);
    $r = $pgk->login('uji-pengajar-a@uji.invalid', $pw['uji-pengajar-a']);
    cek('Pengajar: login → pengajarId terisi', ($r['json']['data']['user']['pengajarId'] ?? null) === $pgA);
    cek('Pengajar: GET /sistem/status (khusus Admin) → 403', $pgk->kirim('GET', '/sistem/status')['status'] === 403);
    $r = $pgk->kirim('GET', "/akses/kelas/{$kelasA}");
    cek('Pengajar: kelas yang diampu → 200 (peran pengampu)', $r['status'] === 200 && ($r['json']['data']['peran'] ?? '') === 'pengampu');
    cek('Pengajar: kelas pengajar lain → 403', $pgk->kirim('GET', "/akses/kelas/{$kelasB}")['status'] === 403);
    cek('Pengajar: kelas tidak ada → 403 (keberadaan tidak dibocorkan)', $pgk->kirim('GET', "/akses/kelas/{$tidakAda}")['status'] === 403);
    cek('Pengajar: peserta di kelasnya → 200', $pgk->kirim('GET', "/akses/peserta/{$psA}")['status'] === 200);
    cek('Pengajar: peserta kelas lain → 403', $pgk->kirim('GET', "/akses/peserta/{$psB}")['status'] === 403);

    $psk = new KlienUji($url);
    $r = $psk->login('uji-peserta-a@uji.invalid', $pw['uji-peserta-a'], ['role' => 'admin', 'pengajarId' => $pgB]);
    $up = $r['json']['data']['user'] ?? [];
    cek('Peserta: field role/pengajarId di body login diabaikan (role tetap peserta)', ($up['role'] ?? '') === 'peserta'
        && array_key_exists('pengajarId', $up) && $up['pengajarId'] === null && ($up['pesertaId'] ?? null) === $psA);
    cek('Peserta: GET /sistem/status → 403', $psk->kirim('GET', '/sistem/status')['status'] === 403);
    $r = $psk->kirim('GET', "/akses/kelas/{$kelasA}");
    cek('Peserta: kelas tempat terdaftar → 200 (peran anggota)', $r['status'] === 200 && ($r['json']['data']['peran'] ?? '') === 'anggota');
    cek('Peserta: kelas lain (termasuk kelas lama yang sudah ditinggalkan) → 403', $psk->kirim('GET', "/akses/kelas/{$kelasB}")['status'] === 403);
    $r = $psk->kirim('GET', "/akses/peserta/{$psA}");
    cek('Peserta: data dirinya sendiri → 200', $r['status'] === 200 && ($r['json']['data']['hubungan'] ?? '') === 'diri_sendiri');
    cek('Peserta: data peserta lain → 403', $psk->kirim('GET', "/akses/peserta/{$psB}")['status'] === 403);
    $psk->kirim('GET', '/auth/me', null, ['X-Role' => 'admin']);
    cek('Header/request palsu tidak menaikkan hak akses', $psk->kirim('GET', '/sistem/status', null, ['X-Role' => 'admin'])['status'] === 403);

    // Pengajar dipindah dari kelas A → akses langsung berubah (dibaca dari DB setiap request)
    $q('UPDATE kelas SET pengajar_id = ? WHERE id = ?', [$pgB, $kelasA]);
    cek('Pengampu kelas diganti → pengajar lama langsung 403', $pgk->kirim('GET', "/akses/kelas/{$kelasA}")['status'] === 403);
} catch (Throwable $e) {
    cek('Uji berjalan tanpa kesalahan', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    echo "== 5. Pembersihan data uji ==\n";
    $dihapus = $bersihkan();
    $sesudah = $hitung();
    cek('Data uji dihapus; jumlah baris kembali seperti sebelum uji', $sesudah === $sebelum, "{$dihapus} baris dihapus");
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
selesaiUji();
