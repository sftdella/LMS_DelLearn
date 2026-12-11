<?php
/**
 * Uji API Milestone 6 — Tugas, pengumpulan & penilaian:
 *   K kelola tugas (CRUD, validasi, role, kelas) · F berkas tugas (dokumentasi soal & file jawaban, isi file, hak unduh)
 *   S pengumpulan peserta (ketik/upload, deadline & terlambat, kirim ulang, status, jadwal, privasi)
 *   N penilaian (nilai & feedback, ubah nilai, batas pengajar, manipulasi) · P daftar pengumpulan, pemantauan, pindah kelas, hapus
 *   X bersamaan & akses langsung storage (Apache)
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_tugas.php
 *   C:\xampp\php\php.exe backend\tests\uji_tugas.php --url=http://localhost/dellearn/backend/public
 *   ... --bagian=KFS
 *
 * Bagian X memerlukan --url Apache; tanpa itu DILEWATI.
 * DATA UJI SEMENTARA: data berpenanda ("UJI …", "@uji.invalid") beserta tugas, pengumpulan, penilaian & berkasnya (termasuk
 * isi file di disk) DIHAPUS PERMANEN di akhir (blok finally). Data lain tidak disentuh.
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

$bagian = 'KFSNPX';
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

/** Hapus permanen data uji (urutan mengikuti FK) + isi berkas uji di disk. */
$bersihkan = function () use ($q, $folderStorage): int {
    $kelasUji = "SELECT id FROM kelas WHERE nama LIKE 'UJI %'";
    $psUji = "SELECT id FROM peserta WHERE email LIKE '%@uji.invalid'";
    $userUji = "SELECT id FROM users WHERE email LIKE '%@uji.invalid'";
    $tgUji = "SELECT id FROM tugas WHERE kelas_id IN ({$kelasUji})";
    $pcUji = "SELECT id FROM pengumpulan_tugas WHERE tugas_id IN ({$tgUji}) OR peserta_id IN ({$psUji})";
    $n = 0;
    $n += $q("DELETE FROM penilaian_tugas WHERE pengumpulan_id IN ({$pcUji})")->rowCount();
    $n += $q("DELETE FROM pengumpulan_tugas WHERE id IN (SELECT id FROM ({$pcUji}) x)")->rowCount();
    $n += $q("DELETE FROM tugas WHERE kelas_id IN ({$kelasUji})")->rowCount();
    foreach ($q("SELECT id, path_simpan FROM berkas WHERE diunggah_oleh IN ({$userUji})")->fetchAll() as $b) {
        if ($b['path_simpan'] !== null && is_file("{$folderStorage}/{$b['path_simpan']}")) {
            unlink("{$folderStorage}/{$b['path_simpan']}");
        }
        $n += $q('DELETE FROM berkas WHERE id = ?', [$b['id']])->rowCount();
    }
    $n += $q("DELETE FROM kelas_peserta WHERE peserta_id IN ({$psUji}) OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM pertemuan WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM peserta WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM kelas WHERE nama LIKE 'UJI %'")->rowCount();
    $n += $q("DELETE FROM pengajar WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM users WHERE email LIKE '%@uji.invalid'")->rowCount();
    return $n;
};
$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'berkas', 'tugas', 'pengumpulan_tugas', 'penilaian_tugas',
    'soal', 'opsi_jawaban', 'nilai'];
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($tabel, $tabel));
$hitungFile = fn () => is_dir($folderStorage) ? iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folderStorage, FilesystemIterator::SKIP_DOTS))) : 0;

