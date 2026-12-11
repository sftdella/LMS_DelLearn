<?php
/**
 * Uji API master data Milestone 3: Kelas & Mapel (K), Pengajar (G), Peserta & keanggotaan (P), Pertemuan (T),
 * serta penambahan data bersamaan oleh beberapa admin (X).
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_master.php
 *   C:\xampp\php\php.exe backend\tests\uji_master.php --url=http://localhost/dellearn/backend/public
 *   ... --bagian=KG   (hanya sebagian)
 *
 * Bagian X (paralel) memerlukan --url Apache: server PHP bawaan melayani request satu per satu sehingga tidak
 * menguji kebersamaan; tanpa --url bagian X DILEWATI (bukan lulus).
 *
 * DATA UJI SEMENTARA: semua data berpenanda (kelas "UJI …", email "@uji.invalid") dibuat lewat API/SQL dan
 * DIHAPUS PERMANEN di akhir (blok finally), termasuk yang sudah dihapus lunak. Data lain tidak disentuh.
 * Nilai AUTO_INCREMENT tabel terkait akan maju (sifat InnoDB).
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
$satu = fn (string $sql, array $p = []) => $q($sql, $p)->fetchColumn();

$bagian = 'KGPTX';
$pakaiUrl = false;
foreach ($argv as $a) {
    if (str_starts_with($a, '--bagian=')) {
        $bagian = strtoupper(substr($a, 9));
    }
    if (str_starts_with($a, '--url=')) {
        $pakaiUrl = true;
    }
}
$dilewati = 0;
$jalan = function (string $b, string $judul) use ($bagian, &$dilewati): bool {
    echo "== {$b}. {$judul} ==\n";
    if (str_contains($bagian, $b)) {
        return true;
    }
    echo "  [LEWAT] tidak dipilih (--bagian={$bagian})\n";
    $dilewati++;
    return false;
};

/** Hapus permanen SEMUA data uji (berpenanda), urut mengikuti foreign key. */
$bersihkan = function () use ($q): int {
    $kelasUji = "SELECT id FROM kelas WHERE nama LIKE 'UJI %'";
    $pesertaUji = "SELECT id FROM peserta WHERE email LIKE '%@uji.invalid'";
    $n = 0;
    $n += $q("DELETE FROM modul WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM tugas WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM evaluasi WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM nilai WHERE peserta_id IN ({$pesertaUji}) OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM kelas_peserta WHERE peserta_id IN ({$pesertaUji}) OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM pertemuan WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM peserta WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM kelas WHERE nama LIKE 'UJI %'")->rowCount();
    $n += $q("DELETE FROM pengajar WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM users WHERE email LIKE '%@uji.invalid'")->rowCount();
    return $n;
};
$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'modul', 'tugas', 'evaluasi', 'nilai'];
// "Hari ini" uji = hari ini server (zona waktu aplikasi), bukan zona waktu php.ini CLI
date_default_timezone_set(dellearn_config()['APP_TIMEZONE']);
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($tabel, $tabel));

