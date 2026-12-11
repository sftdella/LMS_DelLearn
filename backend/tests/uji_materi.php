<?php
/**
 * Uji API Milestone 4 — Materi & file: Berkas (B), Modul (M), Progres modul (R), penyimpanan lewat Apache (S).
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_materi.php
 *   C:\xampp\php\php.exe backend\tests\uji_materi.php --url=http://localhost/dellearn/backend/public
 *   ... --bagian=BM
 *
 * Bagian S memerlukan --url Apache (server PHP bawaan tidak membaca .htaccess); tanpa itu DILEWATI (bukan lulus).
 * DATA UJI SEMENTARA: data berpenanda ("UJI …", "@uji.invalid") dan berkas yang diunggah akun uji — termasuk
 * isinya di backend/storage/uploads — DIHAPUS PERMANEN di akhir (blok finally). Data lain tidak disentuh.
 */

declare(strict_types=1);

require __DIR__ . '/_klien.php';
require __DIR__ . '/../config/database.php';
date_default_timezone_set(dellearn_config()['APP_TIMEZONE']);

$pdo = db();
$q = function (string $sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
};
$satu = fn (string $sql, array $p = []) => $q($sql, $p)->fetchColumn();

$bagian = 'BMRS';
$urlApache = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--bagian=')) {
        $bagian = strtoupper(substr($a, 9));
    }
    if (str_starts_with($a, '--url=')) {
        $urlApache = rtrim(substr($a, 6), '/');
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
$folderStorage = (function () {
    $c = (string) dellearn_config()['STORAGE_PATH'];
    return rtrim(preg_match('#^([A-Za-z]:)?[\\\\/]#', $c) ? $c : realpath(__DIR__ . '/..') . '/' . trim($c, '/\\'), '/\\');
})();

/** Hapus permanen data uji + isi berkas uji di disk. */
$bersihkan = function () use ($q, $folderStorage): int {
    $kelasUji = "SELECT id FROM kelas WHERE nama LIKE 'UJI %'";
    $userUji = "SELECT id FROM users WHERE email LIKE '%@uji.invalid'";
    $n = 0;
    $n += $q("DELETE FROM progres_modul WHERE modul_id IN (SELECT id FROM modul WHERE kelas_id IN ({$kelasUji}))
        OR peserta_id IN (SELECT id FROM peserta WHERE email LIKE '%@uji.invalid')")->rowCount();
    $n += $q("DELETE FROM modul_file WHERE modul_id IN (SELECT id FROM modul WHERE kelas_id IN ({$kelasUji}))")->rowCount();
    $n += $q("DELETE FROM modul WHERE kelas_id IN ({$kelasUji})")->rowCount();
    foreach ($q("SELECT id, path_simpan FROM berkas WHERE diunggah_oleh IN ({$userUji})")->fetchAll() as $b) {
        if ($b['path_simpan'] !== null && is_file("{$folderStorage}/{$b['path_simpan']}")) {
            unlink("{$folderStorage}/{$b['path_simpan']}");
        }
        $n += $q('DELETE FROM berkas WHERE id = ?', [$b['id']])->rowCount();
    }
    $n += $q("DELETE FROM kelas_peserta WHERE peserta_id IN (SELECT id FROM peserta WHERE email LIKE '%@uji.invalid') OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM pertemuan WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM peserta WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM kelas WHERE nama LIKE 'UJI %'")->rowCount();
    $n += $q("DELETE FROM pengajar WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM users WHERE email LIKE '%@uji.invalid'")->rowCount();
    return $n;
};
$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'modul', 'modul_file', 'berkas', 'progres_modul'];
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($tabel, $tabel));
$hitungFile = fn () => is_dir($folderStorage) ? iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folderStorage, FilesystemIterator::SKIP_DOTS))) : 0;