$sisa = $bersihkan();
if ($sisa) {
    echo "Catatan: {$sisa} baris data uji lama dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();
$fileSebelum = $hitungFile();
[$url, $server] = siapkanServer($argv, 8097);
echo "API: {$url}\n";

// ---------- file uji (folder sementara) ----------
$tmp = sys_get_temp_dir() . '/dellearn-uji-tugas-' . bin2hex(random_bytes(4));
mkdir($tmp);
$buat = function (string $nama, string $isi) use ($tmp): string {
    file_put_contents("{$tmp}/{$nama}", $isi);
    return "{$tmp}/{$nama}";
};
$docx = function (string $nama, array $isi) use ($tmp): string {
    $z = new ZipArchive();
    $z->open("{$tmp}/{$nama}", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($isi as $path => $teks) {
        $z->addFromString($path, $teks);
    }
    $z->close();
    return "{$tmp}/{$nama}";
};
$isiPdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$fPdf = $buat('soal.pdf', $isiPdf);
$fPdf2 = $buat('jawaban.pdf', $isiPdf . "% jawaban\n");
$fPng = $buat('soal.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNgAAIAAAUAAen63NgAAAAASUVORK5CYII='));
$ct = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>';
$doc = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>';
$fDocx = $docx('jawaban.docx', ['[Content_Types].xml' => $ct, 'word/document.xml' => $doc]);
$fDocm = $docx('makro.docx', ['[Content_Types].xml' => $ct, 'word/document.xml' => $doc, 'word/vbaProject.bin' => 'makro']);
$fZip = $docx('arsip.docx', ['catatan.txt' => 'bukan dokumen word']);
$fDocxPalsu = $buat('palsu.docx', 'Ini teks biasa yang diberi nama .docx');
$fPalsuPdf = $buat('palsu.pdf', 'Ini dokumen teks biasa, bukan PDF.');
$fExe = $buat('program.exe', 'MZ bukan program sungguhan');
$fPhp = $buat('skrip.php', '<?php echo "bukan jawaban"; ?>');
$fGif = $buat('gambar.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
$fBesar = $buat('besar.pdf', '%PDF-1.4' . str_repeat('0', 10 * 1024 * 1024 + 1));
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
$kirim = function (KlienUji $k, string $m, string $p, $body = null) use (&$token): array {
    return $k->kirim($m, $p, $body, $m === 'GET' ? [] : ['X-CSRF-Token' => $token[spl_object_id($k)] ?? '']);
};
$unggah = function (KlienUji $k, string $path, string $file, string $nama, string $mime, array $isian = []) use (&$token): array {
    return $k->unggah($path, $file, $nama, $mime, $isian, ['X-CSRF-Token' => $token[spl_object_id($k)] ?? '']);
};
$err = fn (array $r, string $f) => $r['json']['errors'][$f] ?? null;
$pesan = fn (array $r) => (string) ($r['json']['pesan'] ?? '');
$data = fn (array $r, string $k) => $r['json']['data'][$k] ?? [];
$pengajar = function (string $kode) use ($q, $pdo, $akun): int {
    $q('INSERT INTO pengajar (kode, nama, email, mata_pelajaran_id) VALUES (?, ?, ?, 1)', ["UJI-{$kode}", "UJI Pengajar {$kode}", strtolower($kode) . '@uji.invalid']);
    $id = (int) $pdo->lastInsertId();
    $q('UPDATE pengajar SET user_id = ? WHERE id = ?', [$akun('uji-tg-' . strtolower($kode), 'pengajar'), $id]);
    return $id;
};
$hari = fn (int $n) => (new DateTimeImmutable('today'))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
$tidakAda = 2_000_000_000;

try {
    $akun('uji-tg-admin', 'admin');
    $admin = $masuk('uji-tg-admin');
    $tamu = new KlienUji($url);

    $pg1 = $pengajar('T1');
    $pg2 = $pengajar('T2');
    $kelas = fn (int $pg, string $nama) => (int) ($kirim($admin, 'POST', '/kelas', ['nama' => $nama, 'mapel' => 'Matematika', 'tingkat' => 'SMP Kelas 8',
        'pengajarId' => $pg, 'kapasitas' => 20, 'status' => 'Aktif'])['json']['data']['kelas']['id'] ?? 0);
    $k1 = $kelas($pg1, 'UJI Kelas Tugas 1');
    $k2 = $kelas($pg2, 'UJI Kelas Tugas 2');
    $k3 = $kelas($pg1, 'UJI Kelas Tugas Kosong');
    $pertemuan = fn (int $k, int $nomor, int $geser) => (int) ($kirim($admin, 'POST', "/kelas/{$k}/pertemuan", ['nomor' => $nomor, 'judul' => "UJI Topik {$nomor}",
        'tanggal' => $hari($geser), 'status' => 'Belum Dimulai', 'komponen' => []])['json']['data']['pertemuan']['id'] ?? 0);
    // P1 sudah Selesai, P2 Berjalan, P3 Belum Dimulai (jadwal otomatis dari tanggal)
    $pt = [1 => $pertemuan($k1, 1, -40), 2 => $pertemuan($k1, 2, -1), 3 => $pertemuan($k1, 3, 5)];
    $ptK2 = $pertemuan($k2, 1, -1);
    $ptK3 = $pertemuan($k3, 1, -1);
    $peserta = function (string $kode, ?int $kelasId) use ($kirim, $admin, $akun, $q): int {
        $r = $kirim($admin, 'POST', '/peserta', ['nama' => "UJI Siswa {$kode}", 'email' => "siswa-tg-{$kode}@uji.invalid", 'kelasId' => $kelasId,
            'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $id = (int) ($r['json']['data']['peserta']['id'] ?? 0);
        if (!$id) {
            throw new RuntimeException("Persiapan peserta {$kode} gagal: {$r['status']} " . json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        }
        $q('UPDATE peserta SET user_id = ? WHERE id = ?', [$akun("uji-tg-ps-{$kode}", 'peserta'), $id]);
        return $id;
    };
    $psA = $peserta('a', $k1);
    $psC = $peserta('c', $k1);
    $psB = $peserta('b', $k2);
    $psN = $peserta('n', null);
    $t1 = $masuk('uji-tg-t1');
    $t2 = $masuk('uji-tg-t2');
    $pa = $masuk('uji-tg-ps-a');
    $pc = $masuk('uji-tg-ps-c');
    $pb = $masuk('uji-tg-ps-b');
    $pn = $masuk('uji-tg-ps-n');
    if (!$k1 || !$k2 || !$k3 || in_array(0, $pt, true) || !$ptK2 || !$ptK3) {
        throw new RuntimeException('Persiapan data uji gagal.');
    }
    // Waktu acuan dari jam DATABASE (deadline & keterlambatan dihitung server dengan jam DB)
    $sekarangDb = fn () => (string) $satu("SELECT DATE_FORMAT(NOW(), '%Y-%m-%dT%H:%i:%s')");
    $menitDb = fn (int $geser) => (string) $satu("SELECT DATE_FORMAT(NOW() + INTERVAL ? MINUTE, '%Y-%m-%dT%H:%i')", [$geser]);
    $nanti = $hari(6) . 'T23:59';
    $dasar = ['kelasId' => $k1, 'pertemuanId' => $pt[2], 'judul' => 'UJI Tugas Dasar', 'deskripsi' => 'Kerjakan soal latihan lalu kumpulkan.',
        'soal' => 'Jelaskan langkah menyelesaikan 2x + 5 = 15.', 'metode' => 'keduanya', 'deadline' => $nanti, 'status' => 'Aktif'];
    $buatTugas = function (KlienUji $k, array $isi) use ($kirim): array {
        return $kirim($k, 'POST', '/tugas', $isi);
    };
    $idTg = fn (array $r) => (int) ($r['json']['data']['tugas']['id'] ?? 0);

    // =====================================================================
    $tgDasar = 0;
    if ($jalan('K', 'Kelola tugas: CRUD, validasi, role & kelas')) {
        $r = $buatTugas($t1, ['judul' => '  UJI   Tugas   Dasar ', 'status' => 'Draft'] + $dasar);
        $tg = $data($r, 'tugas');
        $tgDasar = (int) ($tg['id'] ?? 0);
        cek('Pengampu membuat tugas → 201; judul dirapikan; bentuk data = objek tugas frontend', $r['status'] === 201 && ($tg['judul'] ?? '') === 'UJI Tugas Dasar'
            && $tg['deadline'] === $nanti && $tg['metode'] === 'keduanya' && $tg['status'] === 'Draft' && $tg['fileSoal'] === null && $tg['pertemuanId'] === $pt[2]
            && $tg['pengumpulan'] === ['total' => 0, 'perluDinilai' => 0], $r['body']);
        $r = $buatTugas($t1, ['judul' => 'ab', 'pertemuanId' => $ptK2, 'deskripsi' => 'pendek', 'deadline' => '2026-13-40T25:61', 'status' => 'Selesai', 'metode' => 'lisan'] + $dasar);
        cek('Validasi gabungan (pesan frontend): judul < 3, pertemuan kelas lain, deskripsi < 10, deadline, status, metode', $r['status'] === 422
            && $err($r, 'judul') === 'Judul tugas minimal 3 karakter.' && $err($r, 'pertemuanId') === 'Pertemuan tidak termasuk kelas yang dipilih.'
            && $err($r, 'deskripsi') === 'Deskripsi minimal 10 karakter.' && $err($r, 'deadline') === 'Deadline tidak valid (isi tanggal dan jam).'
            && $err($r, 'status') === 'Pilih status tugas.' && $err($r, 'metode') === 'Pilih metode pengumpulan jawaban.', $r['body']);
        $r = $buatTugas($t1, ['judul' => '', 'deskripsi' => '', 'deadline' => '', 'pertemuanId' => null] + $dasar);
        cek('Isian wajib: judul, deskripsi, deadline, pertemuan', $err($r, 'judul') === 'Judul tugas wajib diisi.' && $err($r, 'deskripsi') === 'Deskripsi tugas wajib diisi.'
            && $err($r, 'deadline') === 'Deadline wajib diisi.' && $err($r, 'pertemuanId') === 'Pilih pertemuan.', $r['body']);
        $r = $buatTugas($t1, ['judul' => str_repeat('j', 101), 'deskripsi' => str_repeat('d', 501), 'soal' => str_repeat('s', 3001)] + $dasar);
        cek('Batas panjang: judul ≤ 100, deskripsi ≤ 500, soal ≤ 3000', $err($r, 'judul') === 'Judul tugas maksimal 100 karakter.'
            && $err($r, 'deskripsi') === 'Deskripsi maksimal 500 karakter.' && $err($r, 'soal') === 'Soal maksimal 3000 karakter.', $r['body']);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Mundur', 'deadline' => $hari(-2) . 'T23:59'] + $dasar);
        cek('Deadline sebelum tanggal pertemuan ditolak (tanggal ditampilkan)', str_starts_with((string) $err($r, 'deadline'), 'Deadline tidak boleh sebelum tanggal pertemuan ('), $r['body']);
        $r = $buatTugas($t1, ['judul' => 'UJI Tanpa Soal', 'soal' => '   '] + $dasar);
        cek('Soal teks & dokumentasi soal kosong → ditolak', $err($r, 'soal') === 'Isi soal tugas (teks) atau unggah dokumentasi soal (PDF/gambar).', $r['body']);
        cek('Judul sama di kelas yang sama ditolak (tanpa beda huruf besar/kecil)', $err($buatTugas($t1, ['judul' => 'uji tugas dasar'] + $dasar), 'judul') === 'Judul tugas sudah digunakan di kelas ini.');
        $r = $buatTugas($admin, ['kelasId' => $tidakAda, 'pertemuanId' => $tidakAda] + $dasar);
        cek('Kelas / pertemuan tidak ada → "Pilih kelas." / "Pilih pertemuan."', $err($r, 'kelasId') === 'Pilih kelas.' && $err($r, 'pertemuanId') === 'Pilih pertemuan.', $r['body']);
        cek('Pengajar lain di kelas yang tidak diampu → 403; peserta → 403; tamu → 401/403', $buatTugas($t2, ['judul' => 'UJI Tugas Asing'] + $dasar)['status'] === 403
            && $buatTugas($pa, $dasar)['status'] === 403 && in_array($tamu->kirim('POST', '/tugas', $dasar)['status'], [401, 403], true));
        $r = $buatTugas($t2, ['kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => 'UJI Tugas Dasar'] + $dasar);
        $tgK2 = $idTg($r);
        cek('Judul yang sama boleh di kelas lain (pengampu kelas 2)', $r['status'] === 201 && $tgK2 > 0, $r['body']);

        $r = $kirim($admin, 'GET', '/tugas');
        $id = array_column($data($r, 'tugas'), 'id');
        cek('Daftar Admin memuat tugas semua kelas', $r['status'] === 200 && in_array($tgDasar, $id, true) && in_array($tgK2, $id, true));
        cek('Daftar pengampu hanya kelas yang diampu; filter kelas lain → 403; filter tidak valid → 422',
            array_column($data($kirim($t1, 'GET', '/tugas'), 'tugas'), 'id') === [$tgDasar] && $kirim($t2, 'GET', "/tugas?kelasId={$k1}")['status'] === 403
            && $kirim($t1, 'GET', '/tugas?kelasId=abc')['status'] === 422 && $kirim($t1, 'GET', '/tugas?status=Selesai')['status'] === 422);
        cek('Filter status & pertemuan', array_column($data($kirim($t1, 'GET', "/tugas?status=Draft&pertemuanId={$pt[2]}"), 'tugas'), 'id') === [$tgDasar]
            && $data($kirim($t1, 'GET', '/tugas?status=Aktif'), 'tugas') === []);
        cek('Detail: pengajar lain → 403; Admin id tidak ada → 404; pengajar id tidak ada → 403', $kirim($t2, 'GET', "/tugas/{$tgDasar}")['status'] === 403
            && $kirim($admin, 'GET', "/tugas/{$tidakAda}")['status'] === 404 && $kirim($t1, 'GET', "/tugas/{$tidakAda}")['status'] === 403);

        $r = $kirim($t1, 'PUT', "/tugas/{$tgDasar}", ['metode' => 'ketik', 'deadline' => $hari(3) . 'T08:30', 'status' => 'Aktif'] + $dasar);
        $tg = $data($r, 'tugas');
        cek('Ubah tugas (metode, deadline, status) → 200', $r['status'] === 200 && $tg['metode'] === 'ketik' && $tg['deadline'] === $hari(3) . 'T08:30' && $tg['status'] === 'Aktif', $r['body']);
        cek('Pindah ke kelas yang tidak diampu → 403; pengajar lain mengubah → 403', $kirim($t1, 'PUT', "/tugas/{$tgDasar}", ['kelasId' => $k2, 'pertemuanId' => $ptK2] + $dasar)['status'] === 403
            && $kirim($t2, 'PUT', "/tugas/{$tgDasar}", $dasar)['status'] === 403);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Hapus'] + $dasar);
        $tgHapus = $idTg($r);
        cek('Hapus: pengajar lain → 403; pengampu → 200; lalu tidak tampil (Admin 404) dan judulnya dapat dipakai lagi',
            $kirim($t2, 'DELETE', "/tugas/{$tgHapus}")['status'] === 403 && $kirim($t1, 'DELETE', "/tugas/{$tgHapus}")['status'] === 200
            && $kirim($admin, 'GET', "/tugas/{$tgHapus}")['status'] === 404 && $kirim($t1, 'DELETE', "/tugas/{$tgHapus}")['status'] === 403
            && $satu('SELECT deleted_at IS NOT NULL FROM tugas WHERE id = ?', [$tgHapus]) == 1
            && $buatTugas($t1, ['judul' => 'UJI Tugas Hapus', 'status' => 'Draft'] + $dasar)['status'] === 201);
    }

    // =====================================================================
    $tgFile = $tgUpload = $soalPdf = 0;
    if ($jalan('F', 'Berkas tugas: dokumentasi soal & file jawaban')) {
        $r = $unggah($t1, '/berkas', $fPdf, 'soal.pdf', 'application/pdf', ['tujuan' => 'tugas_soal']);
        $soalPdf = (int) ($data($r, 'berkas')['id'] ?? 0);
        $r2 = $unggah($t1, '/berkas', $fPng, 'soal.png', 'image/png', ['tujuan' => 'tugas_soal']);
        $soalPng = (int) ($data($r2, 'berkas')['id'] ?? 0);
        cek('Unggah dokumentasi soal (tujuan tugas_soal) PDF & PNG → 201', $r['status'] === 201 && $r2['status'] === 201 && $soalPdf > 0 && $soalPng > 0
            && $data($r2, 'berkas')['tipe'] === 'image/png', $r['body']);
        $tolak = [
            [$fDocx, 'soal.docx', 'Format .docx tidak didukung. Gunakan PDF, JPG, JPEG, atau PNG.'],
            [$fGif, 'soal.gif', 'Format .gif tidak didukung. Gunakan PDF, JPG, JPEG, atau PNG.'],
            [$fPalsuPdf, 'palsu.pdf', 'File ini bukan PDF yang valid (isi file rusak atau bukan dokumen PDF).'],
            [$fPhp, 'skrip.php', 'Format .php tidak didukung. Gunakan PDF, JPG, JPEG, atau PNG.'],
            [$fBesar, 'besar.pdf', 'Ukuran file maksimal 10 MB.'],
            [$fKosong, 'kosong.pdf', 'File kosong. Pilih file lain.'],
        ];
        $hasil = array_map(fn ($x) => $err($unggah($t1, '/berkas', $x[0], $x[1], 'application/octet-stream', ['tujuan' => 'tugas_soal']), 'file'), $tolak);
        cek('Dokumentasi soal ditolak sesuai isi & ukuran: DOCX, GIF, PDF palsu, PHP, > 10 MB, kosong', $hasil === array_column($tolak, 2), json_encode($hasil, JSON_UNESCAPED_UNICODE));
        cek('Tujuan tugas_jawaban tidak boleh lewat POST /berkas (422); peserta tetap tidak dapat memakai POST /berkas (403)',
            $unggah($t1, '/berkas', $fPdf, 'x.pdf', 'application/pdf', ['tujuan' => 'tugas_jawaban'])['status'] === 422
            && $unggah($pa, '/berkas', $fPdf, 'x.pdf', 'application/pdf', ['tujuan' => 'tugas_soal'])['status'] === 403);

        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Dokumentasi', 'soal' => '', 'fileSoalId' => $soalPdf, 'metode' => 'upload'] + $dasar);
        $tgFile = $idTg($r);
        $tg = $data($r, 'tugas');
        cek('Tugas dengan dokumentasi soal saja (tanpa teks) → 201; fileSoal = metadata + URL berizin', $r['status'] === 201
            && ($tg['fileSoal']['id'] ?? 0) === $soalPdf && $tg['fileSoal']['url'] === "/berkas/{$soalPdf}" && $tg['fileSoal']['nama'] === 'soal.pdf' && $tg['soal'] === '', $r['body']);
        $soalT2 = (int) ($data($unggah($t2, '/berkas', $fPdf, 'milik-t2.pdf', 'application/pdf', ['tujuan' => 'tugas_soal']), 'berkas')['id'] ?? 0);
        $pesanFile = 'Dokumentasi soal tidak ditemukan. Unggah ulang file (PDF/JPG/JPEG/PNG, maks. 10 MB).';
        cek('Dokumentasi soal milik orang lain / sudah dipakai tugas lain / tidak ada → 422',
            $err($buatTugas($t1, ['judul' => 'UJI Pinjam 1', 'fileSoalId' => $soalT2] + $dasar), 'fileSoal') === $pesanFile
            && $err($buatTugas($t1, ['judul' => 'UJI Pinjam 2', 'fileSoalId' => $soalPdf] + $dasar), 'fileSoal') === $pesanFile
            && $err($buatTugas($t1, ['judul' => 'UJI Pinjam 3', 'fileSoalId' => $tidakAda] + $dasar), 'fileSoal') === $pesanFile);
        $ubahDok = ['judul' => 'UJI Tugas Dokumentasi', 'soal' => '', 'metode' => 'upload'] + $dasar;
        $r = $kirim($t1, 'PUT', "/tugas/{$tgFile}", $ubahDok);
        cek('Ubah tanpa isian fileSoalId → dokumentasi soal lama tetap', $r['status'] === 200 && ($data($r, 'tugas')['fileSoal']['id'] ?? 0) === $soalPdf, $r['body']);
        cek('Melepas dokumentasi soal tanpa teks soal → ditolak', $err($kirim($t1, 'PUT', "/tugas/{$tgFile}", ['fileSoalId' => null] + $ubahDok), 'soal') !== null);
        $r = $kirim($t1, 'PUT', "/tugas/{$tgFile}", ['fileSoalId' => $soalPng] + $ubahDok);
        cek('Ganti dokumentasi soal dengan file lain milik sendiri → 200', $r['status'] === 200 && ($data($r, 'tugas')['fileSoal']['id'] ?? 0) === $soalPng, $r['body']);
        $r = $kirim($t1, 'PUT', "/tugas/{$tgFile}", ['fileSoalId' => $soalPdf] + $ubahDok);
        cek('Kembali ke dokumentasi lama (milik sendiri, tidak dipakai lagi) → 200', $r['status'] === 200 && ($data($r, 'tugas')['fileSoal']['id'] ?? 0) === $soalPdf, $r['body']);

        // Hak unduh dokumentasi soal
        cek('Unduh dokumentasi soal: peserta kelasnya (tugas Aktif, pertemuan Berjalan) → 200 PDF; peserta kelas lain → 403; pengajar lain → 403; pengampu → 200',
            ($rr = $kirim($pa, 'GET', "/berkas/{$soalPdf}"))['status'] === 200 && str_starts_with($rr['body'], '%PDF-')
            && $kirim($pb, 'GET', "/berkas/{$soalPdf}")['status'] === 403 && $kirim($t2, 'GET', "/berkas/{$soalPdf}")['status'] === 403
            && $kirim($t1, 'GET', "/berkas/{$soalPdf}")['status'] === 200);
        $kirim($t1, 'PUT', "/tugas/{$tgFile}", ['status' => 'Draft'] + $ubahDok);
        $draft = $kirim($pa, 'GET', "/berkas/{$soalPdf}")['status'];
        $kirim($t1, 'PUT', "/tugas/{$tgFile}", ['pertemuanId' => $pt[3], 'deadline' => $hari(8) . 'T23:59'] + $ubahDok);
        $belum = $kirim($pa, 'GET', "/berkas/{$soalPdf}")['status'];
        $kirim($t1, 'PUT', "/tugas/{$tgFile}", $ubahDok);
        cek('Unduh dokumentasi soal ditolak saat tugas Draft (403) dan saat pertemuan Belum Dimulai (403)', $draft === 403 && $belum === 403, "{$draft} {$belum}");

        // File jawaban peserta: POST /tugas/{id}/berkas
        $r = $unggah($pa, "/tugas/{$tgFile}/berkas", $fPdf2, 'jawaban.pdf', 'application/pdf');
        $jwbPdf = (int) ($data($r, 'berkas')['id'] ?? 0);
        $r2 = $unggah($pa, "/tugas/{$tgFile}/berkas", $fDocx, 'jawaban.docx', 'application/octet-stream');
        cek('Peserta mengunggah file jawaban PDF & DOCX (isi diperiksa) → 201; DOCX tercatat sebagai dokumen Word', $r['status'] === 201 && $jwbPdf > 0
            && $r2['status'] === 201 && ($data($r2, 'berkas')['tipe'] ?? '') === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $r['body'] . $r2['body']);
        $jwbDocx = (int) ($data($r2, 'berkas')['id'] ?? 0);
        $tolak = [
            [$fDocm, 'makro.docx', 'File ini bukan dokumen Word (.docx) yang valid.'],
            [$fZip, 'arsip.docx', 'File ini bukan dokumen Word (.docx) yang valid.'],
            [$fDocxPalsu, 'palsu.docx', 'File ini bukan dokumen Word (.docx) yang valid.'],
            [$fExe, 'program.exe', 'Format .exe tidak didukung. Gunakan PDF, JPG, JPEG, PNG, atau DOCX.'],
            [$fPalsuPdf, 'palsu.pdf', 'File ini bukan PDF yang valid (isi file rusak atau bukan dokumen PDF).'],
            [$fBesar, 'besar.pdf', 'Ukuran file maksimal 10 MB.'],
        ];
        $hasil = array_map(fn ($x) => $err($unggah($pa, "/tugas/{$tgFile}/berkas", $x[0], $x[1], 'application/octet-stream'), 'file'), $tolak);
        cek('File jawaban ditolak: DOCX bermakro, ZIP bukan Word, teks bernama .docx, EXE, PDF palsu, > 10 MB', $hasil === array_column($tolak, 2), json_encode($hasil, JSON_UNESCAPED_UNICODE));
        $r = $pa->kirim('POST', "/tugas/{$tgFile}/berkas", null, ['X-CSRF-Token' => $token[spl_object_id($pa)]]);
        cek('Unggah tanpa file → 422 "Pilih file jawaban terlebih dahulu."', $err($r, 'file') === 'Pilih file jawaban terlebih dahulu.', $r['body']);
        cek('Unggah file jawaban: Admin/Pengajar → 403; peserta kelas lain → 403', $unggah($t1, "/tugas/{$tgFile}/berkas", $fPdf2, 'j.pdf', 'application/pdf')['status'] === 403
            && $unggah($pb, "/tugas/{$tgFile}/berkas", $fPdf2, 'j.pdf', 'application/pdf')['status'] === 403);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Ketik Saja', 'metode' => 'ketik'] + $dasar);
        $tgKetik = $idTg($r);
        $r = $unggah($pa, "/tugas/{$tgKetik}/berkas", $fPdf2, 'j.pdf', 'application/pdf');
        cek('Unggah file jawaban ke tugas "Ketik Langsung" → 422 dengan pesan metode', $err($r, 'metode') === 'Tugas ini hanya menerima jawaban dengan metode Ketik Langsung.', $r['body']);
        $r = $kirim($pa, 'GET', "/berkas/{$jwbDocx}?unduh=1");
        cek('Unduh DOCX: pemiliknya → 200 sebagai attachment; peserta lain → 403', $r['status'] === 200
            && str_starts_with($r['header']['content-disposition'][0] ?? '', 'attachment') && $kirim($pc, 'GET', "/berkas/{$jwbDocx}")['status'] === 403);
        $tgUpload = $tgFile;
    }

    // =====================================================================
    $pcA = 0;
    if ($jalan('S', 'Pengumpulan peserta: ketik/upload, deadline, kirim ulang, status, jadwal, privasi')) {
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Ditutup', 'status' => 'Ditutup', 'pertemuanId' => $pt[1], 'deadline' => $hari(-34) . 'T23:59'] + $dasar);
        $tgTutup = $idTg($r);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Draft', 'status' => 'Draft'] + $dasar);
        $tgDraft = $idTg($r);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Belum Dimulai', 'pertemuanId' => $pt[3], 'deadline' => $hari(9) . 'T23:59'] + $dasar);
        $tgBelum = $idTg($r);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Pertemuan Selesai', 'pertemuanId' => $pt[1], 'deadline' => $hari(-33) . 'T23:59'] + $dasar);
        $tgSelesai = $idTg($r);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Terlambat', 'deadline' => $hari(-1) . 'T00:00'] + $dasar);
        $tgLewat = $idTg($r);
        $r = $buatTugas($t1, ['judul' => 'UJI Tugas Utama'] + $dasar);
        $tgUtama = $idTg($r);
        if (!$tgTutup || !$tgDraft || !$tgBelum || !$tgSelesai || !$tgLewat || !$tgUtama) {
            throw new RuntimeException('Persiapan tugas bagian S gagal.');
        }

        $r = $kirim($pa, 'GET', '/tugas');
        $list = $data($r, 'tugas');
        $id = array_column($list, 'id');
        $per = array_column($list, null, 'id');
        cek('Daftar peserta: tugas Aktif & Ditutup kelasnya, TANPA Draft & tanpa tugas kelas lain; urut nomor pertemuan', $r['status'] === 200
            && in_array($tgTutup, $id, true) && in_array($tgUtama, $id, true) && !in_array($tgDraft, $id, true)
            && $per[$id[0]]['pertemuanId'] === $pt[1] && $per[end($id)]['pertemuanId'] === $pt[3], $r['body']);
        cek('Status peserta (statusItemPeserta): belum dikumpulkan / Ditutup; tanpa ringkasan pengumpulan kelas', ($per[$tgUtama]['statusPeserta'] ?? '') === 'Belum dikumpulkan'
            && ($per[$tgTutup]['statusPeserta'] ?? '') === 'Ditutup' && !array_key_exists('pengumpulan', $per[$tgUtama]) && $per[$tgUtama]['pengumpulanSaya'] === null
            && $per[$tgUtama]['akses'] === ['jadwal' => 'Berjalan', 'bolehBaca' => true, 'bolehKirim' => true, 'alasan' => '']);
        $b = $per[$tgBelum] ?? [];
        cek('Tugas di pertemuan Belum Dimulai: tampil, tetapi soal & dokumentasi soal disembunyikan dan tidak dapat dikirim', ($b['soal'] ?? 'x') === '' && $b['fileSoal'] === null
            && $b['akses']['bolehBaca'] === false && $b['akses']['bolehKirim'] === false && str_starts_with($b['akses']['alasan'], 'Pertemuan 3 belum dimulai'));
        cek('Detail peserta: Draft → 403; tugas kelas lain → 403; tidak ada → 403', $kirim($pa, 'GET', "/tugas/{$tgDraft}")['status'] === 403
            && $kirim($pb, 'GET', "/tugas/{$tgUtama}")['status'] === 403 && $kirim($pa, 'GET', "/tugas/{$tidakAda}")['status'] === 403);
        cek('Data kosong: peserta tanpa kelas → daftar []; kelas tanpa tugas → []', $data($kirim($pn, 'GET', '/tugas'), 'tugas') === []
            && $kirim($pn, 'GET', '/tugas')['status'] === 200 && $data($kirim($t1, 'GET', "/tugas?kelasId={$k3}"), 'tugas') === []);

        // Validasi jawaban ketik
        $kumpul = fn (KlienUji $k, int $id, array $isi) => $kirim($k, 'POST', "/tugas/{$id}/kumpul", $isi);
        cek('Jawaban ketik < 10 / > 3000 karakter ditolak (pesan frontend)', $err($kumpul($pa, $tgUtama, ['metode' => 'ketik', 'teks' => ' pendek  ']), 'teks') === 'Jawaban tugas minimal 10 karakter.'
            && $err($kumpul($pa, $tgUtama, ['metode' => 'ketik', 'teks' => str_repeat('a', 3001)]), 'teks') === 'Jawaban tugas maksimal 3000 karakter.');
        cek('Metode tidak dikenal / tidak diizinkan tugas → 422', $err($kumpul($pa, $tgUtama, ['metode' => 'lisan', 'teks' => 'Jawaban saya cukup panjang.']), 'metode') !== null
            && (isset($tgKetik) ? $err($kumpul($pa, $tgKetik, ['metode' => 'upload', 'berkasId' => 1]), 'metode') === 'Tugas ini hanya menerima jawaban dengan metode Ketik Langsung.' : true));
        cek('Upload tanpa berkasId → 422 "Pilih file jawaban terlebih dahulu."', $err($kumpul($pa, $tgUtama, ['metode' => 'upload']), 'file') === 'Pilih file jawaban terlebih dahulu.');

        // Kumpul ketik: nilai/status/waktu kiriman peserta diabaikan
        $awal = $sekarangDb();
        $r = $kumpul($pa, $tgUtama, ['metode' => 'ketik', 'teks' => '  2x = 10, jadi x = 5.  ', 'nilai' => 100, 'status' => 'Dinilai', 'terlambat' => false,
            'dikumpulkan' => '2000-01-01T00:00:00', 'pesertaId' => $psC]);
        $p = $data($r, 'pengumpulan');
        $pcA = (int) ($p['id'] ?? 0);
        cek('Kumpul ketik → 201 baru; teks dirapikan; waktu dari server; nilai/status/peserta kiriman diabaikan', $r['status'] === 201 && ($data($r, 'baru') === true)
            && $p['teks'] === '2x = 10, jadi x = 5.' && $p['metode'] === 'ketik' && $p['status'] === 'Dikumpulkan' && $p['nilai'] === null && $p['file'] === null
            && $p['pesertaId'] === $psA && $p['kelasId'] === $k1 && $p['terlambat'] === false && $p['dikumpulkan'] >= $awal, $r['body']);
        $r = $kumpul($pa, $tgUtama, ['teks' => 'Jawaban revisi: x = 5 karena 2x = 10.']);
        cek('Kirim ulang sebelum dinilai (metode ditebak dari teks) → 200, pengumpulan yang sama, 1 baris', $r['status'] === 200 && $data($r, 'baru') === false
            && ($data($r, 'pengumpulan')['id'] ?? 0) === $pcA && $data($r, 'pengumpulan')['teks'] === 'Jawaban revisi: x = 5 karena 2x = 10.'
            && (int) $satu('SELECT COUNT(*) FROM pengumpulan_tugas WHERE tugas_id = ? AND peserta_id = ?', [$tgUtama, $psA]) === 1, $r['body']);
        $r = $kirim($pa, 'GET', "/tugas/{$tgUtama}");
        cek('Detail peserta memuat pengumpulan miliknya; status Dikumpulkan; masih boleh kirim ulang', ($data($r, 'tugas')['pengumpulanSaya']['id'] ?? 0) === $pcA
            && $data($r, 'tugas')['statusPeserta'] === 'Dikumpulkan' && $data($r, 'tugas')['akses']['bolehKirim'] === true);

        // Keterlambatan (deadline berlaku sampai detik :59)
        $r = $kumpul($pa, $tgLewat, ['metode' => 'ketik', 'teks' => 'Jawaban setelah tenggat lewat.']);
        cek('Lewat deadline tetap diterima (201) dan ditandai terlambat', $r['status'] === 201 && ($data($r, 'pengumpulan')['terlambat'] ?? null) === true, $r['body']);
        $detik = (int) substr($sekarangDb(), 17, 2);
        if ($detik > 45) {
            sleep(61 - $detik);   // hindari pergantian menit di tengah uji
        }
        $menitIni = $menitDb(0);
        $q('UPDATE tugas SET deadline = ? WHERE id = ?', [str_replace('T', ' ', $menitIni) . ':00', $tgLewat]);
        $rIni = $kumpul($pc, $tgLewat, ['metode' => 'ketik', 'teks' => 'Dikirim pada menit tenggat.']);
        $q('UPDATE tugas SET deadline = ? WHERE id = ?', [str_replace('T', ' ', $menitDb(-1)) . ':00', $tgLewat]);
        $rLalu = $kumpul($pc, $tgLewat, ['metode' => 'ketik', 'teks' => 'Dikirim semenit setelah tenggat.']);
        cek('Tenggat berlaku sampai detik :59 menit tenggat (tepat waktu); semenit sesudahnya terlambat',
            ($data($rIni, 'pengumpulan')['terlambat'] ?? null) === false && ($data($rLalu, 'pengumpulan')['terlambat'] ?? null) === true, $rIni['body'] . $rLalu['body']);

        // Upload: berkas milik sendiri, tidak boleh meminjam
        if ($tgUpload) {
            $jwb = (int) ($data($unggah($pc, "/tugas/{$tgUpload}/berkas", $fPdf2, 'jawaban-c.pdf', 'application/pdf'), 'berkas')['id'] ?? 0);
            $r = $kumpul($pc, $tgUpload, ['metode' => 'upload', 'berkasId' => $jwb]);
            $pcC = (int) ($data($r, 'pengumpulan')['id'] ?? 0);
            cek('Kumpul upload dengan file unggahan sendiri → 201; file jawaban = metadata + URL', $r['status'] === 201 && ($data($r, 'pengumpulan')['file']['id'] ?? 0) === $jwb
                && $data($r, 'pengumpulan')['teks'] === '', $r['body']);
            cek('Kirim ulang dengan file yang sama → 200', ($rr = $kumpul($pc, $tgUpload, ['metode' => 'upload', 'berkasId' => $jwb]))['status'] === 200
                && ($data($rr, 'pengumpulan')['id'] ?? 0) === $pcC, $rr['body']);
            $pesanJwb = 'File jawaban tidak ditemukan. Unggah ulang file (PDF/JPG/JPEG/PNG/DOCX, maks. 10 MB).';
            cek('Meminjam file: milik peserta lain / dokumentasi soal / file yang sudah dipakai pengumpulan lain / tidak ada → 422',
                $err($kumpul($pa, $tgUpload, ['metode' => 'upload', 'berkasId' => $jwb]), 'file') === $pesanJwb
                && $err($kumpul($pc, $tgUpload, ['metode' => 'upload', 'berkasId' => $soalPdf]), 'file') === $pesanJwb
                && $err($kumpul($pc, $tgUtama, ['metode' => 'upload', 'berkasId' => $jwb]), 'file') === $pesanJwb
                && $err($kumpul($pc, $tgUpload, ['metode' => 'upload', 'berkasId' => $tidakAda]), 'file') === $pesanJwb);
            cek('Privasi file jawaban: pemilik & pengampu → 200; peserta lain → 403; pengajar lain → 403',
                $kirim($pc, 'GET', "/berkas/{$jwb}")['status'] === 200 && $kirim($t1, 'GET', "/berkas/{$jwb}")['status'] === 200
                && $kirim($pa, 'GET', "/berkas/{$jwb}")['status'] === 403 && $kirim($t2, 'GET', "/berkas/{$jwb}")['status'] === 403);
        }

        // Status & jadwal
        $r = $kumpul($pa, $tgTutup, ['metode' => 'ketik', 'teks' => 'Jawaban untuk tugas yang ditutup.']);
        cek('Tugas Ditutup → 409 "Pengumpulan tugas ini sudah ditutup oleh pengajar."', $r['status'] === 409 && $pesan($r) === 'Pengumpulan tugas ini sudah ditutup oleh pengajar.', $r['body']);
        cek('Tugas Draft → 403; tugas kelas lain → 403; tidak ada → 403', $kumpul($pa, $tgDraft, ['teks' => 'Jawaban tugas draft.'])['status'] === 403
            && $kumpul($pb, $tgUtama, ['teks' => 'Jawaban dari kelas lain.'])['status'] === 403 && $kumpul($pa, $tidakAda, ['teks' => 'Jawaban tugas fiktif.'])['status'] === 403);
        $r = $kumpul($pa, $tgBelum, ['metode' => 'ketik', 'teks' => 'Jawaban terlalu awal sekali.']);
        $r2 = $kumpul($pa, $tgSelesai, ['metode' => 'ketik', 'teks' => 'Jawaban setelah pertemuan selesai.']);
        cek('Pertemuan Belum Dimulai / Selesai → 403 dengan alasan jadwal', $r['status'] === 403 && str_starts_with($pesan($r), 'Pertemuan 3 belum dimulai')
            && $r2['status'] === 403 && str_starts_with($pesan($r2), 'Pertemuan 1 sudah selesai'), $r['body'] . $r2['body']);
        $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'manual', 'status' => 'Berjalan']);
        $r = $kumpul($pa, $tgBelum, ['metode' => 'ketik', 'teks' => 'Pertemuan dibuka pengajar lebih awal.']);
        $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'otomatis']);
        cek('Pertemuan dibuka manual (override) → pengumpulan diterima', $r['status'] === 201, $r['body']);

        // Privasi & role
        $r = $kirim($pc, 'GET', "/tugas/{$tgUtama}");
        cek('Peserta lain hanya melihat pengumpulannya sendiri (bukan milik A)', $r['status'] === 200 && $data($r, 'tugas')['pengumpulanSaya'] === null
            && !str_contains($r['body'], 'Jawaban revisi'));
        cek('Peserta tidak dapat membuka daftar pengumpulan (403) atau menilai (403)', $kirim($pa, 'GET', "/tugas/{$tgUtama}/pengumpulan")['status'] === 403
            && $kirim($pa, 'PUT', "/pengumpulan/{$pcA}/nilai", ['nilai' => 100])['status'] === 403);
        cek('Admin/Pengajar tidak dapat mengumpulkan (403); tamu → 401/403', $kumpul($t1, $tgUtama, ['teks' => 'Jawaban dari pengajar.'])['status'] === 403
            && $kumpul($admin, $tgUtama, ['teks' => 'Jawaban dari admin.'])['status'] === 403
            && in_array($tamu->kirim('POST', "/tugas/{$tgUtama}/kumpul", ['teks' => 'x'])['status'], [401, 403], true));
        $r = $kirim($pa, 'POST', "/tugas/{$tgUtama}/kumpul", null);
        cek('Body kosong → 422 (jawaban ketik wajib)', $r['status'] === 422, $r['body']);
    }

    // =====================================================================
    if ($jalan('N', 'Penilaian: nilai & feedback, ubah nilai, batas pengajar, manipulasi')) {
        if (!$pcA) {
            throw new RuntimeException('Bagian N memerlukan data bagian S.');
        }
        $nilai = fn (KlienUji $k, int $id, array $isi) => $kirim($k, 'PUT', "/pengumpulan/{$id}/nilai", $isi);
        $r = $nilai($t1, $pcA, ['nilai' => '', 'catatan' => '']);
        $r2 = $nilai($t1, $pcA, ['nilai' => '7.5', 'catatan' => str_repeat('c', 501)]);
        cek('Validasi nilai (pesan frontend): wajib, bilangan bulat, 0–100; feedback ≤ 500', $err($r, 'nilai') === 'Nilai wajib diisi.'
            && $err($r2, 'nilai') === 'Nilai harus berupa bilangan bulat.' && $err($r2, 'catatan') === 'Feedback maksimal 500 karakter.'
            && $err($nilai($t1, $pcA, ['nilai' => 101]), 'nilai') === 'Nilai harus antara 0–100.' && $err($nilai($t1, $pcA, ['nilai' => -1]), 'nilai') === 'Nilai harus antara 0–100.'
            && $err($nilai($t1, $pcA, ['nilai' => 'abc']), 'nilai') === 'Nilai harus berupa bilangan bulat.', $r['body'] . $r2['body']);
        $pesanNilai = 'Pengumpulan tugas tidak ditemukan atau Anda tidak memiliki akses untuk menilainya.';
        $r = $nilai($t2, $pcA, ['nilai' => 50]);
        cek('Pengajar lain tidak dapat menilai (403, pesan frontend); pengajar id tidak ada → 403; Admin id tidak ada → 404',
            $r['status'] === 403 && $pesan($r) === $pesanNilai && $nilai($t1, $tidakAda, ['nilai' => 50])['status'] === 403
            && $nilai($admin, $tidakAda, ['nilai' => 50])['status'] === 404, $r['body']);
        $awal = $sekarangDb();
        $r = $nilai($t1, $pcA, ['nilai' => '85', 'catatan' => '  Bagus, langkahnya runtut.  ', 'dinilaiOleh' => 'Orang Lain', 'status' => 'Dikumpulkan']);
        $p = $data($r, 'pengumpulan');
        cek('Pengampu menilai → 200; status Dinilai; penilai & waktu dari server (isian lain diabaikan)', $r['status'] === 200 && $p['nilai'] === 85
            && $p['catatan'] === 'Bagus, langkahnya runtut.' && $p['status'] === 'Dinilai' && $p['dinilaiOleh'] === 'UJI uji-tg-t1' && $p['dinilaiPada'] >= $awal, $r['body']);
        $r = $kirim($pa, 'GET', "/tugas/{$tgUtama}");
        $tg = $data($r, 'tugas');
        cek('Peserta melihat nilai & feedback miliknya; status Dinilai; tidak boleh kirim ulang', $tg['statusPeserta'] === 'Dinilai' && $tg['nilai'] === 85
            && $tg['pengumpulanSaya']['catatan'] === 'Bagus, langkahnya runtut.' && $tg['akses']['bolehKirim'] === false
            && $tg['akses']['alasan'] === 'Tugas sudah dinilai pengajar. Jawaban tidak dapat diubah lagi.', $r['body']);
        $r = $kirim($pa, 'POST', "/tugas/{$tgUtama}/kumpul", ['metode' => 'ketik', 'teks' => 'Mencoba mengubah setelah dinilai.']);
        cek('Kirim ulang setelah dinilai → 409 (pesan frontend); jawaban tidak berubah', $r['status'] === 409 && $pesan($r) === 'Tugas sudah dinilai pengajar dan tidak dapat dikirim ulang.'
            && $satu('SELECT teks FROM pengumpulan_tugas WHERE id = ?', [$pcA]) === 'Jawaban revisi: x = 5 karena 2x = 10.', $r['body']);
        $r = $nilai($admin, $pcA, ['nilai' => 90, 'catatan' => '']);
        cek('Ubah nilai (Admin) → 200; tetap 1 baris penilaian; feedback dikosongkan; penilai diperbarui', $r['status'] === 200 && ($data($r, 'pengumpulan')['nilai'] ?? 0) === 90
            && $data($r, 'pengumpulan')['catatan'] === '' && $data($r, 'pengumpulan')['dinilaiOleh'] === 'UJI uji-tg-admin'
            && (int) $satu('SELECT COUNT(*) FROM penilaian_tugas WHERE pengumpulan_id = ?', [$pcA]) === 1, $r['body']);
        cek('Nilai 0 & 100 diterima (batas)', ($data($nilai($t1, $pcA, ['nilai' => 0]), 'pengumpulan')['nilai'] ?? -1) === 0
            && ($data($nilai($t1, $pcA, ['nilai' => 100]), 'pengumpulan')['nilai'] ?? -1) === 100);
        $nilai($t1, $pcA, ['nilai' => 80, 'catatan' => 'Nilai akhir.']);
        cek('Manipulasi lewat peserta: PUT nilai → 403; nilai di database tetap 80', $nilai($pa, $pcA, ['nilai' => 100])['status'] === 403
            && (int) $satu('SELECT nilai FROM penilaian_tugas WHERE pengumpulan_id = ?', [$pcA]) === 80);
        if ($tgUpload) {
            $r = $unggah($pa, "/tugas/{$tgUpload}/berkas", $fPdf2, 'j.pdf', 'application/pdf');
            $pcCU = (int) $satu('SELECT id FROM pengumpulan_tugas WHERE tugas_id = ? AND peserta_id = ?', [$tgUpload, $psC]);
            $nilai($t1, $pcCU, ['nilai' => 70]);
            $r2 = $unggah($pc, "/tugas/{$tgUpload}/berkas", $fPdf2, 'j.pdf', 'application/pdf');
            cek('Unggah file jawaban setelah dinilai → 409', $r['status'] === 201 && $r2['status'] === 409, $r['body'] . $r2['body']);
        }
    }

    // =====================================================================
    if ($jalan('P', 'Daftar pengumpulan, pemantauan, pindah kelas & hapus')) {
        $tgUtama = (int) $satu("SELECT id FROM tugas WHERE kelas_id = ? AND judul = 'UJI Tugas Utama' AND deleted_at IS NULL", [$k1]);
        if (!$tgUtama || !$pcA) {
            throw new RuntimeException('Bagian P memerlukan data bagian S & N.');
        }
        $q('INSERT INTO pengumpulan_tugas (tugas_id, peserta_id, kelas_id, metode, teks, dikumpulkan_pada, terlambat) VALUES (?, ?, ?, ?, ?, NOW(), 1)',
            [$tgUtama, $psC, $k1, 'ketik', 'Jawaban C yang terlambat.']);
        $r = $kirim($t1, 'GET', "/tugas/{$tgUtama}/pengumpulan");
        $baris = $r['json']['data']['baris'] ?? [];
        $per = [];
        foreach ($baris as $x) {
            $per[$x['peserta']['id']] = $x;
        }
        $rk = $r['json']['data']['ringkasan'] ?? [];
        cek('Daftar pengumpulan: semua peserta kelas tampil (belum mengumpulkan juga) + status getPengumpulanTugas', $r['status'] === 200 && count($baris) === 2
            && $per[$psA]['status'] === 'Dinilai' && $per[$psA]['statusPemantauan'] === 'Sudah Dinilai' && $per[$psA]['nilai'] === 80
            && $per[$psC]['status'] === 'Perlu dinilai' && $per[$psC]['statusPemantauan'] === 'Sudah Mengumpulkan' && $per[$psC]['nilai'] === null, $r['body']);
        cek('Ringkasan: peserta 2, mengumpulkan 2, perlu dinilai 1, dinilai 1, terlambat 1, rata-rata 80', $rk['peserta'] === 2 && $rk['mengumpulkan'] === 2
            && $rk['perluDinilai'] === 1 && $rk['dinilai'] === 1 && $rk['terlambat'] === 1 && $rk['rataRata'] == 80 && $rk['terdaftar'] === 2 && $rk['sudah'] === 2
            && $rk['belum'] === 0 && $rk['bernilai'] === 1, json_encode($rk));
        $q('DELETE FROM pengumpulan_tugas WHERE tugas_id = ? AND peserta_id = ?', [$tgUtama, $psC]);
        $r = $kirim($t1, 'GET', "/tugas/{$tgUtama}/pengumpulan");
        $per = array_column(array_map(fn ($x) => ['id' => $x['peserta']['id']] + $x, $r['json']['data']['baris'] ?? []), null, 'id');
        cek('Peserta yang belum mengumpulkan: "Belum mengumpulkan" (tugas Aktif)', ($per[$psC]['status'] ?? '') === 'Belum mengumpulkan'
            && $per[$psC]['statusPemantauan'] === 'Belum Mengumpulkan' && $per[$psC]['pengumpulan'] === null);
        $kirim($t1, 'PUT', "/tugas/{$tgUtama}", ['judul' => 'UJI Tugas Utama', 'status' => 'Ditutup'] + $dasar);
        $r = $kirim($t1, 'GET', "/tugas/{$tgUtama}/pengumpulan");
        $per = array_column(array_map(fn ($x) => ['id' => $x['peserta']['id']] + $x, $r['json']['data']['baris'] ?? []), null, 'id');
        cek('Setelah tugas Ditutup: "Tidak mengumpulkan"; nilai yang sudah ada tetap dapat diubah', ($per[$psC]['status'] ?? '') === 'Tidak mengumpulkan'
            && $per[$psC]['statusPemantauan'] === 'Tidak Mengumpulkan' && $kirim($t1, 'PUT', "/pengumpulan/{$pcA}/nilai", ['nilai' => 82])['status'] === 200);
        $r = $kirim($t1, 'GET', "/tugas?kelasId={$k1}");
        $per = array_column($data($r, 'tugas'), null, 'id');
        cek('Daftar staf: jumlah pengumpulan per tugas (total & perlu dinilai)', ($per[$tgUtama]['pengumpulan'] ?? null) === ['total' => 1, 'perluDinilai' => 0], $r['body']);
        cek('Daftar pengumpulan: pengajar lain → 403; peserta → 403; Admin id tidak ada → 404', $kirim($t2, 'GET', "/tugas/{$tgUtama}/pengumpulan")['status'] === 403
            && $kirim($pc, 'GET', "/tugas/{$tgUtama}/pengumpulan")['status'] === 403 && $kirim($admin, 'GET', "/tugas/{$tidakAda}/pengumpulan")['status'] === 404);
        $r = $buatTugas($t1, ['kelasId' => $k3, 'pertemuanId' => $ptK3, 'judul' => 'UJI Tugas Kelas Kosong'] + $dasar);
        $r = $kirim($t1, 'GET', '/tugas/' . $idTg($r) . '/pengumpulan');
        cek('Data kosong: kelas tanpa peserta → baris [], ringkasan nol, rata-rata null', $r['status'] === 200 && $r['json']['data']['baris'] === []
            && $r['json']['data']['ringkasan']['peserta'] === 0 && $r['json']['data']['ringkasan']['rataRata'] === null, $r['body']);

        // Pindah kelas: pengumpulan tetap di kelas lama (pindahKelas), peserta tidak lagi melihat tugas kelas lama
        $r = $kirim($admin, 'PUT', "/peserta/{$psA}", ['nama' => 'UJI Siswa a', 'email' => 'siswa-tg-a@uji.invalid', 'kelasId' => $k2, 'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $r2 = $kirim($t1, 'GET', "/tugas/{$tgUtama}/pengumpulan");
        $per = array_column(array_map(fn ($x) => ['id' => $x['peserta']['id']] + $x, $r2['json']['data']['baris'] ?? []), null, 'id');
        cek('Peserta pindah kelas: tetap tampil di pengumpulan kelas lama (pindahKelas), nilai tetap; tidak lagi dapat membuka tugas kelas lama',
            $r['status'] === 200 && ($per[$psA]['pindahKelas'] ?? false) === true && $per[$psA]['nilai'] === 82 && $r2['json']['data']['ringkasan']['peserta'] === 1
            && $kirim($pa, 'GET', "/tugas/{$tgUtama}")['status'] === 403 && (int) $satu('SELECT kelas_id FROM pengumpulan_tugas WHERE id = ?', [$pcA]) === $k1, $r2['body']);

        // Hapus tugas yang sudah punya pengumpulan & nilai → hapus lunak, riwayat tetap
        $r = $kirim($t1, 'DELETE', "/tugas/{$tgUtama}");
        cek('Hapus tugas bernilai → 200; pengumpulan & penilaian tetap tersimpan; tidak lagi tampil / dapat dinilai',
            $r['status'] === 200 && (int) $satu('SELECT COUNT(*) FROM pengumpulan_tugas WHERE tugas_id = ?', [$tgUtama]) === 1
            && (int) $satu('SELECT COUNT(*) FROM penilaian_tugas WHERE pengumpulan_id = ?', [$pcA]) === 1
            && $kirim($admin, 'GET', "/tugas/{$tgUtama}/pengumpulan")['status'] === 404 && $kirim($admin, 'PUT', "/pengumpulan/{$pcA}/nilai", ['nilai' => 50])['status'] === 404
            && !in_array($tgUtama, array_column($data($kirim($pc, 'GET', '/tugas'), 'tugas'), 'id'), true), $r['body']);
    }

    // =====================================================================
    if ($jalan('X', 'Pengumpulan bersamaan & akses langsung storage (Apache)')) {
        if ($urlApache === null) {
            echo "  [LEWAT] memerlukan --url Apache (server PHP bawaan melayani request satu per satu)\n";
            $dilewati++;
        } else {
            $psD = $peserta('d', $k1);
            $r = $buatTugas($t1, ['judul' => 'UJI Tugas Paralel'] + $dasar);
            $tgP = $idTg($r);
            $sesi = array_map(fn () => $masuk('uji-tg-ps-d'), range(1, 8));
            $paralel = function (array $daftar) use ($url, &$token): array {
                $mh = curl_multi_init();
                $hs = [];
                foreach ($daftar as $i => [$k, $m, $p, $b]) {
                    $h = curl_init($url . $p);
                    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                        CURLOPT_POSTFIELDS => json_encode($b ?? new stdClass()), CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                            'X-CSRF-Token: ' . ($token[spl_object_id($k)] ?? ''),
                            'Cookie: ' . implode('; ', array_map(fn ($a, $v) => "{$a}={$v}", array_keys($k->cookie), $k->cookie))]]);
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
            $ringkas = fn (array $h) => implode(',', array_map(fn ($x) => $x[0], $h));
            $h = $paralel(array_map(fn ($i) => [$sesi[$i], 'POST', "/tugas/{$tgP}/kumpul", ['metode' => 'ketik', 'teks' => "Jawaban paralel nomor {$i}."]], range(0, 7)));
            $id = array_unique(array_map(fn ($x) => (int) ($x[1]['data']['pengumpulan']['id'] ?? 0), $h));
            cek('8 × kumpul bersamaan (peserta sama): satu 201, tujuh 200, satu pengumpulan yang sama, 1 baris',
                count(array_filter($h, fn ($x) => $x[0] === 201)) === 1 && count(array_filter($h, fn ($x) => $x[0] === 200)) === 7 && count($id) === 1
                && (int) $satu('SELECT COUNT(*) FROM pengumpulan_tugas WHERE tugas_id = ? AND peserta_id = ?', [$tgP, $psD]) === 1, $ringkas($h));
            $pcD = (int) reset($id);
            // Kirim ulang & penilaian bersamaan: tidak ada galat; setelah dinilai tidak ada jawaban yang menimpa
            $daftar = array_map(fn ($i) => [$sesi[$i], 'POST', "/tugas/{$tgP}/kumpul", ['metode' => 'ketik', 'teks' => "Revisi paralel nomor {$i}."]], range(0, 6));
            $daftar[] = [$t1, 'PUT', "/pengumpulan/{$pcD}/nilai", ['nilai' => 77, 'catatan' => 'Dinilai di tengah kiriman.']];
            $h = $paralel($daftar);
            $teksAkhir = (string) $satu('SELECT teks FROM pengumpulan_tugas WHERE id = ?', [$pcD]);
            $kode = array_map(fn ($x) => $x[0], $h);
            // Kiriman yang diproses SETELAH penilaian harus 409; teks akhir = kiriman 200 terakhir sebelum penilaian (atau jawaban awal)
            cek('7 × kirim ulang + 1 × penilaian bersamaan: hanya 200/409 (tanpa 500); penilaian 200; status akhir Dinilai, nilai 77, 1 baris penilaian',
                !array_diff($kode, [200, 409]) && end($kode) === 200 && $satu('SELECT status FROM pengumpulan_tugas WHERE id = ?', [$pcD]) === 'Dinilai'
                && (int) $satu('SELECT nilai FROM penilaian_tugas WHERE pengumpulan_id = ?', [$pcD]) === 77
                && (int) $satu('SELECT COUNT(*) FROM penilaian_tugas WHERE pengumpulan_id = ?', [$pcD]) === 1 && str_contains($teksAkhir, 'paralel nomor'),
                $ringkas($h));
            $h = $paralel(array_map(fn ($k) => [$k, 'POST', "/tugas/{$tgP}/kumpul", ['metode' => 'ketik', 'teks' => 'Setelah dinilai, paralel.']], $sesi));
            cek('8 × kirim ulang setelah dinilai → semua 409; jawaban tidak berubah', count(array_filter($h, fn ($x) => $x[0] === 409)) === 8
                && $satu('SELECT teks FROM pengumpulan_tugas WHERE id = ?', [$pcD]) === $teksAkhir, $ringkas($h));

            // Isi file tugas tidak dapat dibuka langsung lewat Apache (hanya lewat GET /berkas/{id} berizin)
            $jwb = $unggah($pc, "/tugas/{$tgP}/berkas", $fPdf2, 'langsung.pdf', 'application/pdf');   // peserta C belum mengumpulkan tugas ini
            $path = (string) $satu('SELECT path_simpan FROM berkas WHERE id = ?', [(int) ($data($jwb, 'berkas')['id'] ?? 0)]);
            $dasarApp = dirname($url);   // …/dellearn/backend
            $langsung = (new KlienUji($dasarApp))->kirim('GET', "/storage/uploads/{$path}");
            cek('File jawaban tidak dapat dibuka langsung dari folder storage (Apache menolak)', $path !== '' && $langsung['status'] >= 400 && $langsung['status'] < 500
                && !str_contains($langsung['body'], '%PDF-'), "{$langsung['status']} {$path}");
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