$sisa = $bersihkan();
if ($sisa) {
    echo "Catatan: {$sisa} baris data uji lama dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();
[$url, $server] = siapkanServer($argv, 8094);
echo "API: {$url}\n";

// ---------- alat bantu ----------
$pw = [];
/** Akun login uji (password acak, tidak disimpan). Hasil: user id. */
$akun = function (string $kode, string $role) use ($q, $pdo, &$pw): int {
    $pw[$kode] = 'Uji!' . bin2hex(random_bytes(9));
    $q('INSERT INTO users (username, email, password_hash, role, nama) VALUES (?, ?, ?, ?, ?)',
        [$kode, "{$kode}@uji.invalid", password_hash($pw[$kode], PASSWORD_DEFAULT), $role, 'UJI ' . $kode]);
    return (int) $pdo->lastInsertId();
};
$masuk = function (string $kode) use ($url, &$pw): KlienUji {
    $k = new KlienUji($url);
    $r = $k->login("{$kode}@uji.invalid", $pw[$kode]);
    if ($r['status'] !== 200) {
        throw new RuntimeException("Login {$kode} gagal: {$r['status']} " . ($r['json']['pesan'] ?? ''));
    }
    $k->cookie['_csrf'] = $r['json']['data']['csrfToken'];
    return $k;
};
/** Kirim dengan token CSRF klien. */
$kirim = function (KlienUji $k, string $m, string $p, $body = null): array {
    $tok = $k->cookie['_csrf'] ?? '';
    $c = $k->cookie;
    unset($k->cookie['_csrf']);
    $r = $k->kirim($m, $p, $body, $m === 'GET' ? [] : ['X-CSRF-Token' => $tok]);
    $k->cookie = $k->cookie + ['_csrf' => $c['_csrf'] ?? ''];
    return $r;
};
/** Pengajar langsung lewat SQL (untuk bagian K sebelum API pengajar diuji). */
$pengajarSql = function (string $kode, string $status = 'Aktif') use ($q, $pdo): int {
    $q('INSERT INTO pengajar (kode, nama, email, mata_pelajaran_id, status) VALUES (?, ?, ?, 1, ?)',
        ["UJI-{$kode}", "UJI Pengajar {$kode}", strtolower($kode) . '@uji.invalid', $status]);
    return (int) $pdo->lastInsertId();
};
$hubungkan = fn (string $tabelProfil, int $profilId, int $userId) => $q("UPDATE {$tabelProfil} SET user_id = ? WHERE id = ?", [$userId, $profilId]);
$err = fn (array $r, string $f) => $r['json']['errors'][$f] ?? null;
$kelasValid = fn (int $pgId, string $nama = 'UJI Kelas A') => ['nama' => $nama, 'mapel' => 'Matematika', 'tingkat' => 'SMP Kelas 8',
    'pengajarId' => $pgId, 'kapasitas' => 5, 'status' => 'Aktif', 'keterangan' => 'Kelas uji'];
$tidakAda = 2_000_000_000;

try {
    $akun('uji-admin', 'admin');
    $admin = $masuk('uji-admin');
    $tamu = new KlienUji($url);

    // =====================================================================
    if ($jalan('K', 'Kelas & Mapel')) {
        cek('Tamu: GET /kelas & /mapel → 401', $tamu->kirim('GET', '/kelas')['status'] === 401 && $tamu->kirim('GET', '/mapel')['status'] === 401);
        $r = $kirim($admin, 'GET', '/mapel');
        $namaMapel = array_column($r['json']['data']['mapel'] ?? [], 'nama');
        cek('GET /mapel → 5 mata pelajaran', $r['status'] === 200 && $namaMapel === ['Matematika', 'Bahasa Inggris', 'IPA', 'IPS', 'Bahasa Indonesia'], implode(', ', $namaMapel));

        $pgA = $pengajarSql('KA');
        $pgB = $pengajarSql('KB');
        $pgNon = $pengajarSql('KN', 'Tidak Aktif');
        $hubungkan('pengajar', $pgA, $akun('uji-k-pga', 'pengajar'));
        $hubungkan('pengajar', $pgB, $akun('uji-k-pgb', 'pengajar'));

        $r = $kirim($admin, 'POST', '/kelas', $kelasValid($pgA));
        $kA = $r['json']['data']['kelas'] ?? [];
        cek('POST /kelas valid → 201', $r['status'] === 201, (string) $r['status'] . ' ' . json_encode($r['json']['errors'] ?? []));
        cek('Bentuk JSON = objek kelas frontend', ($kA['kode'] ?? '') === 'M8' && $kA['tingkat'] === 'SMP Kelas 8' && $kA['mapel'] === 'Matematika'
            && $kA['pengajarId'] === $pgA && $kA['pengajar'] === 'UJI Pengajar KA' && $kA['peserta'] === 0 && $kA['kapasitas'] === 5
            && $kA['keterangan'] === 'Kelas uji' && $kA['status'] === 'Aktif' && is_int($kA['mapelId']), json_encode($kA, JSON_UNESCAPED_UNICODE));
        $idA = (int) ($kA['id'] ?? 0);
        $r = $kirim($admin, 'POST', '/kelas', ['keterangan' => ''] + $kelasValid($pgB, 'UJI Kelas B'));
        $idB = (int) ($r['json']['data']['kelas']['id'] ?? 0);
        cek('Kode kelas boleh sama (A1): dua kelas Matematika 8 sama-sama M8; keterangan kosong → ""',
            ($r['json']['data']['kelas']['kode'] ?? '') === 'M8' && $r['json']['data']['kelas']['keterangan'] === '');

        $r = $kirim($admin, 'POST', '/kelas', []);
        cek('Body kosong → 422 dengan pesan frontend per isian', $r['status'] === 422 && $err($r, 'nama') === 'Nama kelas wajib diisi.'
            && $err($r, 'mapel') === 'Pilih mata pelajaran.' && $err($r, 'tingkat') === 'Pilih tingkat kelas.' && $err($r, 'pengajarId') === 'Pilih pengajar.'
            && $err($r, 'status') === 'Pilih status kelas.' && $err($r, 'kapasitas') === 'Kapasitas wajib diisi.', json_encode($r['json']['errors'] ?? []));
        $cekErr = function (string $judul, array $ubah, string $field, string $pesan) use ($kirim, $admin, $kelasValid, $pgA, $err) {
            $r = $kirim($admin, 'POST', '/kelas', array_merge($kelasValid($pgA, 'UJI Kelas Validasi'), $ubah));
            cek($judul, $r['status'] === 422 && $err($r, $field) === $pesan, $r['status'] . ' ' . ($err($r, $field) ?? json_encode($r['json']['errors'] ?? [])));
        };
        $cekErr('Nama < 3 karakter', ['nama' => 'UJ'], 'nama', 'Nama kelas minimal 3 karakter.');
        $cekErr('Nama > 100 karakter (batas baru B)', ['nama' => 'UJI ' . str_repeat('x', 97)], 'nama', 'Nama kelas maksimal 100 karakter.');
        $cekErr('Nama kembar (tanpa beda huruf besar/kecil)', ['nama' => 'uji kelas a'], 'nama', 'Nama kelas sudah digunakan oleh kelas lain.');
        $cekErr('Mapel tidak dikenal', ['mapel' => 'Fisika'], 'mapel', 'Pilih mata pelajaran.');
        $cekErr('Tingkat tidak dikenal', ['tingkat' => 'SMP Kelas 10'], 'tingkat', 'Pilih tingkat kelas.');
        $cekErr('Pengajar tidak ada', ['pengajarId' => $tidakAda], 'pengajarId', 'Pilih pengajar.');
        $cekErr('Pengajar Tidak Aktif untuk kelas baru', ['pengajarId' => $pgNon], 'pengajarId', 'Pengajar "UJI Pengajar KN" berstatus Tidak Aktif.');
        $cekErr('Kapasitas bukan bilangan bulat', ['kapasitas' => '2.5'], 'kapasitas', 'Kapasitas harus berupa bilangan bulat.');
        $cekErr('Kapasitas 0', ['kapasitas' => 0], 'kapasitas', 'Kapasitas harus lebih dari 0.');
        $cekErr('Keterangan > 255 (batas baru B)', ['keterangan' => str_repeat('k', 256)], 'keterangan', 'Keterangan maksimal 255 karakter.');
        $cekErr('Status tidak dikenal', ['status' => 'Libur'], 'status', 'Pilih status kelas.');
        $r = $kirim($admin, 'POST', '/kelas', ['kapasitas' => '7'] + $kelasValid($pgA, '  UJI Kelas Teks  '));
        cek('Kapasitas berupa teks angka diterima; nama di-trim', $r['status'] === 201 && ($r['json']['data']['kelas']['nama'] ?? '') === 'UJI Kelas Teks' && $r['json']['data']['kelas']['kapasitas'] === 7);
        $idTeks = (int) ($r['json']['data']['kelas']['id'] ?? 0);

        // Ubah
        $r = $kirim($admin, 'PUT', "/kelas/{$idA}", ['mapel' => 'Bahasa Indonesia', 'tingkat' => 'SMP Kelas 9'] + $kelasValid($pgA));
        cek('PUT /kelas → kode dihitung ulang (D9)', $r['status'] === 200 && ($r['json']['data']['kelas']['kode'] ?? '') === 'D9');
        $q('UPDATE kelas SET pengajar_id = ? WHERE id = ?', [$pgNon, $idTeks]);
        $r = $kirim($admin, 'PUT', "/kelas/{$idTeks}", $kelasValid($pgNon, 'UJI Kelas Teks'));
        cek('Pengajar Tidak Aktif tetap boleh bila memang pengajar lama kelas itu', $r['status'] === 200, (string) $r['status']);
        // Kapasitas < peserta terdaftar (peserta lewat SQL)
        foreach ([1, 2, 3] as $i) {
            $q("INSERT INTO peserta (nis, nama, email) VALUES (?, ?, ?)", ["UJIK{$i}", "UJI Peserta K{$i}", "uji-k{$i}@uji.invalid"]);
            $q('INSERT INTO kelas_peserta (kelas_id, peserta_id) VALUES (?, ?)', [$idA, (int) $pdo->lastInsertId()]);
        }
        $r = $kirim($admin, 'PUT', "/kelas/{$idA}", ['kapasitas' => 2] + $kelasValid($pgA));
        cek('Kapasitas < peserta terdaftar → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'kapasitas') === 'Kapasitas tidak boleh lebih kecil dari jumlah peserta terdaftar (3 peserta).', $err($r, 'kapasitas') ?? '');
        $r = $kirim($admin, 'GET', "/kelas/{$idA}");
        cek('Jumlah peserta dihitung dari keanggotaan aktif (3)', ($r['json']['data']['kelas']['peserta'] ?? -1) === 3);
        cek('PUT/DELETE kelas yang tidak ada → 404', $kirim($admin, 'PUT', "/kelas/{$tidakAda}", $kelasValid($pgA))['status'] === 404
            && $kirim($admin, 'DELETE', "/kelas/{$tidakAda}")['status'] === 404);

        // Role
        $pga = $masuk('uji-k-pga');
        $r = $kirim($pga, 'GET', '/kelas');
        $ids = array_column($r['json']['data']['kelas'] ?? [], 'id');
        cek('Pengajar: GET /kelas hanya kelas yang diampu', $r['status'] === 200 && in_array($idA, $ids, true) && !in_array($idB, $ids, true));
        cek('Pengajar: GET /kelas/{kelas lain} → 403', $kirim($pga, 'GET', "/kelas/{$idB}")['status'] === 403);
        cek('Pengajar: POST/PUT/DELETE /kelas → 403', $kirim($pga, 'POST', '/kelas', $kelasValid($pgA, 'UJI Kelas X'))['status'] === 403
            && $kirim($pga, 'PUT', "/kelas/{$idA}", $kelasValid($pgA))['status'] === 403 && $kirim($pga, 'DELETE', "/kelas/{$idA}")['status'] === 403);
        $psK = (int) $satu("SELECT id FROM peserta WHERE email = 'uji-k1@uji.invalid'");
        $hubungkan('peserta', $psK, $akun('uji-k-ps', 'peserta'));
        $psk = $masuk('uji-k-ps');
        $r = $kirim($psk, 'GET', '/kelas');
        cek('Peserta: GET /kelas hanya kelas tempat terdaftar', array_column($r['json']['data']['kelas'] ?? [], 'id') === [$idA]);
        cek('Peserta: kelas lain → 403; POST /kelas → 403', $kirim($psk, 'GET', "/kelas/{$idB}")['status'] === 403 && $kirim($psk, 'POST', '/kelas', $kelasValid($pgA, 'UJI Kelas Y'))['status'] === 403);
        cek('POST /kelas tanpa token CSRF → 403', $admin->kirim('POST', '/kelas', $kelasValid($pgA, 'UJI Kelas Z'))['status'] === 403);

        // Hapus lunak
        $q("INSERT INTO pertemuan (kelas_id, nomor, judul, tanggal) VALUES (?, 1, 'UJI Pertemuan', CURDATE())", [$idA]);
        $r = $kirim($admin, 'DELETE', "/kelas/{$idA}");
        cek('DELETE /kelas → 200, 3 peserta dilepas', $r['status'] === 200 && ($r['json']['data']['pesertaDilepas'] ?? 0) === 3);
        cek('Kelas terhapus tidak tampil (404) dan tidak ada di daftar', $kirim($admin, 'GET', "/kelas/{$idA}")['status'] === 404
            && !in_array($idA, array_column($kirim($admin, 'GET', '/kelas')['json']['data']['kelas'] ?? [], 'id'), true));
        cek('Baris kelas masih ada (soft delete) + riwayat keanggotaan "Keluar" tersimpan',
            $satu('SELECT deleted_at IS NOT NULL FROM kelas WHERE id = ?', [$idA]) == 1
            && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE kelas_id = ? AND status = 'Keluar' AND keluar_pada IS NOT NULL", [$idA]) === 3
            && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE kelas_id = ? AND status = 'Aktif'", [$idA]) === 0);
        cek('Pertemuan kelas yang dihapus tetap tersimpan (tidak dihapus permanen)', (int) $satu('SELECT COUNT(*) FROM pertemuan WHERE kelas_id = ? AND deleted_at IS NULL', [$idA]) === 1);
        cek('Peserta kelas yang dihapus: GET /kelas kosong', ($kirim($psk, 'GET', '/kelas')['json']['data']['kelas'] ?? null) === []);
        $r = $kirim($admin, 'POST', '/kelas', $kelasValid($pgA));
        cek('Nama kelas yang dihapus dapat dipakai lagi', $r['status'] === 201);
    }

    // =====================================================================
    // Nama orang hanya huruf/spasi/titik/apostrof/tanda hubung → angka pada kode diganti huruf (1→b, 2→c, …) khusus di nama
    $pgValid = fn (string $kode, array $ubah = []) => array_merge(['nama' => 'UJI Guru ' . strtr($kode, '0123456789', 'abcdefghij'), 'gelar' => 'S.Pd.',
        'nip' => '19880412 201201 1 ' . str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT), 'email' => "guru-{$kode}@uji.invalid",
        'mapel' => 'IPA', 'status' => 'Aktif'], $ubah);
    if ($jalan('G', 'Pengajar + status profil (T-9)')) {
        cek('Tamu: GET /pengajar → 401', $tamu->kirim('GET', '/pengajar')['status'] === 401);
        $r = $kirim($admin, 'POST', '/pengajar', $pgValid('g1', ['nama' => "  UJI   Guru gb ",'email' => 'GURU-g1@UJI.invalid']));
        $g1 = $r['json']['data']['pengajar'] ?? [];
        $idG1 = (int) ($g1['id'] ?? 0);
        cek('POST /pengajar valid → 201', $r['status'] === 201, $r['status'] . ' ' . json_encode($r['json']['errors'] ?? []));
        cek('Kode PGJ dari ID baris; nama dirapikan; email huruf kecil; bentuk JSON frontend',
            ($g1['kode'] ?? '') === sprintf('PGJ-%03d', $idG1) && $g1['nama'] === 'UJI Guru gb' && $g1['email'] === 'guru-g1@uji.invalid'
            && $g1['gelar'] === 'S.Pd.' && $g1['mapel'] === 'IPA' && $g1['status'] === 'Aktif' && $g1['kelasDiampu'] === [] && $g1['punyaAkun'] === false,
            json_encode($g1, JSON_UNESCAPED_UNICODE));
        $r = $kirim($admin, 'POST', '/pengajar', $pgValid('g2', ['gelar' => '', 'nip' => '']));
        $idG2 = (int) ($r['json']['data']['pengajar']['id'] ?? 0);
        cek('Gelar & NIP kosong → "" (NIP opsional)', $r['status'] === 201 && $r['json']['data']['pengajar']['nip'] === '' && $r['json']['data']['pengajar']['gelar'] === '');
        cek('Kode pengajar berurutan sesuai ID dan tidak bentrok', ($r['json']['data']['pengajar']['kode'] ?? '') === sprintf('PGJ-%03d', $idG2) && $idG2 > $idG1);

        $r = $kirim($admin, 'POST', '/pengajar', []);
        cek('Body kosong → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'nama') === 'Nama pengajar wajib diisi.' && $err($r, 'email') === 'Email wajib diisi.'
            && $err($r, 'mapel') === 'Pilih mata pelajaran.' && $err($r, 'status') === 'Pilih status pengajar.', json_encode($r['json']['errors'] ?? []));
        $cekPg = function (string $judul, array $ubah, string $field, string $pesan) use ($kirim, $admin, $pgValid, $err) {
            $r = $kirim($admin, 'POST', '/pengajar', $pgValid('gv', $ubah));
            cek($judul, $r['status'] === 422 && $err($r, $field) === $pesan, $r['status'] . ' ' . ($err($r, $field) ?? json_encode($r['json']['errors'] ?? [])));
        };
        $g1Nip = $kirim($admin, 'GET', "/pengajar/{$idG1}")['json']['data']['pengajar']['nip'];
        $cekPg('Nama < 3', ['nama' => 'Ab'], 'nama', 'Nama pengajar minimal 3 karakter.');
        $cekPg('Nama > 100 (batas baru B)', ['nama' => 'UJI ' . str_repeat('n', 97)], 'nama', 'Nama pengajar maksimal 100 karakter.');
        $cekPg('Nama kembar', ['nama' => 'uji guru GB'], 'nama', 'Nama pengajar sudah terdaftar.');
        $cekPg('Gelar > 20', ['gelar' => str_repeat('g', 21)], 'gelar', 'Gelar maksimal 20 karakter.');
        $cekPg('NIP bukan 18 digit', ['nip' => '12345'], 'nip', 'NIP harus berisi 18 digit angka (spasi boleh).');
        $cekPg('NIP kembar (spasi diabaikan)', ['nip' => str_replace(' ', '', $g1Nip)], 'nip', 'NIP sudah digunakan pengajar lain.');
        $cekPg('Format email salah', ['email' => 'bukan-email'], 'email', 'Format email tidak valid (contoh: nama@dellearn.id).');
        $cekPg('Email kembar', ['email' => 'Guru-G1@uji.invalid'], 'email', 'Email sudah digunakan pengajar lain.');
        $cekPg('Mapel tidak dikenal', ['mapel' => 'Kimia'], 'mapel', 'Pilih mata pelajaran.');

        // Pengajar mengampu kelas → tidak bisa Tidak Aktif / dihapus
        $r = $kirim($admin, 'POST', '/kelas', $kelasValid($idG1, 'UJI Kelas G'));
        $idKG = (int) ($r['json']['data']['kelas']['id'] ?? 0);
        $r = $kirim($admin, 'GET', "/pengajar/{$idG1}");
        cek('kelasDiampu terisi', ($r['json']['data']['pengajar']['kelasDiampu'] ?? []) === [['id' => $idKG, 'nama' => 'UJI Kelas G', 'status' => 'Aktif']]);
        $r = $kirim($admin, 'PUT', "/pengajar/{$idG1}", $pgValid('g1', ['nip' => $g1Nip, 'status' => 'Tidak Aktif']));
        cek('Tidak Aktif ditolak bila masih mengampu kelas Aktif', $r['status'] === 422 && $err($r, 'status') === 'Pengajar masih mengampu 1 kelas aktif. Ganti pengajar kelas tersebut di Data Kelas terlebih dahulu.', $err($r, 'status') ?? '');
        $r = $kirim($admin, 'DELETE', "/pengajar/{$idG1}");
        cek('DELETE pengajar yang mengampu kelas → 409 (pesan frontend)', $r['status'] === 409 && str_contains($r['json']['pesan'] ?? '', 'tidak dapat dihapus karena masih mengampu 1 kelas (UJI Kelas G)'), $r['json']['pesan'] ?? '');
        $r = $kirim($admin, 'PUT', "/pengajar/{$idG1}", $pgValid('g1', ['nip' => $g1Nip, 'nama' => 'UJI Guru GB Baru', 'mapel' => 'IPS']));
        cek('PUT /pengajar mengubah data; kode tetap', $r['status'] === 200 && $r['json']['data']['pengajar']['nama'] === 'UJI Guru GB Baru'
            && $r['json']['data']['pengajar']['mapel'] === 'IPS' && $r['json']['data']['pengajar']['kode'] === sprintf('PGJ-%03d', $idG1));
        cek('Nama pengajar baru langsung tampil di kelas', ($kirim($admin, 'GET', "/kelas/{$idKG}")['json']['data']['kelas']['pengajar'] ?? '') === 'UJI Guru GB Baru');

        // Akses pengajar terhadap data pengajar
        $hubungkan('pengajar', $idG1, $akun('uji-g1', 'pengajar'));
        $g1k = $masuk('uji-g1');
        $r = $kirim($g1k, 'GET', "/pengajar/{$idG1}");
        cek('Pengajar: lihat datanya sendiri → 200 (tanpa punyaAkun)', $r['status'] === 200 && !array_key_exists('punyaAkun', $r['json']['data']['pengajar']));
        cek('Pengajar: data pengajar lain → 403; daftar pengajar → 403', $kirim($g1k, 'GET', "/pengajar/{$idG2}")['status'] === 403 && $kirim($g1k, 'GET', '/pengajar')['status'] === 403);
        cek('Pengajar: tambah/ubah/hapus pengajar → 403', $kirim($g1k, 'POST', '/pengajar', $pgValid('gx'))['status'] === 403
            && $kirim($g1k, 'PUT', "/pengajar/{$idG1}", $pgValid('g1'))['status'] === 403 && $kirim($g1k, 'DELETE', "/pengajar/{$idG2}")['status'] === 403);
        $r = $kirim($admin, 'GET', '/pengajar');
        $baris = array_values(array_filter($r['json']['data']['pengajar'] ?? [], fn ($p) => $p['id'] === $idG1));
        cek('Admin: daftar pengajar berisi punyaAkun = true setelah akun dihubungkan', $r['status'] === 200 && ($baris[0]['punyaAkun'] ?? null) === true);

        // T-9: profil Tidak Aktif tidak boleh login & session berjalan berakhir
        $kirim($admin, 'PUT', "/kelas/{$idKG}", $kelasValid($idG2, 'UJI Kelas G'));   // pindahkan kelas agar boleh Tidak Aktif
        $r = $kirim($admin, 'PUT', "/pengajar/{$idG1}", $pgValid('g1', ['nip' => $g1Nip, 'nama' => 'UJI Guru GB Baru', 'status' => 'Tidak Aktif']));
        cek('Setelah kelas dipindah, pengajar boleh Tidak Aktif', $r['status'] === 200 && $r['json']['data']['pengajar']['status'] === 'Tidak Aktif');
        cek('T-9: session pengajar yang sedang login langsung berakhir (401)', $kirim($g1k, 'GET', '/auth/me')['status'] === 401);
        $r = (new KlienUji($url))->login('uji-g1@uji.invalid', $pw['uji-g1']);
        cek('T-9: pengajar Tidak Aktif tidak dapat login (403) walau akun login Aktif', $r['status'] === 403 && ($r['json']['pesan'] ?? '') === 'Akun Anda tidak aktif. Hubungi Admin.');
        $r = (new KlienUji($url))->login('uji-g1@uji.invalid', 'salah-salah');
        cek('T-9: password salah tetap 401 (status profil tidak bocor)', $r['status'] === 401);
        $kelasNon = $kirim($admin, 'POST', '/kelas', $kelasValid($idG1, 'UJI Kelas Non'));
        cek('Pengajar Tidak Aktif tidak dapat ditugaskan ke kelas baru', $kelasNon['status'] === 422 && $err($kelasNon, 'pengajarId') === 'Pengajar "UJI Guru GB Baru" berstatus Tidak Aktif.');

        // Hapus lunak pengajar
        $r = $kirim($admin, 'DELETE', "/pengajar/{$idG1}");
        cek('DELETE pengajar tanpa kelas → 200 (hapus lunak)', $r['status'] === 200 && $satu('SELECT deleted_at IS NOT NULL FROM pengajar WHERE id = ?', [$idG1]) == 1);
        cek('Pengajar terhapus → 404 dan tidak di daftar', $kirim($admin, 'GET', "/pengajar/{$idG1}")['status'] === 404
            && !in_array($idG1, array_column($kirim($admin, 'GET', '/pengajar')['json']['data']['pengajar'] ?? [], 'id'), true));
        $q("UPDATE pengajar SET status = 'Aktif' WHERE id = ?", [$idG1]);
        $r = (new KlienUji($url))->login('uji-g1@uji.invalid', $pw['uji-g1']);
        cek('Akun pengajar yang dihapus tidak dapat login', $r['status'] === 403);
        $r = $kirim($admin, 'POST', '/pengajar', $pgValid('g3', ['nama' => 'UJI Guru GB Baru', 'email' => 'guru-g1@uji.invalid', 'nip' => $g1Nip]));
        cek('Nama/email/NIP pengajar terhapus dapat dipakai lagi; kode TIDAK dipakai ulang', $r['status'] === 201
            && $r['json']['data']['pengajar']['kode'] !== sprintf('PGJ-%03d', $idG1), $r['status'] . ' ' . json_encode($r['json']['errors'] ?? []));
        cek('PUT/DELETE pengajar tidak ada → 404', $kirim($admin, 'PUT', "/pengajar/{$tidakAda}", $pgValid('gz'))['status'] === 404
            && $kirim($admin, 'DELETE', "/pengajar/{$tidakAda}")['status'] === 404);
    }

    // =====================================================================
    $psValid = fn (string $kode, $kelasId, array $ubah = []) => array_merge(['nama' => 'UJI Siswa ' . strtr($kode, '0123456789', 'abcdefghij'), 'email' => "siswa-{$kode}@uji.invalid",
        'sekolah' => 'SMPN 1 Uji', 'kelasId' => $kelasId, 'status' => 'Aktif', 'gender' => ''], $ubah);
    if ($jalan('P', 'Peserta + keanggotaan kelas')) {
        $pgP1 = $pengajarSql('P1');
        $pgP2 = $pengajarSql('P2');
        $hubungkan('pengajar', $pgP1, $akun('uji-p-pg1', 'pengajar'));
        $kP1 = (int) ($kirim($admin, 'POST', '/kelas', ['kapasitas' => 2] + $kelasValid($pgP1, 'UJI Kelas P1'))['json']['data']['kelas']['id'] ?? 0);
        $kP2 = (int) ($kirim($admin, 'POST', '/kelas', $kelasValid($pgP2, 'UJI Kelas P2'))['json']['data']['kelas']['id'] ?? 0);

        cek('Tamu: GET /peserta → 401', $tamu->kirim('GET', '/peserta')['status'] === 401);
        $r = $kirim($admin, 'POST', '/peserta', $psValid('a', $kP1, ['nama' => ' UJI   Siswa a ', 'email' => 'Siswa-A@UJI.invalid']));
        $pa = $r['json']['data']['peserta'] ?? [];
        $idPa = (int) ($pa['id'] ?? 0);
        cek('POST /peserta valid → 201', $r['status'] === 201, $r['status'] . ' ' . json_encode($r['json']['errors'] ?? []));
        cek('Bentuk JSON = objek peserta frontend (nama dirapikan, email huruf kecil, gender "")', preg_match('/^\d+$/', $pa['nis'] ?? '') === 1
            && $pa['nama'] === 'UJI Siswa a' && $pa['email'] === 'siswa-a@uji.invalid' && $pa['kelasId'] === $kP1 && $pa['gender'] === ''
            && $pa['sekolah'] === 'SMPN 1 Uji' && $pa['status'] === 'Aktif' && $pa['punyaAkun'] === false, json_encode($pa, JSON_UNESCAPED_UNICODE));
        $r = $kirim($admin, 'POST', '/peserta', $psValid('b', $kP1, ['gender' => 'Perempuan']));
        $pb = $r['json']['data']['peserta'] ?? [];
        $idPb = (int) ($pb['id'] ?? 0);
        cek('NIS peserta berikutnya = NIS terbesar + 1', (int) ($pb['nis'] ?? 0) === (int) $pa['nis'] + 1, ($pa['nis'] ?? '') . ' → ' . ($pb['nis'] ?? ''));
        cek('Jumlah peserta kelas ikut bertambah (2)', ($kirim($admin, 'GET', "/kelas/{$kP1}")['json']['data']['kelas']['peserta'] ?? 0) === 2);

        $r = $kirim($admin, 'POST', '/peserta', []);
        cek('Body kosong → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'nama') === 'Nama peserta wajib diisi.' && $err($r, 'email') === 'Email wajib diisi.'
            && $err($r, 'kelasId') === 'Pilih kelas bimbel atau "Belum ada kelas".' && $err($r, 'status') === 'Pilih status peserta.', json_encode($r['json']['errors'] ?? []));
        $cekPs = function (string $judul, array $ubah, string $field, string $pesan) use ($kirim, $admin, $psValid, $kP2, $err) {
            $r = $kirim($admin, 'POST', '/peserta', $psValid('v', $kP2, $ubah));
            cek($judul, $r['status'] === 422 && $err($r, $field) === $pesan, $r['status'] . ' ' . ($err($r, $field) ?? json_encode($r['json']['errors'] ?? [])));
        };
        $cekPs('Nama < 3', ['nama' => 'Ab'], 'nama', 'Nama peserta minimal 3 karakter.');
        $cekPs('Nama > 100 (batas baru B)', ['nama' => 'UJI ' . str_repeat('s', 97)], 'nama', 'Nama peserta maksimal 100 karakter.');
        $cekPs('Format email salah', ['email' => 'siswa@uji'], 'email', 'Format email tidak valid (contoh: nama@email.com).');
        $cekPs('Email kembar (tanpa beda huruf besar/kecil)', ['email' => 'SISWA-a@uji.invalid'], 'email', 'Email sudah digunakan peserta lain.');
        $cekPs('Asal sekolah > 60', ['sekolah' => str_repeat('s', 61)], 'sekolah', 'Asal sekolah maksimal 60 karakter.');
        $cekPs('Gender tidak dikenal', ['gender' => 'L'], 'gender', 'Pilih gender: Laki-laki atau Perempuan.');
        $cekPs('Kelas kosong ("")', ['kelasId' => ''], 'kelasId', 'Pilih kelas bimbel atau "Belum ada kelas".');
        $cekPs('Kelas tidak ada', ['kelasId' => $tidakAda], 'kelasId', 'Kelas tidak ditemukan.');
        $r = $kirim($admin, 'POST', '/peserta', $psValid('c', $kP1));
        cek('Kelas penuh → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'kelasId') === 'Kelas "UJI Kelas P1" sudah penuh (2/2 peserta).', $err($r, 'kelasId') ?? '');
        $r = $kirim($admin, 'POST', '/peserta', $psValid('c', null));
        $idPc = (int) ($r['json']['data']['peserta']['id'] ?? 0);
        cek('kelasId null → "Belum ada kelas"', $r['status'] === 201 && $r['json']['data']['peserta']['kelasId'] === null);
        cek('GET /peserta?kelasId=none berisi peserta tanpa kelas', in_array($idPc, array_column($kirim($admin, 'GET', '/peserta?kelasId=none')['json']['data']['peserta'] ?? [], 'id'), true));
        cek('GET /peserta?kelasId=abc → 422', $kirim($admin, 'GET', '/peserta?kelasId=abc')['status'] === 422);

        // Pindah kelas lewat PUT
        $r = $kirim($admin, 'PUT', "/peserta/{$idPb}", $psValid('b', $kP1, ['nama' => 'UJI Siswa B Ubah', 'gender' => 'Perempuan']));
        cek('PUT tanpa pindah kelas di kelas yang penuh → 200 (tidak dihitung penuh)', $r['status'] === 200 && $r['json']['data']['peserta']['nama'] === 'UJI Siswa B Ubah');
        $r = $kirim($admin, 'PUT', "/peserta/{$idPa}", $psValid('a', $kP2));
        cek('PUT kelasId lain → pindah kelas', $r['status'] === 200 && $r['json']['data']['peserta']['kelasId'] === $kP2);
        cek('Riwayat: keanggotaan lama "Keluar" (+ waktu), baru "Aktif"',
            (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE peserta_id = ? AND kelas_id = ? AND status = 'Keluar' AND keluar_pada IS NOT NULL", [$idPa, $kP1]) === 1
            && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE peserta_id = ? AND status = 'Aktif'", [$idPa]) === 1);
        $r = $kirim($admin, 'PUT', "/peserta/{$idPc}", $psValid('c', $kP1));
        cek('Setelah satu peserta pindah, kelas P1 punya tempat lagi', $r['status'] === 200 && $r['json']['data']['peserta']['kelasId'] === $kP1);
        $r = $kirim($admin, 'PUT', "/peserta/{$idPa}", $psValid('a', $kP1));
        cek('Pindah ke kelas yang penuh → 422', $r['status'] === 422 && $err($r, 'kelasId') === 'Kelas "UJI Kelas P1" sudah penuh (2/2 peserta).');
        $r = $kirim($admin, 'PUT', "/peserta/{$idPa}", $psValid('a', null));
        cek('PUT kelasId null → keluar kelas (Belum ada kelas)', $r['status'] === 200 && $r['json']['data']['peserta']['kelasId'] === null
            && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE peserta_id = ? AND status = 'Aktif'", [$idPa]) === 0);
        $kirim($admin, 'PUT', "/peserta/{$idPa}", $psValid('a', $kP2));
        cek('PUT/DELETE peserta tidak ada → 404', $kirim($admin, 'PUT', "/peserta/{$tidakAda}", $psValid('z', null))['status'] === 404
            && $kirim($admin, 'DELETE', "/peserta/{$tidakAda}")['status'] === 404);

        // Akses Pengajar
        $pg1 = $masuk('uji-p-pg1');
        $r = $kirim($pg1, 'GET', '/peserta');
        $ids = array_column($r['json']['data']['peserta'] ?? [], 'id');
        sort($ids);
        $harap = [$idPb, $idPc];
        sort($harap);
        cek('Pengajar: GET /peserta hanya peserta aktif di kelas yang diampu', $r['status'] === 200 && $ids === $harap, json_encode($ids));
        cek('Pengajar: tanpa punyaAkun', !array_key_exists('punyaAkun', $r['json']['data']['peserta'][0] ?? ['punyaAkun' => 1]));
        cek('Pengajar: detail peserta kelasnya → 200; peserta kelas lain → 403', $kirim($pg1, 'GET', "/peserta/{$idPb}")['status'] === 200
            && $kirim($pg1, 'GET', "/peserta/{$idPa}")['status'] === 403);
        cek('Pengajar: GET /kelas/{kelasnya}/peserta → 200; kelas lain → 403', count($kirim($pg1, 'GET', "/kelas/{$kP1}/peserta")['json']['data']['peserta'] ?? []) === 2
            && $kirim($pg1, 'GET', "/kelas/{$kP2}/peserta")['status'] === 403);
        cek('Pengajar: GET /peserta?kelasId={kelas lain} → 403', $kirim($pg1, 'GET', "/peserta?kelasId={$kP2}")['status'] === 403);
        cek('Pengajar: tambah/ubah/hapus peserta → 403', $kirim($pg1, 'POST', '/peserta', $psValid('x', null))['status'] === 403
            && $kirim($pg1, 'PUT', "/peserta/{$idPb}", $psValid('b', $kP1))['status'] === 403 && $kirim($pg1, 'DELETE', "/peserta/{$idPb}")['status'] === 403);

        // Akses Peserta + T-9
        $hubungkan('peserta', $idPb, $akun('uji-p-ps', 'peserta'));
        $psk = $masuk('uji-p-ps');
        $r = $kirim($psk, 'GET', '/peserta');
        cek('Peserta: GET /peserta hanya dirinya', array_column($r['json']['data']['peserta'] ?? [], 'id') === [$idPb]);
        cek('Peserta: data dirinya → 200; peserta lain (sekelas pun) → 403', $kirim($psk, 'GET', "/peserta/{$idPb}")['status'] === 200
            && $kirim($psk, 'GET', "/peserta/{$idPc}")['status'] === 403);
        cek('Peserta: daftar peserta kelasnya sendiri → 403', $kirim($psk, 'GET', "/kelas/{$kP1}/peserta")['status'] === 403);
        cek('Admin melihat punyaAkun = true', ($kirim($admin, 'GET', "/peserta/{$idPb}")['json']['data']['peserta']['punyaAkun'] ?? null) === true);
        $r = $kirim($admin, 'PUT', "/peserta/{$idPb}", $psValid('b', $kP1, ['nama' => 'UJI Siswa B Ubah', 'status' => 'Tidak Aktif']));
        cek('Peserta diubah Tidak Aktif → 200', $r['status'] === 200 && $r['json']['data']['peserta']['status'] === 'Tidak Aktif');
        cek('T-9: session peserta Tidak Aktif langsung berakhir (401)', $kirim($psk, 'GET', '/auth/me')['status'] === 401);
        $r = (new KlienUji($url))->login('uji-p-ps@uji.invalid', $pw['uji-p-ps']);
        cek('T-9: peserta Tidak Aktif tidak dapat login (403)', $r['status'] === 403 && ($r['json']['pesan'] ?? '') === 'Akun Anda tidak aktif. Hubungi Admin.');
        cek('Peserta Tidak Aktif tetap terhitung di kelasnya (sama dengan frontend)', ($kirim($admin, 'GET', "/kelas/{$kP1}")['json']['data']['kelas']['peserta'] ?? 0) === 2);

        // Hapus lunak peserta: nilai & riwayat tetap
        $q('INSERT INTO nilai (peserta_id, kelas_id, nilai_tugas, sumber) VALUES (?, ?, 80, \'manual\')', [$idPc, $kP1]);
        $nisC = $kirim($admin, 'GET', "/peserta/{$idPc}")['json']['data']['peserta']['nis'];
        $r = $kirim($admin, 'DELETE', "/peserta/{$idPc}");
        cek('DELETE /peserta → 200 (hapus lunak)', $r['status'] === 200 && $satu('SELECT deleted_at IS NOT NULL FROM peserta WHERE id = ?', [$idPc]) == 1);
        cek('Peserta terhapus → 404 & tidak di daftar; kelas berkurang (1)', $kirim($admin, 'GET', "/peserta/{$idPc}")['status'] === 404
            && !in_array($idPc, array_column($kirim($admin, 'GET', '/peserta')['json']['data']['peserta'] ?? [], 'id'), true)
            && ($kirim($admin, 'GET', "/kelas/{$kP1}")['json']['data']['kelas']['peserta'] ?? 0) === 1);
        cek('Nilai peserta yang dihapus TIDAK ikut terhapus; keanggotaan → Keluar', (int) $satu('SELECT COUNT(*) FROM nilai WHERE peserta_id = ?', [$idPc]) === 1
            && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE peserta_id = ? AND status = 'Aktif'", [$idPc]) === 0);
        $r = $kirim($admin, 'POST', '/peserta', $psValid('c', null));
        cek('Email peserta terhapus dapat dipakai lagi; NIS TIDAK dipakai ulang', $r['status'] === 201 && (int) $r['json']['data']['peserta']['nis'] > (int) $nisC, ($nisC ?? '') . ' → ' . ($r['json']['data']['peserta']['nis'] ?? ''));
    }

    // =====================================================================
    $hari = fn (int $n) => (new DateTimeImmutable('today'))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
    $ptValid = fn (int $nomor, int $geser, array $ubah = []) => array_merge(['nomor' => $nomor, 'judul' => "UJI Topik {$nomor}",
        'tanggal' => $hari($geser), 'status' => 'Belum Dimulai', 'komponen' => []], $ubah);
    if ($jalan('T', 'Pertemuan')) {
        $pgT1 = $pengajarSql('T1');
        $pgT2 = $pengajarSql('T2');
        $hubungkan('pengajar', $pgT1, $akun('uji-t-pg1', 'pengajar'));
        $hubungkan('pengajar', $pgT2, $akun('uji-t-pg2', 'pengajar'));
        $kT1 = (int) ($kirim($admin, 'POST', '/kelas', $kelasValid($pgT1, 'UJI Kelas T1'))['json']['data']['kelas']['id'] ?? 0);
        $kT2 = (int) ($kirim($admin, 'POST', '/kelas', $kelasValid($pgT2, 'UJI Kelas T2'))['json']['data']['kelas']['id'] ?? 0);
        $psT = (int) ($kirim($admin, 'POST', '/peserta', $psValid('t', $kT1))['json']['data']['peserta']['id'] ?? 0);
        $hubungkan('peserta', $psT, $akun('uji-t-ps', 'peserta'));
        $t1 = $masuk('uji-t-pg1');
        $t2 = $masuk('uji-t-pg2');
        $pst = $masuk('uji-t-ps');

        // Jadwal: P1 = H-10, P2 = H-3, P3 = H+4 (pertemuan terakhir)
        $r = $kirim($t1, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(1, -10));
        $p1 = (int) ($r['json']['data']['pertemuan']['id'] ?? 0);
        cek('Pengajar pengampu: POST pertemuan → 201', $r['status'] === 201, $r['status'] . ' ' . json_encode($r['json']['errors'] ?? []));
        $r = $kirim($admin, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(2, -3, ['judul' => '  UJI   Topik 2 ', 'komponen' => ['kuis', 'pretest', 'asal', 'kuis']]));
        $pt2 = $r['json']['data']['pertemuan'] ?? [];
        $p2 = (int) ($pt2['id'] ?? 0);
        cek('Admin: POST pertemuan → 201; judul dirapikan; komponen urutan baku tanpa kunci asing; modeAkses bawaan otomatis',
            $r['status'] === 201 && $pt2['judul'] === 'UJI Topik 2' && $pt2['komponen'] === ['pretest', 'kuis'] && $pt2['modeAkses'] === 'otomatis',
            json_encode($pt2, JSON_UNESCAPED_UNICODE));
        $p3 = (int) ($kirim($t1, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(3, 4))['json']['data']['pertemuan']['id'] ?? 0);
        $r = $kirim($admin, 'GET', "/kelas/{$kT1}/pertemuan");
        $daftar = array_column($r['json']['data']['pertemuan'] ?? [], null, 'id');
        cek('GET /kelas/{id}/pertemuan urut nomor + hariIni = tanggal server', array_column($r['json']['data']['pertemuan'] ?? [], 'nomor') === [1, 2, 3]
            && ($r['json']['data']['hariIni'] ?? '') === $hari(0));
        cek('Jadwal & status efektif P1 (H-10): selesai sehari sebelum P2 → Selesai',
            ($daftar[$p1]['jadwal'] ?? null) === ['mulai' => $hari(-10), 'selesai' => $hari(-4)] && $daftar[$p1]['statusEfektif'] === 'Selesai');
        cek('P2 (H-3): selesai min(P3−1, mulai+6) → Berjalan', ($daftar[$p2]['jadwal'] ?? null) === ['mulai' => $hari(-3), 'selesai' => $hari(3)] && $daftar[$p2]['statusEfektif'] === 'Berjalan');
        cek('P3 (H+4, terakhir): maks 7 hari → Belum Dimulai', ($daftar[$p3]['jadwal'] ?? null) === ['mulai' => $hari(4), 'selesai' => $hari(10)] && $daftar[$p3]['statusEfektif'] === 'Belum Dimulai');
        cek('Status tersimpan tidak berubah oleh jadwal (otomatis)', $daftar[$p1]['status'] === 'Belum Dimulai');

        // Validasi
        $r = $kirim($admin, 'POST', "/kelas/{$kT1}/pertemuan", []);
        cek('Body kosong → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'nomor') === 'Nomor pertemuan wajib diisi.' && $err($r, 'judul') === 'Topik pertemuan wajib diisi.'
            && $err($r, 'tanggal') === 'Tanggal pertemuan wajib diisi.' && $err($r, 'status') === 'Pilih status pertemuan.', json_encode($r['json']['errors'] ?? []));
        $cekPt = function (string $judul, array $ubah, string $field, string $pesan) use ($kirim, $admin, $ptValid, $kT1, $err) {
            $r = $kirim($admin, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(9, 20, $ubah));
            cek($judul, $r['status'] === 422 && $err($r, $field) === $pesan, $r['status'] . ' ' . ($err($r, $field) ?? json_encode($r['json']['errors'] ?? [])));
        };
        $cekPt('Nomor 31', ['nomor' => 31], 'nomor', 'Nomor pertemuan harus bilangan bulat 1–30.');
        $cekPt('Nomor bukan angka', ['nomor' => 'dua'], 'nomor', 'Nomor pertemuan harus bilangan bulat 1–30.');
        $cekPt('Nomor sudah ada di kelas', ['nomor' => 2], 'nomor', 'Pertemuan 2 sudah ada di kelas UJI Kelas T1.');
        $cekPt('Topik < 3', ['judul' => 'Ab'], 'judul', 'Topik pertemuan minimal 3 karakter.');
        $cekPt('Topik > 80', ['judul' => str_repeat('t', 81)], 'judul', 'Topik pertemuan maksimal 80 karakter.');
        $cekPt('Tanggal tidak ada (30 Februari)', ['tanggal' => '2027-02-30'], 'tanggal', 'Tanggal tidak valid.');
        $cekPt('Mode akses tidak dikenal', ['modeAkses' => 'bebas'], 'modeAkses', 'Pilih mode akses.');
        $cekPt('Manual + Selesai butuh 5 komponen', ['modeAkses' => 'manual', 'status' => 'Selesai', 'komponen' => ['pretest', 'modul']], 'komponen',
            'Pertemuan berstatus Selesai harus memiliki kelima komponen (Pretest sampai Kuis).');
        $r = $kirim($admin, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(4, 30, ['modeAkses' => 'otomatis', 'status' => 'Selesai']));
        cek('Otomatis + Selesai tanpa komponen diterima (aturan hanya untuk manual)', $r['status'] === 201);
        $p4 = (int) ($r['json']['data']['pertemuan']['id'] ?? 0);

        // Atur akses (override)
        $r = $kirim($t1, 'PUT', "/pertemuan/{$p3}/akses", ['modeAkses' => 'manual', 'status' => 'Berjalan']);
        cek('PUT akses manual Berjalan → status efektif Berjalan (buka kembali)', $r['status'] === 200 && $r['json']['data']['pertemuan']['statusEfektif'] === 'Berjalan'
            && $r['json']['data']['pertemuan']['modeAkses'] === 'manual' && $r['json']['data']['pertemuan']['tanggal'] === $hari(4));
        $r = $kirim($t1, 'PUT', "/pertemuan/{$p3}", $ptValid(3, 4, ['judul' => 'UJI Topik 3 Ubah', 'status' => 'Berjalan']));
        cek('PUT pertemuan tanpa modeAkses → mode lama (manual) dipertahankan', $r['status'] === 200 && $r['json']['data']['pertemuan']['modeAkses'] === 'manual'
            && $r['json']['data']['pertemuan']['judul'] === 'UJI Topik 3 Ubah');
        $r = $kirim($t1, 'PUT', "/pertemuan/{$p3}/akses", ['modeAkses' => 'otomatis']);
        cek('Kembali ke otomatis → ikut jadwal lagi (Belum Dimulai)', $r['status'] === 200 && $r['json']['data']['pertemuan']['statusEfektif'] === 'Belum Dimulai');
        $r = $kirim($t1, 'PUT', "/pertemuan/{$p3}/akses", ['modeAkses' => 'manual', 'status' => 'Libur']);
        cek('Akses tidak valid → 422 "Pilih mode akses dan status yang valid."', $r['status'] === 422 && ($r['json']['pesan'] ?? '') === 'Pilih mode akses dan status yang valid.');

        // Akses lintas kelas & role
        cek('Pengajar lain: daftar/detail pertemuan kelas lain → 403', $kirim($t2, 'GET', "/kelas/{$kT1}/pertemuan")['status'] === 403
            && $kirim($t2, 'GET', "/pertemuan/{$p1}")['status'] === 403);
        cek('Pengajar lain: tambah/ubah/akses/hapus pertemuan kelas lain → 403', $kirim($t2, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(8, 40))['status'] === 403
            && $kirim($t2, 'PUT', "/pertemuan/{$p1}", $ptValid(1, -10))['status'] === 403 && $kirim($t2, 'PUT', "/pertemuan/{$p1}/akses", ['modeAkses' => 'otomatis'])['status'] === 403
            && $kirim($t2, 'DELETE', "/pertemuan/{$p1}")['status'] === 403);
        cek('Pertemuan tidak ada: pengajar 403 (tidak dibocorkan), admin 404', $kirim($t1, 'GET', "/pertemuan/{$tidakAda}")['status'] === 403
            && $kirim($admin, 'GET', "/pertemuan/{$tidakAda}")['status'] === 404);
        $r = $kirim($pst, 'GET', "/kelas/{$kT1}/pertemuan");
        cek('Peserta: lihat pertemuan kelasnya (+ status efektif) → 200', $r['status'] === 200 && count($r['json']['data']['pertemuan'] ?? []) === 4
            && $kirim($pst, 'GET', "/pertemuan/{$p2}")['status'] === 200);
        cek('Peserta: pertemuan kelas lain → 403', $kirim($pst, 'GET', "/kelas/{$kT2}/pertemuan")['status'] === 403);
        cek('Peserta: tambah/ubah/akses/hapus pertemuan → 403', $kirim($pst, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(8, 40))['status'] === 403
            && $kirim($pst, 'PUT', "/pertemuan/{$p2}", $ptValid(2, -3))['status'] === 403 && $kirim($pst, 'PUT', "/pertemuan/{$p2}/akses", ['modeAkses' => 'manual', 'status' => 'Selesai'])['status'] === 403
            && $kirim($pst, 'DELETE', "/pertemuan/{$p2}")['status'] === 403);
        cek('POST pertemuan tanpa token CSRF → 403', $t1->kirim('POST', "/kelas/{$kT1}/pertemuan", $ptValid(8, 40))['status'] === 403);

        // Hapus: konten dilepas (tidak dihapus), nilai tetap
        $q("INSERT INTO modul (kelas_id, pertemuan_id, judul, deskripsi, format, status) VALUES (?, ?, 'UJI Modul', 'Deskripsi modul uji.', 'Tulis Materi', 'Draft')", [$kT1, $p1]);
        $modulId = (int) $pdo->lastInsertId();
        $q("INSERT INTO tugas (kelas_id, pertemuan_id, judul, metode, deadline, status) VALUES (?, ?, 'UJI Tugas', 'ketik', NOW(), 'Draft')", [$kT1, $p1]);
        $tugasId = (int) $pdo->lastInsertId();
        $q("INSERT INTO evaluasi (kelas_id, pertemuan_id, jenis, judul, status) VALUES (?, ?, 'latihan', 'UJI Latihan', 'Draft')", [$kT1, $p1]);
        $evalId = (int) $pdo->lastInsertId();
        $q('INSERT INTO nilai (peserta_id, kelas_id, nilai_kuis, sumber) VALUES (?, ?, 77, \'manual\')', [$psT, $kT1]);
        $r = $kirim($t1, 'DELETE', "/pertemuan/{$p1}");
        cek('DELETE pertemuan → 200, konten dilepas (modul 1, evaluasi 1, tugas 1)', $r['status'] === 200
            && ($r['json']['data']['kontenDilepas'] ?? []) === ['modul' => 1, 'evaluasi' => 1, 'tugas' => 1], json_encode($r['json']['data'] ?? []));
        cek('Konten TIDAK dihapus: modul/tugas/evaluasi masih ada dengan pertemuan_id NULL',
            $satu('SELECT COUNT(*) FROM modul WHERE id = ? AND pertemuan_id IS NULL', [$modulId]) == 1
            && $satu('SELECT COUNT(*) FROM tugas WHERE id = ? AND pertemuan_id IS NULL', [$tugasId]) == 1
            && $satu('SELECT COUNT(*) FROM evaluasi WHERE id = ? AND pertemuan_id IS NULL', [$evalId]) == 1);
        cek('Nilai peserta tidak terpengaruh', (int) $satu('SELECT COUNT(*) FROM nilai WHERE peserta_id = ? AND kelas_id = ?', [$psT, $kT1]) === 1);
        cek('Pertemuan terhapus (lunak): 404 & tidak di daftar; baris masih ada', $kirim($admin, 'GET', "/pertemuan/{$p1}")['status'] === 404
            && !in_array($p1, array_column($kirim($admin, 'GET', "/kelas/{$kT1}/pertemuan")['json']['data']['pertemuan'] ?? [], 'id'), true)
            && $satu('SELECT deleted_at IS NOT NULL FROM pertemuan WHERE id = ?', [$p1]) == 1);
        $r = $kirim($t1, 'POST', "/kelas/{$kT1}/pertemuan", $ptValid(1, -10));
        cek('Nomor pertemuan yang dihapus dapat dipakai lagi', $r['status'] === 201);
        $r = $kirim($admin, 'GET', "/kelas/{$kT1}/pertemuan");
        $p2Baru = array_values(array_filter($r['json']['data']['pertemuan'] ?? [], fn ($p) => $p['id'] === $p2))[0] ?? [];
        cek('Jadwal dihitung ulang dari pertemuan yang masih ada', ($p2Baru['statusEfektif'] ?? '') === 'Berjalan');
        $kirim($admin, 'DELETE', "/kelas/{$kT1}");
        cek('Kelas dihapus → pertemuannya tidak dapat diakses (404), baris tetap ada', $kirim($admin, 'GET', "/pertemuan/{$p4}")['status'] === 404
            && $kirim($admin, 'GET', "/kelas/{$kT1}/pertemuan")['status'] === 404 && $satu('SELECT deleted_at IS NULL FROM pertemuan WHERE id = ?', [$p4]) == 1);
    }

    // =====================================================================
    if ($jalan('X', 'Penambahan data bersamaan oleh beberapa admin (paralel)')) {
        if (!$pakaiUrl) {
            echo "  [LEWAT] memerlukan --url Apache (server PHP bawaan melayani request satu per satu)\n";
            $dilewati++;
        } else {
            // 8 admin dengan session berbeda (PHP mengunci file session per pengguna; session berbeda = benar-benar paralel)
            $admins = [];
            for ($i = 1; $i <= 8; $i++) {
                $akun("uji-x-adm{$i}", 'admin');
                $admins[] = $masuk("uji-x-adm{$i}");
            }
            /** Kirim semua request sekaligus (curl_multi). Hasil: list [status, json]. */
            $paralel = function (array $daftar) use ($url): array {
                $mh = curl_multi_init();
                $hs = [];
                foreach ($daftar as $i => [$k, $m, $p, $b]) {
                    $cookie = $k->cookie;
                    $tok = $cookie['_csrf'] ?? '';
                    unset($cookie['_csrf']);
                    $h = curl_init($url . $p);
                    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                        CURLOPT_POSTFIELDS => json_encode($b), CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: {$tok}",
                            'Cookie: ' . implode('; ', array_map(fn ($a, $v) => "{$a}={$v}", array_keys($cookie), $cookie))]]);
                    curl_multi_add_handle($mh, $h);
                    $hs[$i] = $h;
                }
                do {
                    curl_multi_exec($mh, $aktif);
                    curl_multi_select($mh, 0.05);
                } while ($aktif);
                $hasil = [];
                foreach ($hs as $i => $h) {
                    $hasil[$i] = [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), json_decode((string) curl_multi_getcontent($h), true)];
                    curl_multi_remove_handle($mh, $h);
                }
                curl_multi_close($mh);
                return $hasil;
            };
            $statusRingkas = fn (array $hasil) => implode(',', array_map(fn ($h) => $h[0], $hasil));

            // NIS
            $hasil = $paralel(array_map(fn ($i) => [$admins[$i], 'POST', '/peserta', $psValid("x{$i}", null)], range(0, 7)));
            $nis = array_map(fn ($h) => (int) ($h[1]['data']['peserta']['nis'] ?? 0), $hasil);
            sort($nis);
            cek('8 admin menambah peserta bersamaan → semua 201', count(array_filter($hasil, fn ($h) => $h[0] === 201)) === 8, $statusRingkas($hasil));
            cek('NIS 8 peserta paralel unik & berurutan (tanpa duplikat/celah)', count(array_unique($nis)) === 8 && $nis[7] - $nis[0] === 7, implode(',', $nis));

            // Kode pengajar
            $hasil = $paralel(array_map(fn ($i) => [$admins[$i], 'POST', '/pengajar', $pgValid("x{$i}", ['nip' => ''])], range(0, 7)));
            $ok = array_filter($hasil, fn ($h) => $h[0] === 201);
            $kodeBenar = array_filter($ok, fn ($h) => $h[1]['data']['pengajar']['kode'] === sprintf('PGJ-%03d', $h[1]['data']['pengajar']['id']));
            $kode = array_map(fn ($h) => $h[1]['data']['pengajar']['kode'], $ok);
            cek('8 admin menambah pengajar bersamaan → semua 201, kode unik = PGJ-(ID)', count($ok) === 8 && count($kodeBenar) === 8 && count(array_unique($kode)) === 8, $statusRingkas($hasil));
            $pgX = (int) array_values($ok)[0][1]['data']['pengajar']['id'];

            // Nama kelas sama
            $hasil = $paralel(array_map(fn ($i) => [$admins[$i], 'POST', '/kelas', $kelasValid($pgX, 'UJI Kelas Paralel')], range(0, 7)));
            $sukses = count(array_filter($hasil, fn ($h) => $h[0] === 201));
            $ditolak = count(array_filter($hasil, fn ($h) => $h[0] === 422 && ($h[1]['errors']['nama'] ?? '') === 'Nama kelas sudah digunakan oleh kelas lain.'));
            cek('8 admin menambah kelas bernama sama bersamaan → tepat 1 berhasil, 7 ditolak 422 (bukan 500)', $sukses === 1 && $ditolak === 7, $statusRingkas($hasil));
            cek('Database hanya berisi 1 kelas bernama itu', (int) $satu("SELECT COUNT(*) FROM kelas WHERE nama = 'UJI Kelas Paralel' AND deleted_at IS NULL") === 1);

            // Kapasitas kelas
            $kX = (int) ($kirim($admin, 'POST', '/kelas', ['kapasitas' => 3] + $kelasValid($pgX, 'UJI Kelas Kapasitas'))['json']['data']['kelas']['id'] ?? 0);
            $hasil = $paralel(array_map(fn ($i) => [$admins[$i], 'POST', '/peserta', $psValid("cap{$i}", $kX)], range(0, 7)));
            $masuk = count(array_filter($hasil, fn ($h) => $h[0] === 201));
            $penuh = count(array_filter($hasil, fn ($h) => $h[0] === 422 && str_contains($h[1]['errors']['kelasId'] ?? '', 'sudah penuh')));
            cek('8 peserta masuk kelas berkapasitas 3 bersamaan → tepat 3 masuk, 5 ditolak "penuh"', $masuk === 3 && $penuh === 5, $statusRingkas($hasil));
            cek('Keanggotaan aktif kelas di database = 3 (kapasitas tidak terlampaui)', (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE kelas_id = ? AND status = 'Aktif'", [$kX]) === 3);

            // Pindah kelas bersamaan ke kelas berkapasitas 1
            $kY = (int) ($kirim($admin, 'POST', '/kelas', ['kapasitas' => 1] + $kelasValid($pgX, 'UJI Kelas Satu Kursi'))['json']['data']['kelas']['id'] ?? 0);
            $psIds = array_values(array_filter(array_map(fn ($h) => $h[1]['data']['peserta']['id'] ?? null, $hasil)));
            $hasilPindah = $paralel(array_map(fn ($i) => [$admins[$i], 'PUT', "/peserta/{$psIds[$i]}", $psValid("cap{$i}", $kY, ['email' => "siswa-cap{$i}@uji.invalid"])], array_keys($psIds)));
            cek('3 peserta pindah bersamaan ke kelas berkapasitas 1 → tepat 1 berhasil', count(array_filter($hasilPindah, fn ($h) => $h[0] === 200)) === 1
                && (int) $satu("SELECT COUNT(*) FROM kelas_peserta WHERE kelas_id = ? AND status = 'Aktif'", [$kY]) === 1, $statusRingkas($hasilPindah));
            cek('Setiap peserta tetap punya tepat satu kelas aktif setelah perpindahan bersamaan', (int) $satu("SELECT COUNT(*) FROM (SELECT peserta_id FROM kelas_peserta
                WHERE peserta_id IN (" . implode(',', array_map('intval', $psIds)) . ") AND status = 'Aktif' GROUP BY peserta_id HAVING COUNT(*) <> 1) z") === 0);

            // Nomor pertemuan sama
            $hasil = $paralel(array_map(fn ($i) => [$admins[$i], 'POST', "/kelas/{$kX}/pertemuan", $ptValid(5, 1)], range(0, 5)));
            cek('6 admin menambah Pertemuan 5 di kelas yang sama bersamaan → tepat 1 berhasil, sisanya 422', count(array_filter($hasil, fn ($h) => $h[0] === 201)) === 1
                && count(array_filter($hasil, fn ($h) => $h[0] === 422)) === 5, $statusRingkas($hasil));
        }
    }
} catch (Throwable $e) {
    cek('Uji berjalan tanpa kesalahan', false, get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    echo "== Pembersihan data uji ==\n";
    $dihapus = $bersihkan();
    cek('Data uji dihapus; jumlah baris semua tabel terkait kembali seperti sebelum uji', $hitung() === $sebelum, "{$dihapus} baris");
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
if ($dilewati) {
    echo "\nCatatan: {$dilewati} bagian DILEWATI (bukan lulus).\n";
}
selesaiUji();