$sisa = $bersihkan();
if ($sisa) {
    echo "Catatan: {$sisa} baris data uji lama dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();
$fileSebelum = $hitungFile();
[$url, $server] = siapkanServer($argv, 8095);
echo "API: {$url}\n";

// ---------- file uji (folder sementara) ----------
$tmp = sys_get_temp_dir() . '/dellearn-uji-' . bin2hex(random_bytes(4));
mkdir($tmp);
$buat = function (string $nama, string $isi) use ($tmp): string {
    file_put_contents("{$tmp}/{$nama}", $isi);
    return "{$tmp}/{$nama}";
};
$isiPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$fPdf = $buat('materi.pdf', $isiPdf);
$fPdf2 = $buat('materi2.pdf', $isiPdf . "% kedua\n");
$fPdf3 = $buat('materi3.pdf', $isiPdf . "% ketiga\n");
$fPng = $buat('gambar.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNgAAIAAAUAAen63NgAAAAASUVORK5CYII='));
$fGif = $buat('gambar.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
$fPalsuPdf = $buat('palsu.pdf', 'Ini dokumen teks biasa, bukan PDF.');
$fPhp = $buat('shell.php', '<?php echo "pwned"; ?>');
// Kode PHP tak berbahaya (payload ala webshell diblokir antivirus Windows sebelum sempat diunggah)
$fPhpPng = $buat('shell.png', '<?php echo "bukan gambar"; ?>');
$fSvg = $buat('xss.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
$fPdfBesar = $buat('besar.pdf', '%PDF-1.4' . str_repeat('0', 10 * 1024 * 1024 + 1));
$fRaksasa = $buat('raksasa.pdf', '%PDF-1.4' . str_repeat('0', 13 * 1024 * 1024));
$fPngBesar = $buat('besar.png', file_get_contents($fPng) . str_repeat("\0", 600 * 1024));
$fKosong = $buat('kosong.pdf', '');

// ---------- alat bantu ----------
$pw = [];
$token = [];
$akun = function (string $kode, string $role) use ($q, $pdo, &$pw): int {
    $pw[$kode] = 'Uji!' . bin2hex(random_bytes(9));
    $q('INSERT INTO users (username, email, password_hash, role, nama) VALUES (?, ?, ?, ?, ?)',
        [$kode, "{$kode}@uji.invalid", password_hash($pw[$kode], PASSWORD_DEFAULT), $role, 'UJI ' . $kode]);
    return (int) $pdo->lastInsertId();
};
$masuk = function (string $kode) use ($url, &$pw, &$token): KlienUji {
    $k = new KlienUji($url);
    $r = $k->login("{$kode}@uji.invalid", $pw[$kode]);
    if ($r['status'] !== 200) {
        throw new RuntimeException("Login {$kode} gagal: {$r['status']}");
    }
    $token[spl_object_id($k)] = $r['json']['data']['csrfToken'];
    return $k;
};
// Closure biasa dengan &$token (arrow function menyalin $token saat dibuat — waktu itu masih kosong)
$kirim = function (KlienUji $k, string $m, string $p, $body = null) use (&$token): array {
    return $k->kirim($m, $p, $body, $m === 'GET' ? [] : ['X-CSRF-Token' => $token[spl_object_id($k)] ?? '']);
};
$unggah = function (KlienUji $k, string $file, string $tujuan, ?string $nama = null, string $mime = 'application/octet-stream') use (&$token): array {
    return $k->unggah('/berkas', $file, $nama ?? basename($file), $mime, ['tujuan' => $tujuan], ['X-CSRF-Token' => $token[spl_object_id($k)] ?? '']);
};
$idBerkas = fn (array $r) => (int) ($r['json']['data']['berkas']['id'] ?? 0);
$err = fn (array $r, string $f) => $r['json']['errors'][$f] ?? null;
$pengajar = function (string $kode) use ($q, $pdo, $akun): int {
    $q('INSERT INTO pengajar (kode, nama, email, mata_pelajaran_id) VALUES (?, ?, ?, 1)', ["UJI-{$kode}", "UJI Pengajar {$kode}", strtolower($kode) . '@uji.invalid']);
    $id = (int) $pdo->lastInsertId();
    $q('UPDATE pengajar SET user_id = ? WHERE id = ?', [$akun('uji-mt-' . strtolower($kode), 'pengajar'), $id]);
    return $id;
};
$hari = fn (int $n) => (new DateTimeImmutable('today'))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
$tidakAda = 2_000_000_000;

try {
    $akun('uji-mt-admin', 'admin');
    $admin = $masuk('uji-mt-admin');
    $tamu = new KlienUji($url);

    // Kelas, pertemuan, peserta (lewat API M3)
    $pg1 = $pengajar('M1');
    $pg2 = $pengajar('M2');
    $kelas = fn (int $pg, string $nama) => (int) ($kirim($admin, 'POST', '/kelas', ['nama' => $nama, 'mapel' => 'IPA', 'tingkat' => 'SMP Kelas 8',
        'pengajarId' => $pg, 'kapasitas' => 10, 'status' => 'Aktif'])['json']['data']['kelas']['id'] ?? 0);
    $k1 = $kelas($pg1, 'UJI Kelas Materi 1');
    $k2 = $kelas($pg2, 'UJI Kelas Materi 2');
    $pertemuan = fn (int $k, int $nomor, int $geser) => (int) ($kirim($admin, 'POST', "/kelas/{$k}/pertemuan", ['nomor' => $nomor, 'judul' => "UJI Topik {$nomor}",
        'tanggal' => $hari($geser), 'status' => 'Belum Dimulai', 'komponen' => []])['json']['data']['pertemuan']['id'] ?? 0);
    $ptSelesai = $pertemuan($k1, 1, -20);     // selesai H-14 → Selesai
    $ptBerjalan = $pertemuan($k1, 2, -1);     // H-1 s.d. H+4 → Berjalan
    $ptBelum = $pertemuan($k1, 3, 5);         // H+5 → Belum Dimulai
    $ptK2 = $pertemuan($k2, 1, -1);
    $peserta = function (string $kode, int $kelasId) use ($kirim, $admin, $akun, $q): int {
        $r = $kirim($admin, 'POST', '/peserta', ['nama' => "UJI Siswa {$kode}", 'email' => "siswa-mt-{$kode}@uji.invalid", 'kelasId' => $kelasId,
            'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $id = (int) ($r['json']['data']['peserta']['id'] ?? 0);
        if (!$id) {
            throw new RuntimeException("Persiapan peserta {$kode} gagal: {$r['status']} " . json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        }
        $q('UPDATE peserta SET user_id = ? WHERE id = ?', [$akun("uji-mt-ps-{$kode}", 'peserta'), $id]);
        return $id;
    };
    $psA = $peserta('a', $k1);
    $psB = $peserta('b', $k2);
    $t1 = $masuk('uji-mt-m1');
    $t2 = $masuk('uji-mt-m2');
    $pa = $masuk('uji-mt-ps-a');
    $pb = $masuk('uji-mt-ps-b');
    if (!$k1 || !$k2 || !$ptBerjalan || !$psA || !$psB) {
        throw new RuntimeException('Persiapan data uji gagal.');
    }

    // =====================================================================
    $pdfT1 = $gambarT1 = 0;
    if ($jalan('B', 'Berkas: upload & unduh')) {
        $r = $unggah($t1, $fPdf, 'modul_pdf', 'Materi Bab 1.pdf', 'application/pdf');
        $b = $r['json']['data']['berkas'] ?? [];
        $pdfT1 = (int) ($b['id'] ?? 0);
        cek('Upload PDF valid → 201', $r['status'] === 201, $r['status'] . ' ' . json_encode($r['json']['errors'] ?? $r['json']['pesan'] ?? ''));
        cek('Respons berkas: id, nama asli, ukuran, tipe dari server, url — tanpa path disk', ($b['nama'] ?? '') === 'Materi Bab 1.pdf'
            && $b['ukuran'] === strlen($isiPdf) && $b['tipe'] === 'application/pdf' && $b['url'] === "/berkas/{$pdfT1}" && !str_contains($r['body'], 'uploads'));
        $row = $q('SELECT path_simpan, sha256, sumber, diunggah_oleh FROM berkas WHERE id = ?', [$pdfT1])->fetch();
        cek('Disimpan dengan nama acak + ekstensi dari server, sha256 & pengunggah tercatat', preg_match('#^\d{4}/\d{2}/[0-9a-f]{32}\.pdf$#', $row['path_simpan'] ?? '') === 1
            && $row['sha256'] === hash('sha256', $isiPdf) && $row['sumber'] === 'upload' && is_file("{$folderStorage}/{$row['path_simpan']}"), $row['path_simpan'] ?? '');
        $r = $unggah($t1, $fPng, 'modul_gambar', 'foto.png', 'image/png');
        $gambarT1 = $idBerkas($r);
        cek('Upload gambar PNG → 201, tipe image/png', $r['status'] === 201 && ($r['json']['data']['berkas']['tipe'] ?? '') === 'image/png');
        $r = $unggah($admin, $fGif, 'modul_gambar', 'anim.GIF', 'image/gif');
        cek('Upload gambar GIF (ekstensi huruf besar) → 201', $r['status'] === 201 && ($r['json']['data']['berkas']['tipe'] ?? '') === 'image/gif');

        $cekTolak = function (string $judul, array $r, string $pesan) use ($err) {
            cek($judul, $r['status'] === 422 && $err($r, 'file') === $pesan, $r['status'] . ' ' . ($err($r, 'file') ?? json_encode($r['json'] ?? '')));
        };
        $cekTolak('PDF palsu (teks diberi nama .pdf) → ditolak', $unggah($t1, $fPalsuPdf, 'modul_pdf', 'palsu.pdf', 'application/pdf'),
            'File ini bukan PDF yang valid (isi file rusak atau bukan dokumen PDF).');
        $cekTolak('File .php sebagai PDF → ditolak', $unggah($t1, $fPhp, 'modul_pdf', 'shell.php', 'application/pdf'), 'File harus berformat PDF (.pdf).');
        $cekTolak('Kode PHP diberi nama .png → ditolak', $unggah($t1, $fPhpPng, 'modul_gambar', 'shell.png', 'image/png'), 'File ini bukan gambar yang valid.');
        $cekTolak('SVG berisi skrip diberi nama .png → ditolak', $unggah($t1, $fSvg, 'modul_gambar', 'xss.png', 'image/png'), 'File ini bukan gambar yang valid.');
        $cekTolak('Ekstensi .svg → ditolak', $unggah($t1, $fSvg, 'modul_gambar', 'xss.svg', 'image/svg+xml'), 'Gambar harus berformat JPG, JPEG, PNG, GIF, WEBP.');
        $cekTolak('PDF sebagai tujuan gambar → ditolak', $unggah($t1, $fPdf, 'modul_gambar', 'materi.pdf', 'application/pdf'), 'Gambar harus berformat JPG, JPEG, PNG, GIF, WEBP.');
        $cekTolak('PDF > 10 MB → ditolak', $unggah($t1, $fPdfBesar, 'modul_pdf', 'besar.pdf', 'application/pdf'), 'Ukuran file maksimal 10 MB.');
        $cekTolak('Gambar > 500 KB → ditolak', $unggah($t1, $fPngBesar, 'modul_gambar', 'besar.png', 'image/png'), 'Ukuran gambar maksimal 500 KB.');
        $cekTolak('File kosong → ditolak', $unggah($t1, $fKosong, 'modul_pdf', 'kosong.pdf', 'application/pdf'), 'File kosong. Pilih file lain.');
        $r = $unggah($t1, $fRaksasa, 'modul_pdf', 'raksasa.pdf', 'application/pdf');
        cek('Request upload > 12 MB → 413 (ditolak sebelum diproses)', $r['status'] === 413 && formatGagal($r), (string) $r['status']);
        $r = $t1->unggah('/berkas', $fPdf, 'materi.pdf', 'application/pdf', ['tujuan' => 'lain'], ['X-CSRF-Token' => $token[spl_object_id($t1)]]);
        cek('Tujuan tidak dikenal → 422', $r['status'] === 422 && $err($r, 'tujuan') !== null);
        $r = $t1->kirim('POST', '/berkas', null, ['X-CSRF-Token' => $token[spl_object_id($t1)], 'Content-Type' => 'multipart/form-data; boundary=x'], "--x\r\nContent-Disposition: form-data; name=\"tujuan\"\r\n\r\nmodul_pdf\r\n--x--\r\n");
        cek('Tanpa file → 422 "Pilih file PDF."', $r['status'] === 422 && $err($r, 'file') === 'Pilih file PDF.', $r['status'] . ' ' . json_encode($r['json']['errors'] ?? ''));
        $r = $unggah($t1, $fPdf, 'modul_pdf', '../../../backend/public/evil.pdf', 'application/pdf');
        cek('Nama file berisi path (../) → hanya nama dasar yang dicatat; disimpan dengan nama acak', $r['status'] === 201 && ($r['json']['data']['berkas']['nama'] ?? '') === 'evil.pdf'
            && !is_file(realpath(__DIR__ . '/../public') . '/evil.pdf'));
        // Router memeriksa CSRF lebih dulu, lalu login: tamu dengan token sah → 401
        $tamuToken = $tamu->csrf();
        cek('Tamu (token CSRF sah): upload → 401; Peserta: upload → 403', $tamu->unggah('/berkas', $fPdf, 'materi.pdf', 'application/pdf', ['tujuan' => 'modul_pdf'],
            ['X-CSRF-Token' => $tamuToken])['status'] === 401 && $unggah($pa, $fPdf, 'modul_pdf')['status'] === 403);
        cek('Upload tanpa token CSRF → 403', $t1->unggah('/berkas', $fPdf, 'materi.pdf', 'application/pdf', ['tujuan' => 'modul_pdf'])['status'] === 403);

        // Unduh
        $r = $t1->kirim('GET', "/berkas/{$pdfT1}");
        $cd = $r['header']['content-disposition'][0] ?? '';
        cek('Pengunggah: GET /berkas/{id} → 200, isi sama persis', $r['status'] === 200 && $r['body'] === $isiPdf);
        cek('Header unduhan aman: Content-Type dari server, nosniff, inline + nama asli', ($r['header']['content-type'][0] ?? '') === 'application/pdf'
            && ($r['header']['x-content-type-options'][0] ?? '') === 'nosniff' && str_starts_with($cd, 'inline;') && str_contains($cd, "filename*=UTF-8''Materi%20Bab%201.pdf"), $cd);
        cek('?unduh=1 → attachment', str_starts_with($t1->kirim('GET', "/berkas/{$pdfT1}?unduh=1")['header']['content-disposition'][0] ?? '', 'attachment;'));
        $r = $t1->kirim('GET', "/berkas/{$gambarT1}");
        cek('Gambar disajikan dengan CSP default-src none', $r['status'] === 200 && str_contains($r['header']['content-security-policy'][0] ?? '', "default-src 'none'"));
        cek('Admin: unduh berkas siapa pun → 200', $admin->kirim('GET', "/berkas/{$pdfT1}")['status'] === 200);
        cek('Pengajar lain / peserta: berkas yang belum dipakai modul → 403', $t2->kirim('GET', "/berkas/{$pdfT1}")['status'] === 403 && $pa->kirim('GET', "/berkas/{$pdfT1}")['status'] === 403);
        cek('Berkas tidak ada: admin 404, pengajar 403; tamu 401', $admin->kirim('GET', "/berkas/{$tidakAda}")['status'] === 404
            && $t1->kirim('GET', "/berkas/{$tidakAda}")['status'] === 403 && $tamu->kirim('GET', "/berkas/{$pdfT1}")['status'] === 401);
    }

    // =====================================================================
    $modulValid = fn (array $ubah = []) => array_merge(['kelasId' => $k1, 'pertemuanId' => $ptBerjalan, 'judul' => 'UJI Modul Tulis',
        'deskripsi' => 'Deskripsi modul untuk pengujian.', 'format' => 'Tulis Materi', 'isi' => '## Tujuan\nMateri uji yang cukup panjang untuk lolos.',
        'contoh' => 'Contoh singkat.', 'rangkuman' => 'Rangkuman singkat.', 'status' => 'Aktif'], $ubah);
    $mBerjalan = $mSelesai = $mBelum = $mDraft = $mPdf = 0;
    if ($jalan('M', 'Modul: kelola, validasi, akses')) {
        if (!$pdfT1) {
            $pdfT1 = $idBerkas($unggah($t1, $fPdf, 'modul_pdf', 'Materi Bab 1.pdf', 'application/pdf'));
            $gambarT1 = $idBerkas($unggah($t1, $fPng, 'modul_gambar', 'foto.png', 'image/png'));
        }
        $r = $kirim($t1, 'POST', '/modul', $modulValid(['gambarId' => $gambarT1, 'gambarKeterangan' => 'Diagram uji', 'judul' => '  UJI  Modul Tulis ']));
        $m = $r['json']['data']['modul'] ?? [];
        $mBerjalan = (int) ($m['id'] ?? 0);
        cek('Pengampu: POST modul Tulis Materi + gambar → 201', $r['status'] === 201, $r['status'] . ' ' . json_encode($r['json']['errors'] ?? ''));
        cek('Bentuk JSON = objek modul frontend; judul dirapikan; gambar = metadata + url', ($m['judul'] ?? '') === 'UJI Modul Tulis' && $m['kelasId'] === $k1
            && $m['pertemuanId'] === $ptBerjalan && $m['format'] === 'Tulis Materi' && $m['file'] === null && ($m['gambar']['id'] ?? 0) === $gambarT1
            && $m['gambar']['keterangan'] === 'Diagram uji' && $m['gambar']['url'] === "/berkas/{$gambarT1}" && $m['status'] === 'Aktif', json_encode($m, JSON_UNESCAPED_UNICODE));
        $r = $kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul PDF', 'format' => 'Upload PDF', 'fileId' => $pdfT1, 'isi' => 'diabaikan untuk PDF', 'gambarId' => $gambarT1]));
        $mPdf = (int) ($r['json']['data']['modul']['id'] ?? 0);
        cek('POST modul Upload PDF → 201; isi/gambar diabaikan untuk format PDF', $r['status'] === 201 && ($r['json']['data']['modul']['file']['id'] ?? 0) === $pdfT1
            && $r['json']['data']['modul']['isi'] === '' && $r['json']['data']['modul']['gambar'] === null, json_encode($r['json']['errors'] ?? ''));
        $mSelesai = (int) ($kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Lalu', 'pertemuanId' => $ptSelesai]))['json']['data']['modul']['id'] ?? 0);
        $mBelum = (int) ($kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Nanti', 'pertemuanId' => $ptBelum]))['json']['data']['modul']['id'] ?? 0);
        $mDraft = (int) ($kirim($admin, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Draft', 'status' => 'Draft']))['json']['data']['modul']['id'] ?? 0);
        cek('Admin juga dapat menambah modul', $mDraft > 0);

        $r = $kirim($t1, 'POST', '/modul', []);
        cek('Body kosong → 422 (pesan frontend)', $r['status'] === 422 && $err($r, 'kelasId') === 'Pilih kelas.' && $err($r, 'judul') === 'Judul modul wajib diisi.'
            && $err($r, 'pertemuanId') === 'Pilih pertemuan.' && $err($r, 'deskripsi') === 'Deskripsi wajib diisi.' && $err($r, 'format') === 'Pilih format modul.'
            && $err($r, 'status') === 'Pilih status modul.', json_encode($r['json']['errors'] ?? []));
        $cekM = function (string $judul, array $ubah, string $f, string $pesan) use ($kirim, $t1, $modulValid, $err) {
            $r = $kirim($t1, 'POST', '/modul', $modulValid($ubah + ['judul' => 'UJI Modul Validasi']));   // kunci $ubah menang
            cek($judul, $r['status'] === 422 && $err($r, $f) === $pesan, $r['status'] . ' ' . ($err($r, $f) ?? json_encode($r['json']['errors'] ?? $r['json']['pesan'] ?? '')));
        };
        $cekM('Judul < 3', ['judul' => 'Ab'], 'judul', 'Judul modul minimal 3 karakter.');
        $cekM('Judul > 100', ['judul' => 'UJI ' . str_repeat('j', 97)], 'judul', 'Judul modul maksimal 100 karakter.');
        $cekM('Judul kembar di kelas yang sama', ['judul' => 'uji modul tulis'], 'judul', 'Judul modul sudah digunakan di kelas ini.');
        $cekM('Pertemuan kelas lain', ['pertemuanId' => $ptK2], 'pertemuanId', 'Pertemuan tidak termasuk kelas yang dipilih.');
        $cekM('Deskripsi < 10', ['deskripsi' => 'Pendek'], 'deskripsi', 'Deskripsi minimal 10 karakter.');
        $cekM('Deskripsi > 300', ['deskripsi' => str_repeat('d', 301)], 'deskripsi', 'Deskripsi maksimal 300 karakter.');
        $cekM('Isi < 20 (Tulis Materi)', ['isi' => 'Terlalu pendek'], 'isi', 'Isi materi wajib diisi (minimal 20 karakter).');
        $cekM('Isi > 200.000 (batas baru, kolom MEDIUMTEXT)', ['isi' => str_repeat('i', 200001)], 'isi', 'Isi materi maksimal 200.000 karakter.');
        $cekM('Contoh > 2000', ['contoh' => str_repeat('c', 2001)], 'contoh', 'Contoh maksimal 2000 karakter.');
        $cekM('Rangkuman > 1000', ['rangkuman' => str_repeat('r', 1001)], 'rangkuman', 'Rangkuman maksimal 1000 karakter.');
        $cekM('Keterangan gambar > 150', ['gambarKeterangan' => str_repeat('k', 151)], 'gambarKeterangan', 'Keterangan gambar maksimal 150 karakter.');
        $cekM('Upload PDF tanpa file', ['format' => 'Upload PDF'], 'fileId', 'Pilih file PDF.');
        $cekM('fileId berupa gambar', ['format' => 'Upload PDF', 'fileId' => $gambarT1], 'fileId', 'File tidak ditemukan. Unggah ulang file.');
        $cekM('fileId sudah dipakai modul lain', ['format' => 'Upload PDF', 'fileId' => $pdfT1], 'fileId', 'File tidak ditemukan. Unggah ulang file.');
        $pdfT2 = $idBerkas($unggah($t2, $fPdf3, 'modul_pdf', 'milik-t2.pdf', 'application/pdf'));
        $cekM('Memakai berkas unggahan orang lain → ditolak', ['format' => 'Upload PDF', 'fileId' => $pdfT2], 'fileId', 'File tidak ditemukan. Unggah ulang file.');
        $cekM('gambarId berupa PDF', ['gambarId' => $pdfT2], 'gambarId', 'Gambar tidak ditemukan. Unggah ulang gambar.');
        $cekM('Status tidak dikenal', ['status' => 'Terbit'], 'status', 'Pilih status modul.');

        // Batas pengampu
        cek('Pengajar lain: tambah modul di kelas yang bukan diampu → 403', $kirim($t2, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul X']))['status'] === 403);
        cek('Pengajar lain: lihat/ubah/hapus modul kelas lain → 403', $kirim($t2, 'GET', "/modul/{$mBerjalan}")['status'] === 403
            && $kirim($t2, 'PUT', "/modul/{$mBerjalan}", $modulValid())['status'] === 403 && $kirim($t2, 'DELETE', "/modul/{$mBerjalan}")['status'] === 403);
        cek('Pengampu memindahkan modul ke kelas yang tidak diampu → 403', $kirim($t1, 'PUT', "/modul/{$mBerjalan}", $modulValid(['kelasId' => $k2, 'pertemuanId' => $ptK2]))['status'] === 403);
        cek('Modul tidak ada: admin 404, pengajar 403', $kirim($admin, 'GET', "/modul/{$tidakAda}")['status'] === 404 && $kirim($t1, 'GET', "/modul/{$tidakAda}")['status'] === 403);
        $r = $kirim($t1, 'GET', '/modul');
        $ids = array_column($r['json']['data']['modul'] ?? [], 'id');
        cek('Pengampu: GET /modul hanya kelasnya, termasuk Draft', in_array($mDraft, $ids, true) && in_array($mBerjalan, $ids, true) && count($kirim($t2, 'GET', '/modul')['json']['data']['modul'] ?? [1]) === 0);
        cek('GET /modul?pertemuanId= menyaring per pertemuan', array_column($kirim($admin, 'GET', "/modul?pertemuanId={$ptSelesai}")['json']['data']['modul'] ?? [], 'id') === [$mSelesai]);

        // Ubah: ganti format, file tetap tersimpan
        $r = $kirim($t1, 'PUT', "/modul/{$mPdf}", $modulValid(['judul' => 'UJI Modul PDF', 'format' => 'Upload PDF', 'fileId' => $pdfT1, 'deskripsi' => 'Deskripsi modul PDF diubah.']));
        cek('PUT dengan file yang sama (milik modul ini) → 200', $r['status'] === 200 && ($r['json']['data']['modul']['file']['id'] ?? 0) === $pdfT1, json_encode($r['json']['errors'] ?? ''));
        $pdfBaru = $idBerkas($unggah($t1, $fPdf2, 'modul_pdf', 'revisi.pdf', 'application/pdf'));
        $r = $kirim($t1, 'PUT', "/modul/{$mPdf}", $modulValid(['judul' => 'UJI Modul PDF', 'format' => 'Upload PDF', 'fileId' => $pdfBaru]));
        cek('Ganti file PDF → file baru terpasang; berkas lama tetap tersimpan', ($r['json']['data']['modul']['file']['id'] ?? 0) === $pdfBaru
            && (int) $satu('SELECT COUNT(*) FROM berkas WHERE id = ?', [$pdfT1]) === 1);
        $r = $kirim($t1, 'PUT', "/modul/{$mPdf}", $modulValid(['judul' => 'UJI Modul PDF', 'format' => 'Tulis Materi']));
        cek('Ganti format ke Tulis Materi → file PDF dilepas dari modul', $r['status'] === 200 && $r['json']['data']['modul']['file'] === null
            && (int) $satu("SELECT COUNT(*) FROM modul_file WHERE modul_id = ? AND peran = 'pdf'", [$mPdf]) === 0);
        $r = $kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul PDF Lama', 'format' => 'Upload PDF', 'fileId' => $pdfBaru]));
        cek('Berkas yang dilepas boleh dipakai lagi oleh pengunggahnya', $r['status'] === 201, json_encode($r['json']['errors'] ?? ''));
        $mPdf = (int) ($r['json']['data']['modul']['id'] ?? 0);

        // Akses Peserta + jadwal pertemuan
        $r = $kirim($pa, 'GET', '/modul');
        $list = array_column($r['json']['data']['modul'] ?? [], null, 'id');
        cek('Peserta: GET /modul hanya modul Aktif kelasnya (Draft tidak tampil)', $r['status'] === 200 && isset($list[$mBerjalan], $list[$mSelesai], $list[$mBelum]) && !isset($list[$mDraft]));
        // M5 menambah terkunci/alasanKunci (kunci alur berurutan); pertemuan ini tanpa Pretest → tidak terkunci
        cek('Peserta: modul pertemuan Berjalan → boleh baca & dicatat', ($list[$mBerjalan]['akses'] ?? []) === ['status' => 'Berjalan', 'bolehBaca' => true, 'bolehCatat' => true, 'alasan' => '',
            'terkunci' => false, 'alasanKunci' => '']);
        cek('Peserta: modul pertemuan Selesai → baca saja (progres tidak dicatat)', ($list[$mSelesai]['akses']['bolehBaca'] ?? null) === true
            && $list[$mSelesai]['akses']['bolehCatat'] === false && str_contains($list[$mSelesai]['akses']['alasan'], 'sudah selesai'));
        cek('Peserta: modul pertemuan Belum Dimulai → isi & file disembunyikan', ($list[$mBelum]['akses']['bolehBaca'] ?? null) === false
            && $list[$mBelum]['isi'] === '' && $list[$mBelum]['gambar'] === null && str_contains($list[$mBelum]['akses']['alasan'], 'belum dimulai'));
        cek('Peserta: detail modul Berjalan → 200 + isi + progres null', ($kirim($pa, 'GET', "/modul/{$mBerjalan}")['json']['data']['modul']['isi'] ?? '') !== ''
            && array_key_exists('progres', $kirim($pa, 'GET', "/modul/{$mBerjalan}")['json']['data']['modul'] ?? []));
        $r = $kirim($pa, 'GET', "/modul/{$mBelum}");
        cek('Peserta: detail modul Belum Dimulai → 403 dengan alasan + tanggal buka', $r['status'] === 403 && str_contains($r['json']['pesan'] ?? '', 'belum dimulai — dibuka'), $r['json']['pesan'] ?? '');
        cek('Peserta: modul Draft / kelas lain → 403', $kirim($pa, 'GET', "/modul/{$mDraft}")['status'] === 403 && $kirim($pb, 'GET', "/modul/{$mBerjalan}")['status'] === 403);
        cek('Peserta: tambah/ubah/hapus modul → 403', $kirim($pa, 'POST', '/modul', $modulValid())['status'] === 403 && $kirim($pa, 'PUT', "/modul/{$mBerjalan}", $modulValid())['status'] === 403
            && $kirim($pa, 'DELETE', "/modul/{$mBerjalan}")['status'] === 403);

        // Unduh berkas lewat hak modul
        cek('Peserta: unduh PDF modul yang boleh dibaca → 200', $pa->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 200 && $pa->kirim('GET', "/berkas/{$gambarT1}")['status'] === 200);
        $gambarBelum = $idBerkas($unggah($t1, $fGif, 'modul_gambar', 'nanti.gif', 'image/gif'));
        $kirim($t1, 'PUT', "/modul/{$mBelum}", $modulValid(['judul' => 'UJI Modul Nanti', 'pertemuanId' => $ptBelum, 'gambarId' => $gambarBelum]));
        cek('Peserta: berkas modul Belum Dimulai → 403', $pa->kirim('GET', "/berkas/{$gambarBelum}")['status'] === 403);
        cek('Peserta kelas lain & pengajar lain: berkas modul → 403', $pb->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 403 && $t2->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 403);

        // Pertemuan dihapus → modul dilepas, tetap dapat dibaca
        $ptSementara = $pertemuan($k1, 9, 1);
        $rL = $kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Lepas', 'pertemuanId' => $ptSementara]));
        $mLepas = (int) ($rL['json']['data']['modul']['id'] ?? 0);
        cek('Modul pertemuan Belum Dimulai tertutup untuk peserta', $mLepas > 0 && $kirim($pa, 'GET', "/modul/{$mLepas}")['status'] === 403, $rL['status'] . ' ' . json_encode($rL['json']['errors'] ?? ''));
        $rH = $kirim($t1, 'DELETE', "/pertemuan/{$ptSementara}");
        $r = $kirim($pa, 'GET', "/modul/{$mLepas}");
        cek('Pertemuan dihapus → modul dilepas (pertemuanId null) dan dapat dibaca peserta', $r['status'] === 200 && array_key_exists('pertemuanId', $r['json']['data']['modul'] ?? [])
            && $r['json']['data']['modul']['pertemuanId'] === null, "hapus {$rH['status']}; baca {$r['status']} " . ($r['json']['pesan'] ?? ''));

        // Hapus lunak modul
        $r = $kirim($t1, 'DELETE', "/modul/{$mPdf}");
        cek('DELETE modul → 200 (hapus lunak)', $r['status'] === 200 && $satu('SELECT deleted_at IS NOT NULL FROM modul WHERE id = ?', [$mPdf]) == 1);
        cek('Modul terhapus: admin 404; peserta 403; berkasnya tidak lagi dapat diunduh peserta', $kirim($admin, 'GET', "/modul/{$mPdf}")['status'] === 404
            && $kirim($pa, 'GET', "/modul/{$mPdf}")['status'] === 403 && $pa->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 403);
        cek('Berkas modul terhapus tetap ada; pengunggah & admin masih dapat mengunduh', (int) $satu('SELECT COUNT(*) FROM berkas WHERE id = ?', [$pdfBaru]) === 1
            && $t1->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 200 && $admin->kirim('GET', "/berkas/{$pdfBaru}")['status'] === 200);
        cek('Judul modul terhapus dapat dipakai lagi', $kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul PDF Lama']))['status'] === 201);
        cek('POST modul tanpa token CSRF → 403', $t1->kirim('POST', '/modul', $modulValid(['judul' => 'UJI Modul Z']))['status'] === 403);
    }

    // =====================================================================
    if ($jalan('R', 'Progres modul & pemantauan')) {
        if (!$mBerjalan) {
            $mBerjalan = (int) ($kirim($t1, 'POST', '/modul', $modulValid())['json']['data']['modul']['id'] ?? 0);
            $mSelesai = (int) ($kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Lalu', 'pertemuanId' => $ptSelesai]))['json']['data']['modul']['id'] ?? 0);
            $mBelum = (int) ($kirim($t1, 'POST', '/modul', $modulValid(['judul' => 'UJI Modul Nanti', 'pertemuanId' => $ptBelum]))['json']['data']['modul']['id'] ?? 0);
        }
        $r = $kirim($pa, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Sedang dipelajari']);
        $p = $r['json']['data']['progres'] ?? [];
        cek('Peserta membuka modul → progres "Sedang dipelajari" dicatat', $r['status'] === 200 && ($r['json']['data']['dicatat'] ?? false) === true
            && $p['status'] === 'Sedang dipelajari' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $p['dibuka'] ?? '') === 1 && $p['selesai'] === null, json_encode($r['json']));
        $r = $kirim($pa, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Selesai']);
        $selesai1 = $r['json']['data']['progres']['selesai'] ?? '';
        cek('Tandai selesai → status Selesai + waktu selesai', ($r['json']['data']['progres']['status'] ?? '') === 'Selesai' && $selesai1 !== '' && $r['json']['data']['dicatat'] === true);
        $r = $kirim($pa, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Sedang dipelajari']);
        cek('Membuka ulang modul yang sudah Selesai tidak menurunkan status', ($r['json']['data']['progres']['status'] ?? '') === 'Selesai' && $r['json']['data']['dicatat'] === false);
        sleep(1);
        $r = $kirim($pa, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Selesai']);
        cek('Waktu selesai pertama dipertahankan', ($r['json']['data']['progres']['selesai'] ?? '') === $selesai1);
        cek('Satu baris progres per peserta per modul', (int) $satu('SELECT COUNT(*) FROM progres_modul WHERE peserta_id = ? AND modul_id = ?', [$psA, $mBerjalan]) === 1);
        cek('Detail modul peserta menampilkan progresnya', ($kirim($pa, 'GET', "/modul/{$mBerjalan}")['json']['data']['modul']['progres']['status'] ?? '') === 'Selesai');
        $r = $kirim($pa, 'PUT', "/modul/{$mSelesai}/progres", ['status' => 'Sedang dipelajari']);
        cek('Pertemuan Selesai → progres tidak dicatat (200, dicatat=false, alasan)', $r['status'] === 200 && ($r['json']['data']['dicatat'] ?? true) === false
            && $r['json']['data']['progres'] === null && str_contains($r['json']['data']['alasan'] ?? '', 'sudah selesai'));
        cek('Pertemuan Belum Dimulai → 403', $kirim($pa, 'PUT', "/modul/{$mBelum}/progres", ['status' => 'Sedang dipelajari'])['status'] === 403);
        cek('Status progres tidak dikenal → 422', $kirim($pa, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Tamat'])['status'] === 422);
        cek('Peserta kelas lain → 403; Pengajar mencatat progres → 403', $kirim($pb, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Selesai'])['status'] === 403
            && $kirim($t1, 'PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Selesai'])['status'] === 403);
        cek('Progres tanpa token CSRF → 403', $pa->kirim('PUT', "/modul/{$mBerjalan}/progres", ['status' => 'Selesai'])['status'] === 403);

        // Pemantauan
        $psC = $peserta('c', $k1);
        $r = $kirim($t1, 'GET', "/modul/{$mBerjalan}/progres");
        $baris = array_column(array_map(fn ($b) => ['id' => $b['peserta']['id']] + $b, $r['json']['data']['baris'] ?? []), null, 'id');
        cek('Pemantauan pengampu: semua peserta kelas tampil, status sesuai label frontend', $r['status'] === 200 && ($baris[$psA]['status'] ?? '') === 'Selesai'
            && ($baris[$psC]['status'] ?? '') === 'Belum Membuka' && ($r['json']['data']['statusList'] ?? []) === ['Belum Membuka', 'Sedang Dipelajari', 'Selesai']);
        cek('Ringkasan pemantauan (terdaftar 2, sudah 1, belum 1)', ($r['json']['data']['ringkasan'] ?? []) === ['terdaftar' => 2, 'sudah' => 1, 'sedang' => 0, 'belum' => 1]);
        $kirim($admin, 'PUT', "/peserta/{$psA}", ['nama' => 'UJI Siswa a', 'email' => 'siswa-mt-a@uji.invalid', 'kelasId' => null, 'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $r = $kirim($t1, 'GET', "/modul/{$mBerjalan}/progres");
        $baris = array_column(array_map(fn ($b) => ['id' => $b['peserta']['id']] + $b, $r['json']['data']['baris'] ?? []), null, 'id');
        cek('Peserta yang pindah/keluar kelas tetap tampil (riwayat progres) dengan pindahKelas=true', ($baris[$psA]['pindahKelas'] ?? false) === true
            && $baris[$psA]['status'] === 'Selesai' && ($r['json']['data']['ringkasan']['terdaftar'] ?? 0) === 1);
        cek('Peserta yang keluar kelas tidak lagi dapat membaca modul kelas lamanya', $kirim($pa, 'GET', "/modul/{$mBerjalan}")['status'] === 403);
        cek('Pemantauan: pengajar lain → 403; admin → 200; peserta → 403', $kirim($t2, 'GET', "/modul/{$mBerjalan}/progres")['status'] === 403
            && $kirim($admin, 'GET', "/modul/{$mBerjalan}/progres")['status'] === 200 && $kirim($pa, 'GET', "/modul/{$mBerjalan}/progres")['status'] === 403);
        $kirim($t1, 'DELETE', "/modul/{$mBerjalan}");
        cek('Modul dihapus lunak → progres peserta tetap tersimpan', (int) $satu('SELECT COUNT(*) FROM progres_modul WHERE modul_id = ?', [$mBerjalan]) === 1);
    }

    // =====================================================================
    if ($jalan('S', 'Penyimpanan berkas lewat Apache')) {
        if ($urlApache === null || !str_ends_with($urlApache, '/backend/public')) {
            echo "  [LEWAT] memerlukan --url=…/backend/public di Apache\n";
            $dilewati++;
        } else {
            $root = substr($urlApache, 0, -strlen('/backend/public'));
            $pathFile = (string) $satu("SELECT path_simpan FROM berkas WHERE diunggah_oleh IN (SELECT id FROM users WHERE email LIKE '%@uji.invalid') AND path_simpan IS NOT NULL LIMIT 1");
            $k = new KlienUji($root);
            foreach (["/backend/storage/uploads/{$pathFile}", '/backend/storage/uploads/', '/backend/storage/', '/backend/storage/sessions/',
                "/BACKEND/Storage/Uploads/{$pathFile}", "/backend/public/../storage/uploads/{$pathFile}", "/backend/public/%2e%2e/storage/uploads/{$pathFile}"] as $p) {
                $r = $k->kirim('GET', $p);
                cek("Isi storage tidak dapat dibuka langsung: {$p}", $r['status'] >= 400 && $r['status'] < 500 && !str_contains($r['body'], '%PDF-'), (string) $r['status']);
            }
            $r = $admin->kirim('GET', '/berkas/' . (int) $satu('SELECT id FROM berkas WHERE path_simpan = ?', [$pathFile]));
            cek('Lewat Apache: berkas hanya keluar dari GET /berkas/{id} (200, nosniff)', $r['status'] === 200 && ($r['header']['x-content-type-options'][0] ?? '') === 'nosniff');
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
    array_map('unlink', glob("{$tmp}/*") ?: []);
    @rmdir($tmp);
    cek('Data uji dihapus; jumlah baris tabel terkait kembali seperti sebelum uji', $hitung() === $sebelum, "{$dihapus} baris");
    cek('Isi berkas uji dihapus dari disk (jumlah file storage kembali seperti semula)', $hitungFile() === $fileSebelum, $hitungFile() . " vs {$fileSebelum}");
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
if ($dilewati) {
    echo "\nCatatan: {$dilewati} bagian DILEWATI (bukan lulus).\n";
}
selesaiUji();
