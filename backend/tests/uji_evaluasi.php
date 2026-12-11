<?php
/**
 * Uji API Milestone 5 — Evaluasi & pengerjaan:
 *   E evaluasi (Pretest/Latihan/Kuis) · Q Kelola Soal & versi soal · T Try Out · A Aktivitas Interaktif (8 tipe)
 *   P pengerjaan & penilaian server · L kunci alur berurutan & komponen siap · M pemantauan · X bersamaan (Apache)
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_evaluasi.php
 *   C:\xampp\php\php.exe backend\tests\uji_evaluasi.php --url=http://localhost/dellearn/backend/public
 *   ... --bagian=EQT
 *
 * Bagian X memerlukan --url Apache (server PHP bawaan memproses satu request sekaligus); tanpa itu DILEWATI.
 * DATA UJI SEMENTARA: data berpenanda ("UJI …", "@uji.invalid") beserta evaluasi, soal, percobaan & jawabannya
 * DIHAPUS PERMANEN di akhir (blok finally). Soal bank & data lain tidak disentuh.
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

$bagian = 'EQTAPLMX';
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

/** Hapus permanen data uji (urutan mengikuti FK & trigger riwayat jawaban). */
$bersihkan = function () use ($q, $folderStorage): int {
    $kelasUji = "SELECT id FROM kelas WHERE nama LIKE 'UJI %'";
    $evUji = "SELECT id FROM evaluasi WHERE kelas_id IN ({$kelasUji})";
    $psUji = "SELECT id FROM peserta WHERE email LIKE '%@uji.invalid'";
    $userUji = "SELECT id FROM users WHERE email LIKE '%@uji.invalid'";
    $pcUji = "SELECT id FROM percobaan WHERE evaluasi_id IN ({$evUji}) OR peserta_id IN ({$psUji})";
    $n = 0;
    $n += $q("DELETE FROM jawaban_aktivitas WHERE percobaan_id IN ({$pcUji})")->rowCount();
    $n += $q("DELETE FROM jawaban_peserta WHERE percobaan_id IN ({$pcUji})")->rowCount();
    $n += $q("DELETE FROM percobaan WHERE id IN (SELECT id FROM ({$pcUji}) x)")->rowCount();
    $n += $q("DELETE FROM aktivitas_opsi WHERE item_id IN (SELECT id FROM aktivitas_item WHERE evaluasi_id IN ({$evUji}))")->rowCount();
    $n += $q("DELETE FROM aktivitas_item WHERE evaluasi_id IN ({$evUji})")->rowCount();
    $n += $q("DELETE FROM aktivitas_kategori WHERE evaluasi_id IN ({$evUji})")->rowCount();
    $n += $q("DELETE FROM evaluasi_soal WHERE evaluasi_id IN ({$evUji})")->rowCount();
    $n += $q("DELETE FROM tryout WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM evaluasi WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("UPDATE soal SET induk_id = NULL WHERE kelas_id IN ({$kelasUji})")->rowCount() * 0;
    $n += $q("DELETE FROM opsi_jawaban WHERE soal_id IN (SELECT id FROM soal WHERE kelas_id IN ({$kelasUji}))")->rowCount();
    $n += $q("DELETE FROM soal WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM progres_modul WHERE modul_id IN (SELECT id FROM modul WHERE kelas_id IN ({$kelasUji})) OR peserta_id IN ({$psUji})")->rowCount();
    $n += $q("DELETE FROM modul_file WHERE modul_id IN (SELECT id FROM modul WHERE kelas_id IN ({$kelasUji}))")->rowCount();
    $n += $q("DELETE FROM modul WHERE kelas_id IN ({$kelasUji})")->rowCount();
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
$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'modul', 'progres_modul', 'berkas', 'evaluasi', 'tryout',
    'soal', 'opsi_jawaban', 'evaluasi_soal', 'aktivitas_kategori', 'aktivitas_item', 'aktivitas_opsi', 'percobaan', 'jawaban_peserta', 'jawaban_aktivitas'];
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($tabel, $tabel));

$sisa = $bersihkan();
if ($sisa) {
    echo "Catatan: {$sisa} baris data uji lama dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();
$pdo->exec('SET SESSION group_concat_max_len = 4294967295');
$hashBank = (string) $satu('SELECT SHA2(GROUP_CONCAT(CONCAT_WS("|", s.id, s.teks, s.pembahasan, s.deleted_at, o.id, o.teks, o.is_benar) ORDER BY s.id, o.id SEPARATOR "#"), 256)
    FROM soal s JOIN opsi_jawaban o ON o.soal_id = s.id WHERE s.kelas_id IS NULL');
[$url, $server] = siapkanServer($argv, 8096);
echo "API: {$url}\n";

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
$unggah = function (KlienUji $k, string $file, string $tujuan, string $nama, string $mime) use (&$token): array {
    return $k->unggah('/berkas', $file, $nama, $mime, ['tujuan' => $tujuan], ['X-CSRF-Token' => $token[spl_object_id($k)] ?? '']);
};
$err = fn (array $r, string $f) => $r['json']['errors'][$f] ?? null;
$data = fn (array $r, string $k) => $r['json']['data'][$k] ?? [];
$pengajar = function (string $kode) use ($q, $pdo, $akun): int {
    $q('INSERT INTO pengajar (kode, nama, email, mata_pelajaran_id) VALUES (?, ?, ?, 1)', ["UJI-{$kode}", "UJI Pengajar {$kode}", strtolower($kode) . '@uji.invalid']);
    $id = (int) $pdo->lastInsertId();
    $q('UPDATE pengajar SET user_id = ? WHERE id = ?', [$akun('uji-ev-' . strtolower($kode), 'pengajar'), $id]);
    return $id;
};
$hari = fn (int $n) => (new DateTimeImmutable('today'))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
$tidakAda = 2_000_000_000;
/** Soal PG/BS contoh. */
$pg = fn (string $teks, int $kunci = 0, string $pembahasan = '') => ['tipe' => 'pg', 'teks' => $teks, 'opsi' => ["{$teks} A", "{$teks} B", "{$teks} C", "{$teks} D"],
    'kunci' => $kunci, 'pembahasan' => $pembahasan];
$bs = fn (string $teks, int $kunci = 0) => ['tipe' => 'bs', 'teks' => $teks, 'opsi' => ['Benar', 'Salah'], 'kunci' => $kunci, 'pembahasan' => ''];
$soalN = fn (int $n, string $awal = 'Soal uji nomor') => array_map(fn ($i) => $pg("{$awal} {$i}", $i % 4), range(1, $n));

try {
    $akun('uji-ev-admin', 'admin');
    $admin = $masuk('uji-ev-admin');
    $tamu = new KlienUji($url);

    $pg1 = $pengajar('E1');
    $pg2 = $pengajar('E2');
    $kelas = fn (int $pg, string $nama, string $mapel = 'Matematika') => (int) ($kirim($admin, 'POST', '/kelas', ['nama' => $nama, 'mapel' => $mapel, 'tingkat' => 'SMP Kelas 8',
        'pengajarId' => $pg, 'kapasitas' => 10, 'status' => 'Aktif'])['json']['data']['kelas']['id'] ?? 0);
    $k1 = $kelas($pg1, 'UJI Kelas Evaluasi 1');
    $k2 = $kelas($pg2, 'UJI Kelas Evaluasi 2');
    $pertemuan = fn (int $k, int $nomor, int $geser) => (int) ($kirim($admin, 'POST', "/kelas/{$k}/pertemuan", ['nomor' => $nomor, 'judul' => "UJI Topik {$nomor}",
        'tanggal' => $hari($geser), 'status' => 'Belum Dimulai', 'komponen' => []])['json']['data']['pertemuan']['id'] ?? 0);
    // Pertemuan 1–6 untuk cakupan TO; P1 sudah Selesai, P2 Berjalan, P3 Belum Dimulai
    $pt = [];
    foreach ([1 => -40, 2 => -1, 3 => 5, 4 => 12, 5 => 19, 6 => 26] as $nomor => $geser) {
        $pt[$nomor] = $pertemuan($k1, $nomor, $geser);
    }
    $ptK2 = $pertemuan($k2, 1, -1);
    $peserta = function (string $kode, ?int $kelasId) use ($kirim, $admin, $akun, $q): int {
        $r = $kirim($admin, 'POST', '/peserta', ['nama' => "UJI Siswa {$kode}", 'email' => "siswa-ev-{$kode}@uji.invalid", 'kelasId' => $kelasId,
            'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $id = (int) ($r['json']['data']['peserta']['id'] ?? 0);
        if (!$id) {
            throw new RuntimeException("Persiapan peserta {$kode} gagal: {$r['status']} " . json_encode($r['json'], JSON_UNESCAPED_UNICODE));
        }
        $q('UPDATE peserta SET user_id = ? WHERE id = ?', [$akun("uji-ev-ps-{$kode}", 'peserta'), $id]);
        return $id;
    };
    $psA = $peserta('a', $k1);
    $psB = $peserta('b', $k2);
    $t1 = $masuk('uji-ev-e1');
    $t2 = $masuk('uji-ev-e2');
    $pa = $masuk('uji-ev-ps-a');
    $pb = $masuk('uji-ev-ps-b');
    if (!$k1 || !$k2 || in_array(0, $pt, true) || !$ptK2) {
        throw new RuntimeException('Persiapan data uji gagal.');
    }
    $evaluasi = function (KlienUji $k, array $isi) use ($kirim): array {
        return $kirim($k, 'POST', '/evaluasi', $isi);
    };
    $idEv = fn (array $r) => (int) ($r['json']['data']['evaluasi']['id'] ?? 0);

    // =====================================================================
    $prBerjalan = $latBerjalan = $kuisBerjalan = 0;
    if ($jalan('E', 'Evaluasi: Pretest, Latihan Soal, Kuis')) {
        $dasar = ['jenis' => 'pretest', 'kelasId' => $k1, 'pertemuanId' => $pt[2], 'judul' => '  UJI   Pretest  P2 ', 'instruksi' => 'Kerjakan.', 'durasi' => '', 'status' => 'Draft'];
        $r = $evaluasi($t1, $dasar);
        $e = $data($r, 'evaluasi');
        $prBerjalan = (int) ($e['id'] ?? 0);
        cek('Pengampu membuat pretest Draft → 201, judul dirapikan, durasi kosong = 0', $r['status'] === 201 && ($e['judul'] ?? '') === 'UJI Pretest P2'
            && $e['durasi'] === 0 && $e['jenis'] === 'pretest' && $e['soal'] === [] && $e['status'] === 'Draft', $r['body']);
        cek('Pretest kedua di pertemuan yang sama ditolak', $err($evaluasi($t1, ['judul' => 'UJI Pretest lain'] + $dasar), 'pertemuanId') === 'Pertemuan ini sudah memiliki pretest.');
        $r = $evaluasi($t1, ['status' => 'Aktif', 'pertemuanId' => $pt[3], 'judul' => 'UJI Pretest P3'] + $dasar);
        cek('Pretest Aktif tanpa soal ditolak dengan pesan frontend', $err($r, 'status') === 'Belum ada soal. Simpan sebagai Draft, lalu tambahkan soal lewat Kelola Soal sebelum diterbitkan.');
        $r = $evaluasi($t1, ['jenis' => 'lain'] + $dasar);
        cek('Jenis tidak dikenal ditolak', $r['status'] === 422 && $err($r, 'jenis') !== null);
        $r = $evaluasi($t1, ['judul' => 'ab', 'pertemuanId' => $ptK2, 'durasi' => '181', 'status' => 'X', 'instruksi' => str_repeat('i', 501)] + $dasar);
        cek('Validasi gabungan: judul < 3, pertemuan kelas lain, durasi > 180, status, instruksi > 500', $r['status'] === 422
            && $err($r, 'judul') === 'Judul minimal 3 karakter.' && $err($r, 'pertemuanId') === 'Pertemuan tidak termasuk kelas yang dipilih.'
            && $err($r, 'durasi') === 'Durasi harus antara 0–180 menit.' && $err($r, 'status') === 'Pilih status.' && $err($r, 'instruksi') === 'Instruksi maksimal 500 karakter.', $r['body']);
        cek('Durasi bukan bilangan bulat ditolak', $err($evaluasi($t1, ['durasi' => '7.5', 'pertemuanId' => $pt[4]] + $dasar), 'durasi') === 'Durasi harus berupa bilangan bulat.');
        $r = $evaluasi($t1, ['soal' => $soalN(6), 'pertemuanId' => $pt[4]] + $dasar);
        cek('Pretest lebih dari 5 soal ditolak', $err($r, 'soal') === 'Pretest harus tepat 5 soal (sekarang 6). Hapus 1 soal.', $r['body']);
        cek('Pengajar lain tidak dapat membuat di kelas yang tidak diampu → 403', $evaluasi($t2, $dasar + ['x' => 1])['status'] === 403);
        cek('Peserta tidak dapat membuat evaluasi → 403; tamu → 401/403', $evaluasi($pa, $dasar)['status'] === 403 && in_array($tamu->kirim('POST', '/evaluasi', $dasar)['status'], [401, 403], true));

        // Latihan: target 5–50
        $lat = ['jenis' => 'latihan', 'kelasId' => $k1, 'pertemuanId' => $pt[2], 'judul' => 'UJI Latihan P2', 'instruksi' => '', 'durasi' => 0, 'status' => 'Draft'];
        $r = $evaluasi($t1, $lat);
        $latBerjalan = $idEv($r);
        cek('Latihan tanpa target → target bawaan 10', $r['status'] === 201 && ($data($r, 'evaluasi')['target'] ?? 0) === 10);
        cek('Target latihan di luar 5–50 ditolak', $err($evaluasi($t1, ['target' => 51] + $lat), 'target') === 'Jumlah soal harus antara 5–50 soal.'
            && $err($evaluasi($t1, ['target' => ''] + $lat), 'target') === 'Jumlah soal wajib diisi.');
        $r = $evaluasi($t1, ['target' => 5, 'status' => 'Aktif', 'soal' => $soalN(4), 'judul' => 'UJI Latihan kurang'] + $lat);
        cek('Latihan Aktif dengan soal kurang dari target ditolak', $err($r, 'status') === 'Belum siap diterbitkan: baru 4 dari 5 soal. Lengkapi lewat Kelola Soal atau simpan sebagai Draft.', $r['body']);

        // Kuis: durasi 5–180 wajib, jumlah soal 1–100, judul unik per kelas
        $kuis = ['jenis' => 'kuis', 'kelasId' => $k1, 'pertemuanId' => $pt[2], 'judul' => 'UJI Kuis P2', 'deskripsi' => 'Kuis uji', 'jumlahSoal' => 3, 'durasi' => 10, 'status' => 'Draft'];
        $r = $evaluasi($t1, $kuis);
        $kuisBerjalan = $idEv($r);
        $e = $data($r, 'evaluasi');
        cek('Kuis Draft dibuat (deskripsi, jumlahSoal, durasi)', $r['status'] === 201 && $e['jenis'] === 'kuis' && $e['jumlahSoal'] === 3 && $e['durasi'] === 10 && $e['deskripsi'] === 'Kuis uji', $r['body']);
        cek('Judul kuis sama di kelas yang sama ditolak (tanpa beda huruf besar/kecil)', $err($evaluasi($t1, ['judul' => 'uji kuis p2'] + $kuis), 'judul') === 'Judul kuis sudah digunakan di kelas ini.');
        $r = $evaluasi($t1, ['judul' => '', 'durasi' => 4, 'jumlahSoal' => 101, 'status' => 'Selesai', 'deskripsi' => str_repeat('d', 501)] + $kuis);
        cek('Validasi kuis: judul wajib, durasi 5–180, jumlah soal 1–100, status, deskripsi', $err($r, 'judul') === 'Judul kuis wajib diisi.'
            && $err($r, 'durasi') === 'Durasi harus antara 5–180 menit.' && $err($r, 'jumlahSoal') === 'Jumlah soal harus antara 1–100 soal.'
            && $err($r, 'status') === 'Pilih status kuis.' && $err($r, 'deskripsi') === 'Deskripsi maksimal 500 karakter.', $r['body']);
        $r = $evaluasi($t1, ['judul' => 'UJI Kuis Aktif kosong', 'status' => 'Aktif'] + $kuis);
        cek('Kuis Aktif tanpa soal ditolak', $err($r, 'status') === 'Kuis belum memiliki soal. Simpan sebagai Draft, lalu buat soalnya lewat Kelola Soal.');

        // Daftar & detail per role
        $r = $kirim($t1, 'GET', "/evaluasi?kelasId={$k1}&jenis=kuis");
        cek('Daftar pengampu tersaring jenis & kelas', $r['status'] === 200 && array_column($data($r, 'evaluasi'), 'id') === [$kuisBerjalan]);
        cek('Daftar pengajar lain tidak memuat evaluasi kelas lain; filter kelas lain → 403', $data($kirim($t2, 'GET', '/evaluasi'), 'evaluasi') === []
            && $kirim($t2, 'GET', "/evaluasi?kelasId={$k1}")['status'] === 403);
        cek('Detail: pengajar lain → 403, admin id tidak ada → 404, filter tidak valid → 422', $kirim($t2, 'GET', "/evaluasi/{$prBerjalan}")['status'] === 403
            && $kirim($admin, 'GET', "/evaluasi/{$tidakAda}")['status'] === 404 && $kirim($admin, 'GET', '/evaluasi?jenis=xyz')['status'] === 422);

        // Ubah: form info tanpa soal tidak menghapus soal; jenis tidak berubah
        $r = $kirim($t1, 'PUT', "/evaluasi/{$prBerjalan}", ['jenis' => 'latihan', 'soal' => $soalN(5)] + $dasar);
        cek('Ubah pretest dengan 5 soal → tersimpan; jenis tetap pretest', $r['status'] === 200 && count($data($r, 'evaluasi')['soal'] ?? []) === 5
            && $data($r, 'evaluasi')['jenis'] === 'pretest', $r['body']);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$prBerjalan}", ['status' => 'Aktif', 'judul' => 'UJI Pretest P2'] + $dasar);
        cek('Ubah tanpa "soal" → soal tersimpan tetap, kini boleh Aktif', $r['status'] === 200 && count($data($r, 'evaluasi')['soal'] ?? []) === 5
            && $data($r, 'evaluasi')['status'] === 'Aktif', $r['body']);
        cek('Komponen pretest pertemuan otomatis ditandai siap saat disimpan Aktif',
            str_contains((string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$pt[2]]), 'pretest'));
        cek('Ubah oleh pengajar lain → 403; hapus id tidak ada (admin) → 404', $kirim($t2, 'PUT', "/evaluasi/{$prBerjalan}", $dasar)['status'] === 403
            && $kirim($admin, 'DELETE', "/evaluasi/{$tidakAda}")['status'] === 404);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$kuisBerjalan}", ['jumlahSoal' => 3, 'soal' => [$pg('Kuis soal satu'), $pg('Kuis soal dua', 1), $bs('Kuis benar salah', 1)]] + $kuis);
        cek('Kuis: 3 soal (PG + B/S) tersimpan', $r['status'] === 200 && count($data($r, 'evaluasi')['soal'] ?? []) === 3);
        cek('Jumlah soal kuis tidak boleh lebih kecil dari soal yang ada', $err($kirim($t1, 'PUT', "/evaluasi/{$kuisBerjalan}", ['jumlahSoal' => 2] + $kuis), 'jumlahSoal')
            === 'Kuis ini sudah berisi 3 soal. Jumlah soal tidak boleh kurang dari itu (hapus soal terlebih dahulu lewat Kelola Soal).');
        $r = $kirim($t1, 'PUT', "/evaluasi/{$kuisBerjalan}", ['status' => 'Aktif'] + $kuis);
        cek('Kuis Aktif dengan soal lengkap → 200; komponen kuis TIDAK ditandai otomatis (sama dengan frontend)', $r['status'] === 200
            && !str_contains((string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$pt[2]]), 'kuis'));
    }

    // =====================================================================
    if ($jalan('Q', 'Kelola Soal & versi soal')) {
        $lat = ['jenis' => 'latihan', 'kelasId' => $k1, 'pertemuanId' => $pt[4], 'judul' => 'UJI Latihan Kelola', 'durasi' => 0, 'status' => 'Draft', 'target' => 5];
        $idL = $idEv($evaluasi($t1, $lat));
        $r = $kirim($t1, 'GET', "/evaluasi/{$idL}/soal");
        cek('GET kelola soal: daftar kosong + aturan (target/min/maks/terbit)', $r['status'] === 200 && $data($r, 'soal') === []
            && ($data($r, 'aturan')['maks'] ?? 0) === 100 && $data($r, 'aturan')['minTerbit'] === 5 && $data($r, 'aturan')['terbit'] === false, $r['body']);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => [['tipe' => 'pg', 'teks' => 'Soal', 'opsi' => ['A', 'a', 'C'], 'kunci' => null]]]);
        cek('Soal tidak valid ditolak dengan nomor soal (pesan frontend)', $err($r, 'soal') === 'Soal 1: pertanyaan minimal 5 karakter.', $r['body']);
        $kasus = [
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A', 'a', 'C'], 'kunci' => 0], 'Soal 1: pilihan jawaban tidak boleh kembar.'],
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A', 'B'], 'kunci' => ''], 'Soal 1: pilih jawaban yang benar.'],
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A'], 'kunci' => 0], 'Soal 1: pilihan jawaban harus 2–4.'],
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A', ''], 'kunci' => 0], 'Soal 1: semua pilihan jawaban wajib diisi.'],
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A', 'B'], 'kunci' => 2], 'Soal 1: pilih jawaban yang benar.'],
            [['tipe' => 'jodoh', 'teks' => 'Pasangkan berikut', 'pasangan' => [['kiri' => 'a', 'kanan' => 'b'], ['kiri' => 'c', 'kanan' => 'd']]], 'Soal 1: soal menjodohkan hanya tersedia untuk Aktivitas Interaktif.'],
            [['tipe' => 'esai', 'teks' => 'Pertanyaan valid'], 'Soal 1: pilih tipe soal.'],
            [['tipe' => 'pg', 'teks' => str_repeat('x', 1001), 'opsi' => ['A', 'B'], 'kunci' => 0], 'Soal 1: pertanyaan maksimal 1000 karakter.'],
            [['tipe' => 'pg', 'teks' => 'Pertanyaan valid', 'opsi' => ['A', str_repeat('b', 301)], 'kunci' => 0], 'Soal 1: setiap pilihan jawaban maksimal 300 karakter.'],
            [['tipe' => 'bs', 'teks' => 'Pertanyaan valid', 'kunci' => 0, 'pembahasan' => str_repeat('p', 1001)], 'Soal 1: pembahasan maksimal 1000 karakter.'],
        ];
        $semua = true;
        foreach ($kasus as [$s, $pesan]) {
            $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => [$s]]);
            if ($err($r, 'soal') !== $pesan) {
                $semua = false;
                echo '    ' . json_encode($s, JSON_UNESCAPED_UNICODE) . ' → ' . ($err($r, 'soal') ?? $r['status']) . "\n";
            }
        }
        cek('Validasi soal per kasus (kembar, kunci kosong, jumlah pilihan, jodoh, tipe, panjang)', $semua);
        cek('Lebih dari 100 soal ditolak', $err($kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => $soalN(101)]), 'soal') === 'Maksimal 100 soal.');
        cek('Body tanpa daftar soal → 422', $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => 'x'])['status'] === 422);

        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => [$pg('Berapakah 1 + 1?', 1, 'Satu tambah satu dua.'), $bs('Bumi itu bulat.', 0), $pg('Ibu kota Indonesia?', 2)]]);
        $soal = $data($r, 'soal');
        cek('Simpan 3 soal → dikembalikan dengan id, kunci, pembahasan; B/S memakai opsi Benar/Salah', $r['status'] === 200 && count($soal) === 3
            && $soal[0]['pembahasan'] === 'Satu tambah satu dua.' && $soal[1]['opsi'] === ['Benar', 'Salah'] && $soal[2]['kunci'] === 2, $r['body']);
        $ids = array_column($soal, 'id');
        $soal[0]['teks'] = 'Berapakah 1 + 1 (diubah)?';
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => [$soal[2], $soal[0], $soal[1]]]);
        $soal2 = $data($r, 'soal');
        cek('Urutan berubah & soal belum dijawab diubah DI TEMPAT (id sama)', array_column($soal2, 'id') === [$ids[2], $ids[0], $ids[1]]
            && $soal2[1]['teks'] === 'Berapakah 1 + 1 (diubah)?', $r['body']);
        // Jawaban peserta (disimulasikan langsung di DB) → soal menjadi tidak boleh diubah: versi baru
        $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai) VALUES (?, ?, ?, 1, 'Sedang dikerjakan', NOW())", [$idL, $psA, $k1]);
        $pc = (int) $pdo->lastInsertId();
        $q('INSERT INTO jawaban_peserta (percobaan_id, soal_id, urutan) VALUES (?, ?, 1)', [$pc, $ids[0]]);
        $soal2[1]['opsi'][3] = 'Pilihan D diubah';
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => $soal2]);
        $soal3 = $data($r, 'soal');
        $baru = $soal3[1]['id'] ?? 0;
        cek('Soal yang sudah dijawab → versi baru (id baru, induk_id = soal lama); soal lama tetap utuh', $r['status'] === 200 && $baru !== $ids[0]
            && (int) $satu('SELECT induk_id FROM soal WHERE id = ?', [$baru]) === $ids[0]
            && $satu('SELECT teks FROM opsi_jawaban WHERE soal_id = ? AND urutan = 4', [$ids[0]]) !== 'Pilihan D diubah', $r['body']);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => [$soal3[0]]]);
        cek('Soal dihapus dari daftar: yang belum dijawab dihapus permanen, yang sudah dijawab (versi lama) dihapus lunak',
            $r['status'] === 200 && $satu('SELECT COUNT(*) FROM soal WHERE id = ?', [$ids[1]]) == 0
            && $satu('SELECT deleted_at IS NOT NULL FROM soal WHERE id = ?', [$ids[0]]) == 1);
        $q('DELETE FROM jawaban_peserta WHERE percobaan_id = ?', [$pc]);
        $q('DELETE FROM percobaan WHERE id = ?', [$pc]);
        $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => $soalN(5)]);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}", ['status' => 'Aktif'] + $lat);
        cek('Latihan target 5 dengan 5 soal → boleh Aktif; komponen latihan ditandai siap', $r['status'] === 200
            && str_contains((string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$pt[4]]), 'latihan'));
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idL}/soal", ['soal' => $soalN(4)]);
        cek('Item terbit: soal tidak boleh kurang dari target (pesan frontend)', $err($r, 'soal')
            === 'Latihan Soal berstatus Aktif harus memiliki minimal 5 soal. Ubah status ke Draft terlebih dahulu bila ingin mengurangi soal.', $r['body']);
        cek('Kelola soal: pengajar lain → 403, peserta → 403', $kirim($t2, 'GET', "/evaluasi/{$idL}/soal")['status'] === 403
            && $kirim($pa, 'GET', "/evaluasi/{$idL}/soal")['status'] === 403);
        if ($kuisBerjalan) {
            $r = $kirim($t1, 'PUT', "/evaluasi/{$kuisBerjalan}/soal", ['soal' => $soalN(4)]);
            cek('Kuis: soal tidak boleh melebihi Jumlah Soal yang direncanakan', $err($r, 'soal') === 'Maksimal 3 soal.');
        }
        if ($prBerjalan) {
            $r = $kirim($t1, 'PUT', "/evaluasi/{$prBerjalan}/soal", ['soal' => $soalN(4)]);
            cek('Pretest Aktif harus tepat 5 soal', $err($r, 'soal') === 'Pretest berstatus Aktif harus tepat 5 soal. Ubah status ke Draft terlebih dahulu bila ingin mengganti soal.');
        }
    }

    // =====================================================================
    $toPTS = 0;
    if ($jalan('T', 'Try Out PTS/PAS')) {
        $dasar = ['jenis' => 'PTS', 'kelasId' => $k1, 'judul' => 'UJI TO PTS', 'tanggal' => $hari(30), 'waktu' => '08:00', 'durasi' => 90, 'jumlahSoal' => 30, 'status' => 'Draft'];
        $r = $kirim($t1, 'POST', '/tryout', $dasar);
        cek('Pengajar tidak dapat membuat TO (jadwal dikelola Admin) → 403', $r['status'] === 403);
        $r = $kirim($admin, 'POST', '/tryout', $dasar);
        $to = $data($r, 'tryout');
        $toPTS = (int) ($to['id'] ?? 0);
        $bank = $q("SELECT s.id FROM evaluasi_soal es JOIN soal s ON s.id = es.soal_id WHERE es.evaluasi_id = ? ORDER BY es.urutan", [$toPTS])->fetchAll(PDO::FETCH_COLUMN);
        $tipe = $q("SELECT s.tipe FROM evaluasi_soal es JOIN soal s ON s.id = es.soal_id WHERE es.evaluasi_id = ? ORDER BY es.urutan", [$toPTS])->fetchAll(PDO::FETCH_COLUMN);
        cek('Admin membuat TO PTS → 201; soal bawaan dari bank Pertemuan 1–6 (30 soal, PG dulu lalu B/S, soal bank tidak disalin)', $r['status'] === 201
            && $to['jenis'] === 'PTS' && $to['jumlahSoal'] === 30 && count($to['soal'] ?? []) === 30 && $to['tersusun'] === false && $to['cakupan'] === ['dari' => 1, 'sampai' => 6]
            && (int) $satu('SELECT COUNT(*) FROM soal WHERE id IN (' . implode(',', array_map('intval', $bank) ?: [0]) . ') AND kelas_id IS NULL AND mata_pelajaran_id = 1') === 30
            && $tipe[0] === 'pg' && !str_contains(implode(',', $tipe), 'bs,pg'), $r['status'] === 201 ? implode(',', $tipe) : $r['body']);
        cek('Urutan bawaan bergiliran antar-pertemuan (soal ke-1 & ke-2 dari bank P1 & P2)', $satu('SELECT ref_bank FROM soal WHERE id = ?', [$bank[0]]) === 'Matematika|1|pg|0'
            && $satu('SELECT ref_bank FROM soal WHERE id = ?', [$bank[1]]) === 'Matematika|2|pg|0');
        cek('TO kedua jenis sama di kelas yang sama ditolak', $err($kirim($admin, 'POST', '/tryout', $dasar), 'kelasId') === 'Kelas UJI Kelas Evaluasi 1 sudah memiliki TO PTS ("UJI TO PTS").');
        $r = $kirim($admin, 'POST', '/tryout', ['tanggal' => $hari(20), 'waktu' => '25:00', 'durasi' => 20, 'jumlahSoal' => 9, 'status' => 'Aktif', 'judul' => 'TO'] + $dasar);
        cek('Validasi TO: tanggal sebelum pertemuan cakupan terakhir, waktu, durasi 30–240, jumlah soal 10–100, status, judul', $r['status'] === 422
            && $err($r, 'tanggal') === 'TO PTS tidak boleh sebelum Pertemuan 6 (' . (new DateTimeImmutable($hari(26)))->format('j') . ' ' . ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'][(int) (new DateTimeImmutable($hari(26)))->format('n') - 1] . ' ' . (new DateTimeImmutable($hari(26)))->format('Y') . ').'
            && $err($r, 'waktu') === 'Waktu mulai tidak valid (format JJ:MM).' && $err($r, 'durasi') === 'Durasi harus antara 30–240 menit.'
            && $err($r, 'jumlahSoal') === 'Jumlah soal harus antara 10–100 soal.' && $err($r, 'status') === 'Pilih status TO.' && $err($r, 'judul') === 'Judul TO minimal 3 karakter.', $r['body']);
        cek('Jenis TO tidak dikenal ditolak', $err($kirim($admin, 'POST', '/tryout', ['jenis' => 'UTS'] + $dasar), 'jenis') === 'Jenis TO tidak dikenal.');
        $r = $kirim($admin, 'PUT', "/tryout/{$toPTS}", ['jenis' => 'PAS', 'jumlahSoal' => 12, 'status' => 'Terjadwal', 'waktu' => '10:30'] + $dasar);
        cek('Ubah TO (belum disusun): jenis tetap PTS, soal bank mengikuti jumlah soal baru (12)', $r['status'] === 200 && $data($r, 'tryout')['jenis'] === 'PTS'
            && count($data($r, 'tryout')['soal'] ?? []) === 12 && $data($r, 'tryout')['waktu'] === '10:30', $r['body']);
        // Pengajar: melihat TO kelasnya, mengelola soal TO (seperti getItemKelolaSoal), tetapi tidak mengubah jadwal
        cek('Pengajar pengampu melihat TO (daftar & detail); pengajar lain → 403', count($data($kirim($t1, 'GET', "/tryout?jenis=PTS"), 'tryout')) === 1
            && $kirim($t1, 'GET', "/tryout/{$toPTS}")['status'] === 200 && $kirim($t2, 'GET', "/tryout/{$toPTS}")['status'] === 403);
        cek('Pengajar tidak dapat mengubah/menghapus jadwal TO → 403', $kirim($t1, 'PUT', "/tryout/{$toPTS}", $dasar)['status'] === 403
            && $kirim($t1, 'DELETE', "/tryout/{$toPTS}")['status'] === 403 && $kirim($t1, 'PUT', "/evaluasi/{$toPTS}", $dasar)['status'] === 403);
        $r = $kirim($t1, 'GET', "/evaluasi/{$toPTS}/soal");
        $soalTO = $data($r, 'soal');
        $soalTO[0]['teks'] .= ' (disunting)';
        $r = $kirim($t1, 'PUT', "/evaluasi/{$toPTS}/soal", ['soal' => $soalTO]);
        $baru = $data($r, 'soal')[0] ?? [];
        cek('Pengampu menyunting soal TO dari bank → soal bank TIDAK diubah; dibuat soal kelas versi baru (induk = soal bank, ref tetap)', $r['status'] === 200
            && $baru['id'] !== $soalTO[0]['id'] && (int) $satu('SELECT induk_id FROM soal WHERE id = ?', [$baru['id']]) === $soalTO[0]['id']
            && (int) $satu('SELECT kelas_id FROM soal WHERE id = ?', [$baru['id']]) === $k1 && ($baru['ref'] ?? '') === $soalTO[0]['ref'], $r['body']);
        cek('TO yang sudah disusun ditandai tersusun; jumlah soal = banyaknya soal', ($data($kirim($admin, 'GET', "/tryout/{$toPTS}"), 'tryout')['tersusun'] ?? null) === true);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$toPTS}/soal", ['soal' => array_slice($soalTO, 0, 9)]);
        cek('TO Terjadwal: soal tidak boleh kurang dari 10', $err($r, 'soal') === 'TO PTS berstatus Terjadwal harus memiliki minimal 10 soal. Ubah status ke Draft terlebih dahulu bila ingin mengurangi soal.', $r['body']);
        $r = $kirim($admin, 'POST', '/tryout', ['jenis' => 'PAS', 'judul' => 'UJI TO PAS', 'kelasId' => $k2, 'jumlahSoal' => 100] + $dasar);
        cek('TO PAS kelas tanpa pertemuan 7–12: soal bank tersedia lebih sedikit dari rencana tetap dipasang (60)', $r['status'] === 201
            && count($data($r, 'tryout')['soal'] ?? []) === 60, (string) count($data($r, 'tryout')['soal'] ?? []));
        $toPAS = (int) ($data($r, 'tryout')['id'] ?? 0);
        $r = $kirim($admin, 'DELETE', "/tryout/{$toPAS}");
        cek('Hapus TO → dihapus lunak, subtipe dilepas; kelas dapat membuat TO PAS lagi', $r['status'] === 200
            && $satu('SELECT deleted_at IS NOT NULL FROM evaluasi WHERE id = ?', [$toPAS]) == 1
            && $kirim($admin, 'POST', '/tryout', ['jenis' => 'PAS', 'judul' => 'UJI TO PAS 2', 'kelasId' => $k2] + $dasar)['status'] === 201);
        cek('Soal bank tidak berubah sama sekali', (string) $satu('SELECT SHA2(GROUP_CONCAT(CONCAT_WS("|", s.id, s.teks, s.pembahasan, s.deleted_at, o.id, o.teks, o.is_benar) ORDER BY s.id, o.id SEPARATOR "#"), 256)
            FROM soal s JOIN opsi_jawaban o ON o.soal_id = s.id WHERE s.kelas_id IS NULL') === $hashBank);
    }

    // =====================================================================
    /** Konten sah per tipe (bentuk frontend). Dipakai juga bagian P. */
    $kontenSah = [
        'matching' => ['pasangan' => [['kiri' => 'Kucing', 'kanan' => 'Mamalia'], ['kiri' => 'Elang', 'kanan' => 'Burung'], ['kiri' => 'Hiu', 'kanan' => 'Ikan']]],
        'drag_drop' => ['kategori' => ['Genap', 'Ganjil'], 'item' => [['teks' => 'Dua', 'kategori' => 0], ['teks' => 'Tiga', 'kategori' => 1],
            ['teks' => 'Empat', 'kategori' => 0], ['teks' => 'Lima', 'kategori' => 1]]],
        'ordering' => ['urutan' => ['Bangun tidur', 'Mandi pagi', 'Sarapan', 'Berangkat sekolah']],
        'true_false' => ['pernyataan' => [['teks' => 'Air mendidih pada 100 derajat Celsius.', 'benar' => true, 'penjelasan' => 'Pada tekanan 1 atm.'],
            ['teks' => 'Matahari adalah planet.', 'benar' => false, 'penjelasan' => 'Matahari adalah bintang.'], ['teks' => 'Bumi berotasi.', 'benar' => true, 'penjelasan' => '']]],
        'image_selection' => ['pertanyaan' => 'Pilih hewan berkaki empat', 'pilihan' => [['gambar' => '🐄', 'gambarId' => null, 'label' => 'Sapi', 'benar' => true],
            ['gambar' => '🐔', 'gambarId' => null, 'label' => 'Ayam', 'benar' => false], ['gambar' => '🐕', 'gambarId' => null, 'label' => 'Anjing', 'benar' => true]]],
        'sentence_builder' => ['kalimat' => [['teks' => 'Saya pergi ke sekolah.', 'pengecoh' => ['pasar']], ['teks' => 'Ibu memasak nasi goreng.', 'pengecoh' => []]]],
        'find_error' => ['butir' => [['bagian' => ['Ibu kota', 'Indonesia adalah', 'Bandung.'], 'salah' => 2, 'koreksi' => 'Jakarta.',
            'pilihanKoreksi' => ['Surabaya.', 'Medan.'], 'penjelasan' => 'Ibu kota Indonesia adalah Jakarta.']]],
        'challenge' => ['durasiDetik' => 60],
    ];
    $soalChallenge = [$pg('Hasil dari 2 x 3 adalah', 1), $pg('Hasil dari 10 - 4 adalah', 2), $pg('Hasil dari 9 : 3 adalah', 3)];
    $akt = [];
    $tanpaUrl = function (array $k): array {
        if (isset($k['pilihan'])) {
            $k['pilihan'] = array_map(fn ($p) => array_diff_key($p, ['gambarUrl' => 1]), $k['pilihan']);
        }
        return $k;
    };
    if ($jalan('A', 'Aktivitas Interaktif (8 tipe)')) {
        $dasarA = fn (string $tipe, int $pertemuanId, string $status = 'Aktif') => ['jenis' => 'aktivitas', 'kelasId' => $k1, 'pertemuanId' => $pertemuanId,
            'judul' => "UJI Aktivitas {$tipe}", 'instruksi' => 'Kerjakan aktivitas.', 'status' => $status, 'tipe' => $tipe, 'konten' => $kontenSah[$tipe]]
            + ($tipe === 'challenge' ? ['soal' => $soalChallenge] : []);
        $semua = true;
        foreach (array_keys($kontenSah) as $n => $tipe) {
            $r = $evaluasi($t1, $dasarA($tipe, $n < 5 ? $pt[2] : $pt[3]));
            $e = $data($r, 'evaluasi');
            $akt[$tipe] = (int) ($e['id'] ?? 0);
            $butir = $tipe === 'challenge' ? 3 : match ($tipe) { 'matching', 'true_false', 'image_selection' => 3, 'drag_drop', 'ordering' => 4, 'sentence_builder' => 2, default => 1 };
            $ok = $r['status'] === 201 && $e['tipe'] === $tipe && $tanpaUrl($e['konten'] ?? []) == $kontenSah[$tipe] && ($e['jumlahButir'] ?? -1) === $butir
                && $e['durasi'] === 0 && $e['urutan'] === ($n < 5 ? $n + 1 : $n - 4) && ($tipe !== 'challenge' || count($e['soal'] ?? []) === 3);
            if (!$ok) {
                $semua = false;
                echo "    {$tipe}: {$r['status']} " . substr($r['body'], 0, 600) . "\n";
            }
        }
        cek('Membuat aktivitas 8 tipe (Aktif): konten tersimpan & dibaca kembali utuh, jumlah butir, urutan per pertemuan 1..n', $semua);
        cek('Komponen aktivitas pertemuan otomatis ditandai siap', str_contains((string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$pt[2]]), 'aktivitas')
            && str_contains((string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$pt[3]]), 'aktivitas'));
        cek('Struktur tabel: drag_drop → 2 kategori + 4 kartu; find_error → 3 bagian (1 kunci) + 2 pengecoh; challenge → 3 soal di evaluasi_soal',
            (int) $satu('SELECT COUNT(*) FROM aktivitas_kategori WHERE evaluasi_id = ?', [$akt['drag_drop']]) === 2
            && (int) $satu('SELECT COUNT(*) FROM aktivitas_item WHERE evaluasi_id = ? AND kategori_id IS NOT NULL', [$akt['drag_drop']]) === 4
            && (int) $satu("SELECT COUNT(*) FROM aktivitas_opsi o JOIN aktivitas_item i ON i.id = o.item_id WHERE i.evaluasi_id = ? AND o.jenis = 'bagian'", [$akt['find_error']]) === 3
            && (int) $satu("SELECT SUM(o.is_kunci) FROM aktivitas_opsi o JOIN aktivitas_item i ON i.id = o.item_id WHERE i.evaluasi_id = ?", [$akt['find_error']]) === 1
            && (int) $satu("SELECT COUNT(*) FROM aktivitas_opsi o JOIN aktivitas_item i ON i.id = o.item_id WHERE i.evaluasi_id = ? AND o.jenis = 'koreksi_pengecoh'", [$akt['find_error']]) === 2
            && (int) $satu('SELECT COUNT(*) FROM evaluasi_soal WHERE evaluasi_id = ?', [$akt['challenge']]) === 3);
        $r = $evaluasi($t1, ['judul' => 'UJI Aktivitas keenam'] + $dasarA('ordering', $pt[2]));
        cek('Aktivitas ke-6 dalam satu pertemuan ditolak', $err($r, 'pertemuanId') === 'Pertemuan ini sudah memiliki 5 aktivitas (maksimal).', $r['body']);

        // Validasi konten per tipe (pesan frontend)
        $kasus = [
            ['matching', ['pasangan' => array_slice($kontenSah['matching']['pasangan'], 0, 2)], 'Isi 3–8 pasangan.'],
            ['matching', ['pasangan' => [['kiri' => 'a', 'kanan' => 'X'], ['kiri' => 'b', 'kanan' => 'x'], ['kiri' => 'c', 'kanan' => 'y']]], 'Isian sisi kanan tidak boleh kembar.'],
            ['matching', ['pasangan' => [['kiri' => 'a', 'kanan' => ''], ['kiri' => 'b', 'kanan' => 'x'], ['kiri' => 'c', 'kanan' => 'y']]], 'Pasangan 1: sisi kiri dan kanan wajib diisi.'],
            ['drag_drop', ['kategori' => ['A', 'B'], 'item' => [['teks' => '1', 'kategori' => 0], ['teks' => '2', 'kategori' => 0], ['teks' => '3', 'kategori' => 0], ['teks' => '4', 'kategori' => 0]]], 'Kelompok "B" belum memiliki kartu.'],
            ['drag_drop', ['kategori' => ['A', 'B'], 'item' => [['teks' => '1', 'kategori' => 5], ['teks' => '2', 'kategori' => 1], ['teks' => '3', 'kategori' => 0], ['teks' => '4', 'kategori' => 0]]], 'Kartu 1: pilih kelompok yang benar.'],
            ['drag_drop', ['kategori' => ['A'], 'item' => []], 'Isi 2–4 kelompok.'],
            ['ordering', ['urutan' => ['Satu', 'satu', 'Dua']], 'Langkah tidak boleh kembar.'],
            ['ordering', ['urutan' => ['Satu', '', 'Dua']], 'Langkah 2 wajib diisi.'],
            ['true_false', ['pernyataan' => [['teks' => 'Ok', 'benar' => true], ['teks' => 'Pernyataan dua', 'benar' => false], ['teks' => 'Pernyataan tiga', 'benar' => true]]], 'Pernyataan 1: minimal 5 karakter.'],
            ['image_selection', ['pertanyaan' => 'Pilih yang benar', 'pilihan' => [['gambar' => 'A', 'label' => 'a', 'benar' => true], ['gambar' => 'B', 'label' => 'b', 'benar' => true], ['gambar' => 'C', 'label' => 'c', 'benar' => true]]], 'Harus ada minimal 1 kartu yang salah.'],
            ['image_selection', ['pertanyaan' => 'Pilih yang benar', 'pilihan' => [['gambar' => '', 'label' => 'a', 'benar' => true], ['gambar' => 'B', 'label' => 'b'], ['gambar' => 'C', 'label' => 'c']]], 'Kartu 1: gambar (emoji atau unggahan) dan keterangan wajib diisi.'],
            ['image_selection', ['pertanyaan' => 'Pil', 'pilihan' => []], 'Pertanyaan wajib diisi (minimal 5 karakter).'],
            ['sentence_builder', ['kalimat' => [['teks' => 'Dua kata', 'pengecoh' => []]]], 'Kalimat 1: harus terdiri dari 3–12 kata.'],
            ['sentence_builder', ['kalimat' => [['teks' => 'Saya suka membaca', 'pengecoh' => ['SAYA']]]], 'Kalimat 1: kata pengecoh tidak boleh sama dengan kata di kalimat.'],
            ['sentence_builder', ['kalimat' => [['teks' => str_repeat('panjang ', 3) . str_repeat('x', 260), 'pengecoh' => []]]], 'Kalimat 1: kalimat dan kata pengecoh maksimal 255 karakter.'],
            ['find_error', ['butir' => [['bagian' => ['A b', 'C d'], 'salah' => 1, 'koreksi' => 'c D']]], 'Pernyataan 1: koreksi harus berbeda dari bagian yang salah.'],
            ['find_error', ['butir' => [['bagian' => ['A b', 'C d'], 'salah' => 2, 'koreksi' => 'x']]], 'Pernyataan 1: pilih bagian yang salah.'],
            ['find_error', ['butir' => [['bagian' => ['A b', 'C d'], 'salah' => 0, 'koreksi' => 'x', 'pilihanKoreksi' => ['X']]]], 'Pernyataan 1: pilihan pengecoh tidak boleh sama dengan koreksi.'],
            ['challenge', ['durasiDetik' => 20], 'Waktu tantangan harus antara 30–300 detik.'],
        ];
        $semua = true;
        foreach ($kasus as [$tipe, $konten, $pesan]) {
            $r = $evaluasi($t1, ['konten' => $konten, 'pertemuanId' => $pt[4]] + $dasarA($tipe, $pt[4]));
            if ($err($r, 'konten') !== $pesan) {
                $semua = false;
                echo "    {$tipe} → " . ($err($r, 'konten') ?? $r['status'] . ' ' . substr($r['body'], 0, 300)) . "\n";
            }
        }
        cek('Validasi konten per tipe dengan pesan frontend (' . count($kasus) . ' kasus)', $semua);
        $r = $evaluasi($t1, ['soal' => array_slice($soalChallenge, 0, 2), 'pertemuanId' => $pt[4]] + $dasarA('challenge', $pt[4]));
        cek('Mini Challenge kurang dari 3 soal ditolak', $err($r, 'konten') === 'Isi 3–10 soal tantangan.', $r['body']);
        $r = $evaluasi($t1, ['tipe' => 'teka_teki', 'pertemuanId' => $pt[4]] + $dasarA('ordering', $pt[4]));
        cek('Tipe aktivitas tidak dikenal ditolak', $err($r, 'tipe') === 'Pilih tipe aktivitas.');
        cek('Pengajar lain tidak dapat mengubah aktivitas → 403', $kirim($t2, 'PUT', "/evaluasi/{$akt['matching']}", $dasarA('matching', $pt[2]))['status'] === 403);

        // Ubah konten: sama → baris butir tidak ditulis ulang; tanpa "konten" → konten tetap
        $idMatch = $akt['matching'];
        $itemAwal = $q('SELECT id FROM aktivitas_item WHERE evaluasi_id = ? AND deleted_at IS NULL ORDER BY urutan', [$idMatch])->fetchAll(PDO::FETCH_COLUMN);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idMatch}", ['judul' => 'UJI Aktivitas matching (ubah judul)'] + $dasarA('matching', $pt[2]));
        $itemSama = $q('SELECT id FROM aktivitas_item WHERE evaluasi_id = ? AND deleted_at IS NULL ORDER BY urutan', [$idMatch])->fetchAll(PDO::FETCH_COLUMN);
        cek('Ubah judul dengan konten sama → butir tidak ditulis ulang (id tetap)', $r['status'] === 200 && $itemAwal === $itemSama && count($itemAwal) === 3, $r['body']);
        $tanpa = $dasarA('matching', $pt[2]);
        unset($tanpa['konten'], $tanpa['tipe']);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idMatch}", $tanpa);
        cek('Ubah tanpa "tipe"/"konten" → tipe & konten tersimpan tetap', $r['status'] === 200 && $data($r, 'evaluasi')['tipe'] === 'matching'
            && $data($r, 'evaluasi')['konten'] == $kontenSah['matching'], $r['body']);
        // Butir yang sudah dijawab peserta (disimulasikan) → dihapus lunak saat konten diganti, riwayat tetap utuh
        $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai, selesai) VALUES (?, ?, ?, 1, 'Selesai', NOW(), NOW())", [$idMatch, $psA, $k1]);
        $pcA = (int) $pdo->lastInsertId();
        $q('INSERT INTO jawaban_aktivitas (percobaan_id, item_id, jawaban_item_id, is_benar) VALUES (?, ?, ?, 1)', [$pcA, $itemAwal[0], $itemAwal[0]]);
        $kontenBaru = ['pasangan' => [['kiri' => 'Kucing', 'kanan' => 'Mamalia'], ['kiri' => 'Katak', 'kanan' => 'Amfibi'], ['kiri' => 'Ular', 'kanan' => 'Reptil'], ['kiri' => 'Hiu', 'kanan' => 'Ikan']]];
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idMatch}", ['konten' => $kontenBaru] + $dasarA('matching', $pt[2]));
        $aktifBaru = $q('SELECT id FROM aktivitas_item WHERE evaluasi_id = ? AND deleted_at IS NULL ORDER BY urutan', [$idMatch])->fetchAll(PDO::FETCH_COLUMN);
        cek('Konten diganti: butir yang sudah dijawab dihapus LUNAK (jawaban tetap merujuk), butir lain dihapus permanen, butir baru 4',
            $r['status'] === 200 && count($aktifBaru) === 4 && !array_intersect($aktifBaru, $itemAwal)
            && $satu('SELECT deleted_at IS NOT NULL FROM aktivitas_item WHERE id = ?', [$itemAwal[0]]) == 1
            && (int) $satu('SELECT COUNT(*) FROM aktivitas_item WHERE id IN (?, ?)', [$itemAwal[1], $itemAwal[2]]) === 0
            && (int) $satu('SELECT COUNT(*) FROM jawaban_aktivitas WHERE percobaan_id = ?', [$pcA]) === 1
            && $data($r, 'evaluasi')['konten'] == $kontenBaru, $r['body']);
        $q('DELETE FROM jawaban_aktivitas WHERE percobaan_id = ?', [$pcA]);
        $q('DELETE FROM percobaan WHERE id = ?', [$pcA]);
        // Ganti tipe: ordering (pertemuan 3 tidak ada ordering; pakai pertemuan 4 Draft) → challenge
        $r = $evaluasi($t1, ['pertemuanId' => $pt[4], 'status' => 'Draft', 'judul' => 'UJI Aktivitas ganti tipe'] + $dasarA('ordering', $pt[4]));
        $idGanti = $idEv($r);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idGanti}", ['tipe' => 'challenge', 'konten' => ['durasiDetik' => 90], 'soal' => $soalChallenge,
            'pertemuanId' => $pt[4], 'status' => 'Draft', 'judul' => 'UJI Aktivitas ganti tipe'] + $dasarA('challenge', $pt[4]));
        cek('Ganti tipe Susun Urutan → Mini Challenge: butir lama dihapus, 3 soal tantangan, durasi 90 detik', $r['status'] === 200
            && $data($r, 'evaluasi')['tipe'] === 'challenge' && ($data($r, 'evaluasi')['konten']['durasiDetik'] ?? 0) === 90 && count($data($r, 'evaluasi')['soal'] ?? []) === 3
            && (int) $satu('SELECT COUNT(*) FROM aktivitas_item WHERE evaluasi_id = ?', [$idGanti]) === 0, $r['body']);
        $r = $kirim($t1, 'PUT', "/evaluasi/{$idGanti}", ['tipe' => 'true_false', 'konten' => $kontenSah['true_false'], 'pertemuanId' => $pt[4], 'status' => 'Draft',
            'judul' => 'UJI Aktivitas ganti tipe'] + $dasarA('true_false', $pt[4]));
        cek('Ganti tipe Mini Challenge → Benar/Salah: soal tantangan dilepas (yatim dihapus), 3 pernyataan', $r['status'] === 200
            && ($data($r, 'evaluasi')['soal'] ?? null) === [] && (int) $satu('SELECT COUNT(*) FROM aktivitas_item WHERE evaluasi_id = ? AND deleted_at IS NULL', [$idGanti]) === 3, $r['body']);

        // Urutan: geser naik/turun dalam pertemuan
        $urut = fn () => $q("SELECT id FROM evaluasi WHERE jenis = 'aktivitas' AND pertemuan_id = ? AND deleted_at IS NULL ORDER BY urutan, id", [$pt[2]])->fetchAll(PDO::FETCH_COLUMN);
        $awal = $urut();
        $r = $kirim($t1, 'PUT', "/evaluasi/{$awal[1]}/urutan", ['arah' => -1]);
        $sesudah = $urut();
        cek('Geser aktivitas ke-2 naik → menjadi ke-1, urutan dinomori ulang 1..5', $r['status'] === 200 && $sesudah[0] === $awal[1] && $sesudah[1] === $awal[0]
            && array_column($data($r, 'urutan'), 'urutan') === [1, 2, 3, 4, 5], $r['body']);
        cek('Geser di luar batas → 409; arah selain -1/1 → 422; pengajar lain → 403', $kirim($t1, 'PUT', "/evaluasi/{$sesudah[0]}/urutan", ['arah' => -1])['status'] === 409
            && $kirim($t1, 'PUT', "/evaluasi/{$sesudah[0]}/urutan", ['arah' => 2])['status'] === 422
            && $kirim($t2, 'PUT', "/evaluasi/{$sesudah[0]}/urutan", ['arah' => 1])['status'] === 403);
        cek('Geser urutan untuk bukan aktivitas → 422', $prBerjalan === 0 || $kirim($t1, 'PUT', "/evaluasi/{$prBerjalan}/urutan", ['arah' => 1])['status'] === 422);

        // Gambar unggahan kartu Pilih Gambar (≤ 200 KB)
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $fKecil = tempnam(sys_get_temp_dir(), 'ujiakt');
        file_put_contents($fKecil, $png);
        $fBesar = tempnam(sys_get_temp_dir(), 'ujiakt');
        file_put_contents($fBesar, $png . str_repeat("\0", 210 * 1024));
        $fPalsu = tempnam(sys_get_temp_dir(), 'ujiakt');
        file_put_contents($fPalsu, '<?php echo 1; ?>');
        try {
            $r1 = $unggah($t1, $fKecil, 'aktivitas_gambar', 'sapi.png', 'image/png');
            $gambar1 = (int) ($r1['json']['data']['berkas']['id'] ?? 0);
            $r2 = $unggah($t1, $fBesar, 'aktivitas_gambar', 'besar.png', 'image/png');
            $r3 = $unggah($t1, $fPalsu, 'aktivitas_gambar', 'palsu.png', 'image/png');
            $r4 = $unggah($t1, $fBesar, 'modul_gambar', 'besar.png', 'image/png');
            $gambar2 = (int) ($unggah($t2, $fKecil, 'aktivitas_gambar', 'milik-t2.png', 'image/png')['json']['data']['berkas']['id'] ?? 0);
        } finally {
            @unlink($fKecil);
            @unlink($fBesar);
            @unlink($fPalsu);
        }
        cek('Unggah gambar kartu (aktivitas_gambar) PNG kecil → 201', $r1['status'] === 201 && $gambar1 > 0, $r1['body']);
        cek('Gambar kartu > 200 KB ditolak (pesan frontend); modul_gambar 210 KB tetap boleh (batas 500 KB)', $r2['status'] === 422
            && $err($r2, 'file') === 'Gambar kartu harus JPG/PNG/GIF/WEBP dan maksimal 200 KB.' && $r4['status'] === 201, $r2['body'] . ' | ' . $r4['body']);
        cek('Isi bukan gambar (berekstensi .png) ditolak', $r3['status'] === 422 && $err($r3, 'file') === 'File ini bukan gambar yang valid.', $r3['body']);
        $kontenGambar = ['pertanyaan' => 'Pilih gambar sapi', 'pilihan' => [['gambar' => '', 'gambarId' => $gambar1, 'label' => 'Sapi', 'benar' => true],
            ['gambar' => '🐔', 'gambarId' => null, 'label' => 'Ayam', 'benar' => false], ['gambar' => '🐟', 'gambarId' => null, 'label' => 'Ikan', 'benar' => false]]];
        $r = $evaluasi($t1, ['konten' => ['pertanyaan' => 'Pilih gambar sapi', 'pilihan' => [['gambarId' => $gambar2, 'label' => 'Sapi', 'benar' => true]] + $kontenGambar['pilihan']],
            'judul' => 'UJI Aktivitas gambar curian'] + $dasarA('image_selection', $pt[3], 'Draft'));
        cek('Memakai gambar unggahan pengguna lain ditolak', $err($r, 'konten') === 'Kartu 1: gambar tidak ditemukan. Unggah ulang gambar.', $r['body']);
        $r = $evaluasi($t1, ['konten' => $kontenGambar, 'judul' => 'UJI Aktivitas gambar'] + $dasarA('image_selection', $pt[3], 'Draft'));
        $e = $data($r, 'evaluasi');
        $akt['gambar'] = (int) ($e['id'] ?? 0);
        cek('Aktivitas Pilih Gambar dengan gambar unggahan → tersimpan (gambarId + gambarUrl)', $r['status'] === 201
            && ($e['konten']['pilihan'][0]['gambarId'] ?? 0) === $gambar1 && ($e['konten']['pilihan'][0]['gambarUrl'] ?? '') === "/berkas/{$gambar1}"
            && (int) $satu('SELECT gambar_berkas_id FROM aktivitas_item WHERE evaluasi_id = ? AND urutan = 1', [$akt['gambar']]) === $gambar1, $r['body']);
        $r = $evaluasi($t1, ['konten' => $kontenGambar, 'judul' => 'UJI Aktivitas gambar dipakai dua kali'] + $dasarA('image_selection', $pt[3], 'Draft'));
        cek('Satu gambar unggahan tidak boleh dipakai di dua aktivitas', $err($r, 'konten') === 'Kartu 1: gambar tidak ditemukan. Unggah ulang gambar.', $r['body']);
        cek('Akses gambar kartu: pengampu & admin → 200; pengajar lain → 403', $kirim($t1, 'GET', "/berkas/{$gambar1}")['status'] === 200
            && $kirim($admin, 'GET', "/berkas/{$gambar1}")['status'] === 200 && $kirim($t2, 'GET', "/berkas/{$gambar1}")['status'] === 403);
        $r = $kirim($admin, 'PUT', "/evaluasi/{$akt['gambar']}", ['konten' => $kontenGambar, 'judul' => 'UJI Aktivitas gambar (admin)'] + $dasarA('image_selection', $pt[3], 'Draft'));
        cek('Admin menyimpan ulang aktivitas berisi gambar unggahan pengajar → tetap sah (gambar milik aktivitas ini)', $r['status'] === 200, $r['body']);

        // Hapus lunak & urutan aktivitas baru
        $r = $kirim($t1, 'DELETE', "/evaluasi/{$akt['true_false']}");
        $r2 = $evaluasi($t1, ['judul' => 'UJI Aktivitas pengganti'] + $dasarA('ordering', $pt[2], 'Draft'));
        $akt['pengganti'] = $idEv($r2);
        cek('Hapus aktivitas → dihapus lunak; slot pertemuan kembali tersedia; urutan baru = terbesar + 1 (tidak bentrok)', $r['status'] === 200
            && $satu('SELECT deleted_at IS NOT NULL FROM evaluasi WHERE id = ?', [$akt['true_false']]) == 1 && $r2['status'] === 201
            && ($data($r2, 'evaluasi')['urutan'] ?? 0) === 6, $r2['body']);
        $r = $kirim($t1, 'GET', "/evaluasi/{$akt['true_false']}");
        cek('Aktivitas terhapus tidak dapat dibuka lagi (pengampu → 403, admin → 404)', $r['status'] === 403 && $kirim($admin, 'GET', "/evaluasi/{$akt['true_false']}")['status'] === 404);
        $r = $kirim($t1, 'GET', "/evaluasi?kelasId={$k1}&jenis=aktivitas&pertemuanId={$pt[2]}");
        cek('Daftar aktivitas pertemuan memuat tipe, urutan & jumlah butir', $r['status'] === 200 && count($data($r, 'evaluasi')) === 5
            && ($data($r, 'evaluasi')[0]['jumlahButir'] ?? null) !== null, $r['body']);
    }

    // =====================================================================
    $kunciOpsi = fn (int $soalId) => (int) $satu('SELECT id FROM opsi_jawaban WHERE soal_id = ? AND is_benar = 1', [$soalId]);
    $salahOpsi = fn (int $soalId) => (int) $satu('SELECT id FROM opsi_jawaban WHERE soal_id = ? AND is_benar = 0 ORDER BY urutan LIMIT 1', [$soalId]);
    $pc = fn (array $r) => $r['json']['data']['percobaan'] ?? [];
    $tanpaKunci = fn (string $body) => !str_contains($body, '"kunci"') && !str_contains($body, '"pembahasan"') && !str_contains($body, 'is_benar')
        && !str_contains($body, 'kunci_benar') && !str_contains($body, 'teks_pasangan');
    if ($jalan('P', 'Pengerjaan peserta & penilaian server')) {
        if (!$prBerjalan || !$kuisBerjalan || !isset($akt['matching'])) {
            throw new RuntimeException('Bagian P memerlukan data bagian E & A (jalankan --bagian=EQTAP).');
        }
        // --- daftar & detail peserta
        $r = $kirim($pa, 'GET', "/evaluasi?pertemuanId={$pt[2]}");
        $list = [];
        foreach ($data($r, 'evaluasi') as $x) {
            $list[$x['jenisEvaluasi'] . ':' . $x['id']] = $x;
        }
        cek('Daftar peserta: hanya item terbit (pretest, 4 aktivitas Aktif, kuis); latihan Draft & aktivitas Draft tidak tampil', $r['status'] === 200
            && isset($list["pretest:{$prBerjalan}"], $list["kuis:{$kuisBerjalan}"], $list["aktivitas:{$akt['matching']}"]) && !isset($list["latihan:{$latBerjalan}"])
            && !isset($list["aktivitas:{$akt['pengganti']}"]) && count($list) === 6, implode(',', array_keys($list)));
        cek('Daftar peserta tidak memuat soal, konten, kunci, atau pembahasan', $tanpaKunci($r['body']) && !str_contains($r['body'], '"soal"') && !str_contains($r['body'], '"konten"'));
        cek('Aktivitas & kuis terkunci alur (pretest belum selesai) dengan alasan frontend', ($list["aktivitas:{$akt['matching']}"]['akses']['alasanKunci'] ?? '') === '🔒 Selesaikan Pretest terlebih dahulu.'
            && $list["kuis:{$kuisBerjalan}"]['akses']['bolehMulai'] === false && $list["pretest:{$prBerjalan}"]['akses']['bolehMulai'] === true
            && $list["pretest:{$prBerjalan}"]['hasil']['status'] === 'Belum dikerjakan', json_encode($list["aktivitas:{$akt['matching']}"]['akses'] ?? null, JSON_UNESCAPED_UNICODE));
        cek('Peserta kelas lain: detail & mulai → 403', $kirim($pb, 'GET', "/evaluasi/{$prBerjalan}")['status'] === 403 && $kirim($pb, 'POST', "/evaluasi/{$prBerjalan}/mulai")['status'] === 403);
        cek('Pengajar/admin tidak dapat "mulai" (khusus peserta) → 403', $kirim($t1, 'POST', "/evaluasi/{$prBerjalan}/mulai")['status'] === 403);
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['matching']}/mulai");
        cek('Mulai aktivitas sebelum Pretest selesai → 403 dengan alasan kunci alur', $r['status'] === 403 && ($r['json']['pesan'] ?? '') === '🔒 Selesaikan Pretest terlebih dahulu.', $r['body']);
        cek('Item Draft / tidak terbit tidak dapat dibuka peserta → 403', $kirim($pa, 'GET', "/evaluasi/{$latBerjalan}")['status'] === 403
            && $kirim($pa, 'POST', "/evaluasi/{$latBerjalan}/mulai")['status'] === 403);

        // --- Pretest: mulai, lanjutkan, jawab, kirim, satu kali
        $r = $kirim($pa, 'POST', "/evaluasi/{$prBerjalan}/mulai");
        $p = $pc($r);
        $pcPre = (int) ($p['id'] ?? 0);
        cek('Mulai pretest → 201; 5 soal dengan pilihan, TANPA kunci & pembahasan', $r['status'] === 201 && count($p['soal'] ?? []) === 5 && $p['status'] === 'Sedang dikerjakan'
            && $tanpaKunci($r['body']) && count($p['soal'][0]['opsi'] ?? []) === 4 && $p['soal'][0]['jawaban'] === null, $r['body']);
        $r = $kirim($pa, 'POST', "/evaluasi/{$prBerjalan}/mulai");
        cek('Mulai lagi saat belum dikirim → 200, melanjutkan percobaan yang sama', $r['status'] === 200 && ($pc($r)['id'] ?? 0) === $pcPre && ($r['json']['data']['baru'] ?? null) === false);
        $sid = array_column($p['soal'], 'soalId');
        $r = $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $tidakAda, 'opsiId' => 1]);
        $r2 = $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[0], 'opsiId' => $kunciOpsi($sid[1])]);
        $r3 = $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[0], 'opsiId' => 'abc']);
        cek('Jawaban: soal di luar percobaan → 422; pilihan milik soal lain → 422; pilihan bukan angka → 422', $r['status'] === 422 && $r2['status'] === 422
            && $err($r2, 'opsiId') === 'Pilihan jawaban tidak valid.' && $r3['status'] === 422, $r['body'] . $r2['body']);
        cek('Jawaban oleh peserta lain / pengajar → 403', $kirim($pb, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[0], 'opsiId' => $kunciOpsi($sid[0])])['status'] === 403
            && $kirim($t1, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[0], 'opsiId' => $kunciOpsi($sid[0])])['status'] === 403);
        $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[0], 'opsiId' => $salahOpsi($sid[0])]);
        $r = $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['jawaban' => [['soalId' => $sid[0], 'opsiId' => $kunciOpsi($sid[0])],
            ['soalId' => $sid[1], 'opsiId' => $kunciOpsi($sid[1])], ['soalId' => $sid[2], 'opsiId' => $kunciOpsi($sid[2])], ['soalId' => $sid[3], 'opsiId' => $salahOpsi($sid[3])]]]);
        cek('Simpan 4 jawaban sekaligus (jawaban boleh diganti) → dijawab 4 dari 5', $r['status'] === 200 && ($r['json']['data']['dijawab'] ?? 0) === 4
            && ($r['json']['data']['total'] ?? 0) === 5, $r['body']);
        $r = $kirim($pa, 'GET', "/percobaan/{$pcPre}");
        cek('GET percobaan (peserta, belum selesai): jawaban tersimpan tampil, kunci tetap tersembunyi', $r['status'] === 200 && $pc($r)['soal'][0]['jawaban'] === $kunciOpsi($sid[0])
            && $tanpaKunci($r['body']), $r['body']);
        cek('Staf: pengampu boleh melihat percobaan (dengan kunci); pengajar lain & peserta lain → 403',
            str_contains($kirim($t1, 'GET', "/percobaan/{$pcPre}")['body'], '"kunci"') && $kirim($t2, 'GET', "/percobaan/{$pcPre}")['status'] === 403
            && $kirim($pb, 'GET', "/percobaan/{$pcPre}")['status'] === 403);
        $r = $kirim($pa, 'POST', "/percobaan/{$pcPre}/selesai", ['skor' => 100, 'benar' => 5]);
        $p = $pc($r);
        cek('Kirim pretest → dinilai SERVER (skor kiriman browser diabaikan): benar 3, salah 1, kosong 1, skor 60', $r['status'] === 200 && $p['status'] === 'Selesai'
            && $p['hasil'] === ['benar' => 3, 'salah' => 1, 'kosong' => 1, 'total' => 5, 'skor' => 60, 'durasiDetik' => $p['hasil']['durasiDetik']], $r['body']);
        cek('Setelah selesai: kunci, benar/salah & pembahasan per soal tampil', ($p['soal'][0]['kunci'] ?? null) === $kunciOpsi($sid[0]) && $p['soal'][0]['benar'] === true
            && $p['soal'][3]['benar'] === false && $p['soal'][4]['jawaban'] === null && array_key_exists('pembahasan', $p['soal'][0]));
        cek('jawaban_peserta ditandai is_benar sesuai penilaian', (int) $satu('SELECT SUM(is_benar) FROM jawaban_peserta WHERE percobaan_id = ?', [$pcPre]) === 3);
        $r = $kirim($pa, 'POST', "/percobaan/{$pcPre}/selesai");
        cek('Kirim ulang (klik ganda) → 200 hasil yang sama, tidak dinilai ulang', $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? null) === 60);
        cek('Ubah jawaban setelah selesai → 409', $kirim($pa, 'PUT', "/percobaan/{$pcPre}/jawaban", ['soalId' => $sid[4], 'opsiId' => $kunciOpsi($sid[4])])['status'] === 409);
        $r = $kirim($pa, 'POST', "/evaluasi/{$prBerjalan}/mulai");
        cek('Pretest hanya sekali → 409 (pesan frontend)', $r['status'] === 409 && ($r['json']['pesan'] ?? '') === 'Pretest ini hanya dapat dikerjakan satu kali dan sudah selesai.', $r['body']);
        $gagalTrigger = false;
        try {
            $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai) VALUES (?, ?, ?, 2, 'Sedang dikerjakan', NOW())", [$prBerjalan, $psA, $k1]);
        } catch (PDOException) {
            $gagalTrigger = true;
        }
        cek('Lapisan database: trigger menolak percobaan kedua untuk Pretest', $gagalTrigger);
        $r = $kirim($pa, 'GET', "/evaluasi/{$prBerjalan}");
        cek('Detail peserta: status Selesai, skor 60, riwayat 1 percobaan', $r['status'] === 200 && $data($r, 'evaluasi')['hasil']['status'] === 'Selesai'
            && $data($r, 'evaluasi')['hasil']['skor'] === 60 && count($data($r, 'evaluasi')['riwayat']) === 1 && $data($r, 'evaluasi')['akses']['bolehMulai'] === false, $r['body']);

        // --- Aktivitas: Menjodohkan (token tidak membocorkan pasangan)
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['matching']}/mulai");
        $p = $pc($r);
        $pcM = (int) ($p['id'] ?? 0);
        $tampil = $p['aktivitas'] ?? [];
        $itemIds = array_column($tampil['kiri'] ?? [], 'itemId');
        cek('Pretest selesai → aktivitas terbuka; Menjodohkan: kiri 4 + kanan bertoken (bukan id butir), tanpa kunci', $r['status'] === 201 && count($itemIds) === 4
            && count($tampil['kanan']) === 4 && !array_intersect(array_column($tampil['kanan'], 'token'), array_map('strval', $itemIds)) && $tanpaKunci($r['body']), $r['body']);
        $kananDariTeks = array_column($tampil['kanan'], 'token', 'teks');
        $pasang = array_column($kontenBaru['pasangan'], 'kanan', 'kiri');
        $jawabM = array_map(fn ($x) => ['itemId' => $x['itemId'], 'pasangan' => $kananDariTeks[$pasang[$x['teks']]]], $tampil['kiri']);
        $r = $kirim($pa, 'POST', "/percobaan/{$pcM}/selesai", ['jawaban' => [['itemId' => $itemIds[0], 'pasangan' => 'token-palsu']]]);
        $r2 = $kirim($pa, 'POST', "/percobaan/{$pcM}/selesai", ['jawaban' => [['itemId' => $itemAwal[0], 'pasangan' => $jawabM[0]['pasangan']]]]);
        $r3 = $kirim($pa, 'POST', "/percobaan/{$pcM}/selesai", ['jawaban' => [$jawabM[0], $jawabM[0]]]);
        cek('Aktivitas: token palsu → 422; butir lama/terhapus → 409 (isi berubah); butir ganda → 422', $r['status'] === 422 && $r2['status'] === 409 && $r3['status'] === 422,
            "{$r['status']} {$r2['status']} {$r3['status']}");
        $r = $kirim($pa, 'POST', "/percobaan/{$pcM}/selesai", ['jawaban' => $jawabM]);
        $p = $pc($r);
        cek('Menjodohkan semua benar → skor 100; rincian per butir dengan kunci; durasi dicatat server', $r['status'] === 200 && ($p['hasil']['skor'] ?? 0) === 100
            && count($p['rincian'] ?? []) === 4 && $p['rincian'][0]['benar'] === true && $p['rincian'][0]['kunci'] === $p['rincian'][0]['jawaban'] && $p['hasil']['durasiDetik'] !== null, $r['body']);
        cek('jawaban_aktivitas: 4 baris, jawaban_item_id = butir sendiri', (int) $satu('SELECT COUNT(*) FROM jawaban_aktivitas WHERE percobaan_id = ? AND jawaban_item_id = item_id', [$pcM]) === 4);

        // Kelompokkan (drag & drop): 3 dari 4 benar
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['drag_drop']}/mulai");
        $p = $pc($r);
        $kat = array_column($p['aktivitas']['kategori'] ?? [], 'id', 'nama');
        $benarKe = ['Dua' => 'Genap', 'Tiga' => 'Ganjil', 'Empat' => 'Genap', 'Lima' => 'Genap'];
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => array_map(fn ($x) => ['itemId' => $x['itemId'], 'kategoriId' => $kat[$benarKe[$x['teks']]]], $p['aktivitas']['kartu'] ?? [])]);
        cek('Kelompokkan: 3 dari 4 benar → skor 75, salah 1, kosong 0', $r['status'] === 200 && ($pc($r)['hasil'] ?? []) == ['benar' => 3, 'salah' => 1, 'kosong' => 0, 'total' => 4, 'skor' => 75, 'durasiDetik' => $pc($r)['hasil']['durasiDetik']], $r['body']);
        // Susun urutan: harus lengkap; urutan benar → 100
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['ordering']}/mulai");
        $p = $pc($r);
        $tok = array_column($p['aktivitas']['langkah'] ?? [], 'token', 'teks');
        $r1 = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => array_slice(array_values($tok), 0, 2)]);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => array_map(fn ($t) => $tok[$t], $kontenSah['ordering']['urutan'])]);
        cek('Susun Urutan: urutan tidak lengkap → 422; urutan benar → 100', $r1['status'] === 422 && $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? 0) === 100, $r1['body'] . $r['body']);
        // Pilih gambar: pilih Sapi saja → Anjing salah → 2/3 = 67
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['image_selection']}/mulai");
        $p = $pc($r);
        $kartu = array_column($p['aktivitas']['kartu'] ?? [], 'itemId', 'label');
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => [$kartu['Sapi']]]);
        cek('Pilih Gambar: memilih 1 dari 2 kartu benar → 2/3 butir benar, skor 67', $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? 0) === 67 && ($pc($r)['hasil']['benar'] ?? 0) === 2, $r['body']);

        // Ulangi aktivitas: skor terbaik dipertahankan
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['matching']}/mulai");
        $p = $pc($r);
        cek('Coba Lagi aktivitas → percobaan ke-2 (201)', $r['status'] === 201 && ($p['percobaanKe'] ?? 0) === 2);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => []]);
        $d = $data($kirim($pa, 'GET', "/evaluasi/{$akt['matching']}"), 'evaluasi');
        cek('Percobaan ke-2 tanpa jawaban → skor 0; status & skor ditampilkan = terbaik (100), 2 percobaan tercatat', ($pc($r)['hasil']['skor'] ?? -1) === 0
            && $d['hasil']['skor'] === 100 && $d['hasil']['skorTerbaik'] === 100 && $d['hasil']['percobaan'] === 2 && count($d['riwayat']) === 2, json_encode($d['hasil'] ?? null));
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['matching']}/mulai");
        $pcTinggal = (int) ($pc($r)['id'] ?? 0);
        $d = $data($kirim($pa, 'GET', "/evaluasi/{$akt['matching']}"), 'evaluasi');
        cek('Aktivitas yang dibuka tetapi belum dikirim tidak mengubah status (tetap Selesai, skor 100)', $d['hasil']['status'] === 'Selesai' && $d['hasil']['skor'] === 100);
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['matching']}/mulai");
        cek('Mulai lagi aktivitas yang belum dikirim → memakai percobaan yang sama (200)', $r['status'] === 200 && ($pc($r)['id'] ?? 0) === $pcTinggal);

        // --- Kuis: batas waktu server
        $r = $kirim($pa, 'POST', "/evaluasi/{$kuisBerjalan}/mulai");
        $p = $pc($r);
        $pcK = (int) ($p['id'] ?? 0);
        cek('Seluruh aktivitas selesai → kuis terbuka; batas 10 menit, sisa waktu dihitung server', $r['status'] === 201 && $p['batasMenit'] === 10
            && $p['sisaDetik'] >= 595 && $p['sisaDetik'] <= 600, $r['body']);
        $sidK = array_column($p['soal'] ?? [], 'soalId');
        $kirim($pa, 'PUT', "/percobaan/{$pcK}/jawaban", ['soalId' => $sidK[0], 'opsiId' => $kunciOpsi($sidK[0])]);
        $q('UPDATE percobaan SET mulai = mulai - INTERVAL 11 MINUTE WHERE id = ?', [$pcK]);
        $r = $kirim($pa, 'PUT', "/percobaan/{$pcK}/jawaban", ['soalId' => $sidK[1], 'opsiId' => $kunciOpsi($sidK[1])]);
        $baris = $q('SELECT status, TIMESTAMPDIFF(SECOND, mulai, selesai) d, skor, benar FROM percobaan WHERE id = ?', [$pcK])->fetch();
        cek('Jawaban setelah waktu habis → 409; percobaan dinilai otomatis dari jawaban tersimpan, selesai = mulai + batas', $r['status'] === 409
            && ($r['json']['pesan'] ?? '') === 'Waktu pengerjaan sudah habis. Jawaban terakhir yang tersimpan telah dinilai.'
            && $baris['status'] === 'Selesai' && (int) $baris['d'] === 600 && (int) $baris['benar'] === 1 && (int) $baris['skor'] === 33, json_encode($baris));
        $r = $kirim($pa, 'POST', "/evaluasi/{$kuisBerjalan}/mulai");
        cek('Kuis hanya sekali → 409', $r['status'] === 409 && ($r['json']['pesan'] ?? '') === 'Kuis ini hanya dapat dikerjakan satu kali dan sudah selesai.', $r['body']);

        // --- Jadwal pertemuan: Belum Dimulai → tertutup; manual Berjalan → terbuka; Selesai → dibekukan
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['sentence_builder']}/mulai");
        cek('Pertemuan Belum Dimulai → mulai ditolak 403 dengan alasan jadwal', $r['status'] === 403 && str_starts_with($r['json']['pesan'] ?? '', 'Pertemuan 3 belum dimulai'), $r['body']);
        $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'manual', 'status' => 'Berjalan']);
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['sentence_builder']}/mulai");
        $p = $pc($r);
        $kal = $p['aktivitas']['kalimat'] ?? [];
        $r1 = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => [['itemId' => $kal[0]['itemId'], 'kata' => ['Saya', 'terbang']]]]);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => [['itemId' => $kal[0]['itemId'], 'kata' => ['Saya', 'pergi', 'ke', 'sekolah.']],
            ['itemId' => $kal[1]['itemId'], 'kata' => ['nasi', 'Ibu', 'memasak', 'goreng.']]]]);
        cek('Susun Kata: kata acak berisi kata kalimat + pengecoh; kata asing → 422; 1 dari 2 kalimat benar → 50', count($kal) === 2 && count($kal[0]['kata']) === 5
            && in_array('pasar', $kal[0]['kata'], true) && $r1['status'] === 422 && $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? 0) === 50, $r1['body'] . $r['body']);
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['find_error']}/mulai");
        $p = $pc($r);
        $b = $p['aktivitas']['butir'][0] ?? [];
        $bagianSalah = $b['bagian'][2]['id'] ?? 0;
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => [['itemId' => $b['itemId'], 'bagianId' => $bagianSalah, 'koreksi' => '  jakarta. ']]]);
        cek('Cari Kesalahan: pilihan koreksi diacak (koreksi + 2 pengecoh); bagian benar + koreksi (beda huruf besar/kecil) → 100', count($b['pilihanKoreksi'] ?? []) === 3
            && $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? 0) === 100 && ($pc($r)['rincian'][0]['kunciBagian'] ?? null) === 2, $r['body']);
        // Mini Challenge: tepat waktu & terlambat
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['challenge']}/mulai");
        $p = $pc($r);
        $sidC = array_column($p['soal'] ?? [], 'soalId');
        cek('Mini Challenge: 3 soal tanpa kunci, batas 60 detik', $r['status'] === 201 && count($sidC) === 3 && $p['batasDetik'] === 60 && $tanpaKunci($r['body']), $r['body']);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => [['soalId' => $sidC[0], 'opsiId' => $kunciOpsi($sidC[0])], ['soalId' => $sidC[1], 'opsiId' => $kunciOpsi($sidC[1])],
            ['soalId' => $sidC[2], 'opsiId' => $salahOpsi($sidC[2])]]]);
        cek('Mini Challenge tepat waktu: 2 dari 3 benar → 67 (kosong 0 seperti aktivitas lain)', $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? 0) === 67 && $pc($r)['hasil']['kosong'] === 0, $r['body']);
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['challenge']}/mulai");
        $p = $pc($r);
        $q('UPDATE percobaan SET mulai = mulai - INTERVAL 100 SECOND WHERE id = ?', [$p['id']]);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => array_map(fn ($s) => ['soalId' => $s, 'opsiId' => $kunciOpsi($s)], $sidC)]);
        cek('Mini Challenge dikirim setelah batas (60 dtk + toleransi 30) → jawaban tidak dihitung, skor 0', $r['status'] === 200 && ($pc($r)['hasil']['skor'] ?? -1) === 0, $r['body']);
        // Pertemuan ditutup (manual Selesai) saat aktivitas sedang dikerjakan → dibekukan
        $r = $kirim($pa, 'POST', "/evaluasi/{$akt['find_error']}/mulai");
        $pcBeku = (int) ($pc($r)['id'] ?? 0);
        $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'manual', 'status' => 'Selesai']);
        $r = $kirim($pa, 'POST', "/percobaan/{$pcBeku}/selesai", ['jawaban' => []]);
        cek('Pertemuan Selesai: pengiriman ditolak 409 (dibekukan), percobaan tetap belum selesai', $r['status'] === 409 && str_contains($r['json']['pesan'] ?? '', 'dibekukan')
            && $satu('SELECT status FROM percobaan WHERE id = ?', [$pcBeku]) === 'Sedang dikerjakan', $r['body']);
        cek('Pertemuan Selesai: mulai baru → 403; hasil lama tetap dapat dilihat (GET percobaan 200)', $kirim($pa, 'POST', "/evaluasi/{$akt['challenge']}/mulai")['status'] === 403
            && $kirim($pa, 'GET', "/percobaan/{$p['id']}")['status'] === 200);
        $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'otomatis']);

        // --- Latihan (boleh diulang, tanpa batas waktu)
        $kirim($t1, 'PUT', "/evaluasi/{$latBerjalan}/soal", ['soal' => $soalN(10, 'Latihan soal nomor')]);
        $kirim($t1, 'PUT', "/evaluasi/{$latBerjalan}", ['jenis' => 'latihan', 'kelasId' => $k1, 'pertemuanId' => $pt[2], 'judul' => 'UJI Latihan P2', 'durasi' => 0, 'status' => 'Aktif', 'target' => 10]);
        $r = $kirim($pa, 'POST', "/evaluasi/{$latBerjalan}/mulai");
        $p = $pc($r);
        cek('Latihan: 10 soal, tanpa batas waktu (sisaDetik null), tanpa kunci', $r['status'] === 201 && count($p['soal'] ?? []) === 10 && $p['sisaDetik'] === null && $tanpaKunci($r['body']), $r['body']);
        $kirim($pa, 'PUT', "/percobaan/{$p['id']}/jawaban", ['jawaban' => array_map(fn ($s) => ['soalId' => $s['soalId'], 'opsiId' => $kunciOpsi($s['soalId'])], $p['soal'])]);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai");
        $r2 = $kirim($pa, 'POST', "/evaluasi/{$latBerjalan}/mulai");
        $r3 = $kirim($pa, 'POST', "/percobaan/{$pc($r2)['id']}/selesai");
        $d = $data($kirim($pa, 'GET', "/evaluasi/{$latBerjalan}"), 'evaluasi');
        cek('Latihan diulang: 100 lalu 0 → skor tampil = terbaik 100', ($pc($r)['hasil']['skor'] ?? 0) === 100 && $r2['status'] === 201 && ($pc($r3)['hasil']['skor'] ?? -1) === 0
            && $d['hasil']['skor'] === 100 && $d['hasil']['percobaan'] === 2);
        $r = $kirim($pa, 'POST', "/evaluasi/{$latBerjalan}/mulai");
        $d = $data($kirim($pa, 'GET', "/evaluasi/{$latBerjalan}"), 'evaluasi');
        cek('Latihan sedang diulang: status "Sedang dikerjakan", skor tetap terbaik, tetap tuntas', $d['hasil']['status'] === 'Sedang dikerjakan' && $d['hasil']['skor'] === 100 && $d['hasil']['tuntas'] === true);

        // --- Try Out (tanpa pertemuan) & Kuis Ditutup
        $r = $kirim($pa, 'GET', '/tryout');
        cek('Peserta melihat TO kelasnya (Terjadwal) tanpa soal', $r['status'] === 200 && count($data($r, 'tryout')) === 1 && !str_contains($r['body'], '"soal"'), $r['body']);
        $r = $kirim($pa, 'POST', "/evaluasi/{$toPTS}/mulai");
        $p = $pc($r);
        cek('Mulai TO PTS → 201, 12 soal, batas 90 menit', $r['status'] === 201 && count($p['soal'] ?? []) === 12 && $p['batasMenit'] === 90 && $tanpaKunci($r['body']), $r['body']);
        $r = $kirim($pa, 'POST', "/percobaan/{$p['id']}/selesai");
        cek('Kirim TO kosong → skor 0, kosong 12', ($pc($r)['hasil']['kosong'] ?? 0) === 12 && $pc($r)['hasil']['skor'] === 0);
        $r = $kirim($pa, 'POST', "/evaluasi/{$toPTS}/mulai");
        cek('TO hanya sekali → 409 (pesan frontend)', $r['status'] === 409 && ($r['json']['pesan'] ?? '') === 'Try Out ini hanya dapat dikerjakan satu kali dan sudah selesai.', $r['body']);
        $toPAS2 = (int) $satu("SELECT e.id FROM evaluasi e JOIN tryout t ON t.evaluasi_id = e.id WHERE e.kelas_id = ? AND t.jenis = 'PAS'", [$k2]);
        $kirim($admin, 'PUT', "/tryout/{$toPAS2}", ['jenis' => 'PAS', 'kelasId' => $k2, 'judul' => 'UJI TO PAS 2', 'tanggal' => $hari(30), 'waktu' => '08:00', 'durasi' => 90,
            'jumlahSoal' => 30, 'status' => 'Selesai']);
        $r = $kirim($pb, 'POST', "/evaluasi/{$toPAS2}/mulai");
        cek('TO berstatus Selesai tanpa pengerjaan → 409 "TO PAS ini sudah berakhir."', $r['status'] === 409 && ($r['json']['pesan'] ?? '') === 'TO PAS ini sudah berakhir.', $r['body']);
        $r = $evaluasi($t2, ['jenis' => 'kuis', 'kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => 'UJI Kuis Ditutup', 'deskripsi' => '', 'jumlahSoal' => 1, 'durasi' => 5,
            'status' => 'Ditutup', 'soal' => [$pg('Soal kuis yang ditutup')]]);
        $kuisTutup = $idEv($r);
        $d = $data($kirim($pb, 'GET', "/evaluasi/{$kuisTutup}"), 'evaluasi');
        $r = $kirim($pb, 'POST', "/evaluasi/{$kuisTutup}/mulai");
        cek('Kuis Ditutup: terlihat berstatus "Ditutup"; mulai → 409 "Kuis ini sudah ditutup oleh pengajar."', ($d['hasil']['status'] ?? '') === 'Ditutup'
            && $r['status'] === 409 && ($r['json']['pesan'] ?? '') === 'Kuis ini sudah ditutup oleh pengajar.', $r['body']);
        cek('Percobaan peserta lain tidak dapat dibuka/dikirim → 403', $kirim($pb, 'POST', "/percobaan/{$pcK}/selesai")['status'] === 403);
    }

    // =====================================================================
    if ($jalan('L', 'Kunci alur berurutan, modul & komponen siap')) {
        // Kelas 2, Pertemuan 1 (Berjalan): Pretest → 2 Modul → Aktivitas → Latihan (+ kuis Ditutup tanpa hasil: tidak menghalangi)
        $prK2 = $idEv($evaluasi($t2, ['jenis' => 'pretest', 'kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => 'UJI Pretest K2', 'durasi' => 0, 'status' => 'Aktif',
            'soal' => $soalN(5, 'Pretest K2 nomor')]));
        $modul = fn (string $judul) => (int) ($kirim($t2, 'POST', '/modul', ['kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => $judul, 'deskripsi' => 'Deskripsi modul uji alur.',
            'format' => 'Tulis Materi', 'isi' => 'Isi materi modul uji alur yang cukup panjang.', 'status' => 'Aktif'])['json']['data']['modul']['id'] ?? 0);
        $m1 = $modul('UJI Modul Alur 1');
        $m2 = $modul('UJI Modul Alur 2');
        $aktK2 = $idEv($evaluasi($t2, ['jenis' => 'aktivitas', 'kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => 'UJI Aktivitas K2', 'status' => 'Aktif',
            'tipe' => 'true_false', 'konten' => $kontenSah['true_false']]));
        $latK2 = $idEv($evaluasi($t2, ['jenis' => 'latihan', 'kelasId' => $k2, 'pertemuanId' => $ptK2, 'judul' => 'UJI Latihan K2', 'durasi' => 0, 'status' => 'Aktif',
            'target' => 5, 'soal' => $soalN(5, 'Latihan K2 nomor')]));
        if (!$prK2 || !$m1 || !$m2 || !$aktK2 || !$latK2) {
            throw new RuntimeException('Persiapan bagian L gagal.');
        }
        $alurK2 = function () use ($kirim, $pb, $ptK2) {
            $r = $kirim($pb, 'GET', "/pertemuan/{$ptK2}/alur");
            return [$r, array_column($r['json']['data']['langkah'] ?? [], null, 'key')];
        };
        [$r, $l] = $alurK2();
        cek('Alur awal: Pretest belum dimulai; Modul/Aktivitas/Latihan terkunci (alasan Pretest); Kuis Ditutup tanpa hasil = tidak wajib', $r['status'] === 200
            && $l['pretest']['kode'] === 'belum' && $l['modul']['kode'] === 'terkunci' && $l['modul']['alasan'] === '🔒 Selesaikan Pretest terlebih dahulu.'
            && $l['aktivitas']['terkunci'] && $l['latihan']['terkunci'] && $l['kuis']['kode'] === 'kosong' && $r['json']['data']['total'] === 4
            && $r['json']['data']['berikut'] === 'pretest' && $l['modul']['status'] === 'Terkunci', $r['body']);
        $r = $kirim($pb, 'GET', "/modul/{$m1}");
        $r2 = $kirim($pb, 'PUT', "/modul/{$m1}/progres", ['status' => 'Selesai']);
        $r3 = $kirim($pb, 'GET', "/modul?pertemuanId={$ptK2}");
        cek('Modul terkunci: detail & catat progres → 403 (alasan frontend); di daftar isi disembunyikan + tanda terkunci', $r['status'] === 403
            && ($r['json']['pesan'] ?? '') === '🔒 Selesaikan Pretest terlebih dahulu.' && $r2['status'] === 403
            && ($r3['json']['data']['modul'][0]['akses']['terkunci'] ?? null) === true && ($r3['json']['data']['modul'][0]['isi'] ?? 'x') === '', $r3['body']);
        cek('Aktivitas & latihan terkunci → mulai 403', $kirim($pb, 'POST', "/evaluasi/{$aktK2}/mulai")['status'] === 403
            && $kirim($pb, 'POST', "/evaluasi/{$latK2}/mulai")['status'] === 403);
        $p = $pc($kirim($pb, 'POST', "/evaluasi/{$prK2}/mulai"));
        $kirim($pb, 'POST', "/percobaan/{$p['id']}/selesai");
        [, $l] = $alurK2();
        $r = $kirim($pb, 'GET', "/modul/{$m1}");
        $r2 = $kirim($pb, 'POST', "/evaluasi/{$aktK2}/mulai");
        cek('Pretest selesai → modul terbuka (200); aktivitas masih terkunci "Selesaikan seluruh modul…"', $l['pretest']['kode'] === 'selesai' && $l['modul']['kode'] === 'belum'
            && $r['status'] === 200 && $r['json']['data']['modul']['isi'] !== '' && $r2['status'] === 403
            && ($r2['json']['pesan'] ?? '') === '🔒 Selesaikan seluruh modul pembelajaran terlebih dahulu.', $r2['body']);
        $kirim($pb, 'PUT', "/modul/{$m1}/progres", ['status' => 'Selesai']);
        $kirim($pb, 'PUT', "/modul/{$m2}/progres", ['status' => 'Sedang dipelajari']);
        [, $l] = $alurK2();
        cek('Satu modul selesai, satu sedang dipelajari → langkah Modul "Sedang Dikerjakan", aktivitas tetap terkunci', $l['modul']['kode'] === 'sedang'
            && $l['modul']['status'] === 'Sedang Dikerjakan' && $kirim($pb, 'POST', "/evaluasi/{$aktK2}/mulai")['status'] === 403);
        $kirim($pb, 'PUT', "/modul/{$m2}/progres", ['status' => 'Selesai']);
        $r = $kirim($pb, 'POST', "/evaluasi/{$aktK2}/mulai");
        $p = $pc($r);
        $jawabTF = array_map(fn ($x) => ['itemId' => $x['itemId'], 'benar' => true], $p['aktivitas']['pernyataan'] ?? []);
        $r2 = $kirim($pb, 'POST', "/percobaan/{$p['id']}/selesai", ['jawaban' => $jawabTF]);
        cek('Semua modul selesai → aktivitas terbuka; Benar/Salah (jawab semua "benar") → 2 dari 3 = 67', $r['status'] === 201 && ($pc($r2)['hasil']['skor'] ?? 0) === 67, $r2['body']);
        $r = $kirim($pb, 'POST', "/evaluasi/{$latK2}/mulai");
        cek('Aktivitas selesai → latihan terbuka (201)', $r['status'] === 201, $r['body']);
        $kirim($pb, 'POST', "/percobaan/{$pc($r)['id']}/selesai");
        // Langkah yang sudah pernah dikerjakan tidak dikunci kembali
        $m3 = $modul('UJI Modul Alur 3 (baru)');
        [, $l] = $alurK2();
        cek('Modul baru ditambahkan: langkah Modul "sedang" (tidak terkunci); Aktivitas & Latihan yang sudah dikerjakan tidak dikunci kembali',
            $l['modul']['kode'] === 'sedang' && !$l['aktivitas']['terkunci'] && !$l['latihan']['terkunci'] && $kirim($pb, 'GET', "/modul/{$m3}")['status'] === 200
            && $kirim($pb, 'POST', "/evaluasi/{$aktK2}/mulai")['status'] === 201, json_encode(array_map(fn ($x) => $x['kode'], $l)));
        cek('Alur: pengajar → 403 (khusus peserta); peserta kelas lain → 403', $kirim($t2, 'GET', "/pertemuan/{$ptK2}/alur")['status'] === 403
            && $kirim($pa, 'GET', "/pertemuan/{$ptK2}/alur")['status'] === 403);
        // Peserta A: pertemuan 2 tuntas; pertemuan 4 belum dimulai
        $r = $kirim($pa, 'GET', "/pertemuan/{$pt[2]}/alur");
        $d = $r['json']['data'] ?? [];
        cek('Peserta A Pertemuan 2: semua langkah tersedia selesai (Pretest, Aktivitas, Latihan, Kuis) → tuntas', $r['status'] === 200 && ($d['tuntas'] ?? false) === true
            && $d['total'] === 4 && $d['selesai'] === 4, $r['body']);
        $r = $kirim($pa, 'GET', "/pertemuan/{$pt[4]}/alur");
        $d = $r['json']['data'] ?? [];
        $semuaTutup = true;
        foreach ($d['langkah'] ?? [] as $lk) {
            foreach ($lk['items'] as $x) {
                $semuaTutup = $semuaTutup && $x['terkunci'] && !$x['bolehDibuka'] && str_starts_with($x['alasan'], 'Pertemuan 4 belum dimulai');
            }
        }
        cek('Pertemuan Belum Dimulai: akses tertutup untuk semua item (alasan jadwal)', $r['status'] === 200 && $d['akses']['status'] === 'Belum Dimulai' && $semuaTutup, $r['body']);
        // Gambar kartu aktivitas untuk peserta mengikuti jadwal pertemuan
        if (isset($akt['gambar'], $gambar1)) {
            $kirim($admin, 'PUT', "/evaluasi/{$akt['gambar']}", ['konten' => $kontenGambar, 'judul' => 'UJI Aktivitas gambar'] + $dasarA('image_selection', $pt[3], 'Aktif'));
            $tutup = $kirim($pa, 'GET', "/berkas/{$gambar1}")['status'];
            $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'manual', 'status' => 'Berjalan']);
            $buka = $kirim($pa, 'GET', "/berkas/{$gambar1}")['status'];
            $lain = $kirim($pb, 'GET', "/berkas/{$gambar1}")['status'];
            $kirim($t1, 'PUT', "/pertemuan/{$pt[3]}/akses", ['modeAkses' => 'otomatis']);
            cek('Gambar kartu Pilih Gambar: peserta → 403 saat pertemuan Belum Dimulai, 200 saat Berjalan; peserta kelas lain → 403', $tutup === 403 && $buka === 200 && $lain === 403,
                "{$tutup} {$buka} {$lain}");
        }
        $komponen = (string) $satu('SELECT komponen_siap FROM pertemuan WHERE id = ?', [$ptK2]);
        cek('Komponen siap otomatis: pretest, aktivitas, latihan ditandai; modul & kuis tidak (sama dengan frontend)', str_contains($komponen, 'pretest')
            && str_contains($komponen, 'aktivitas') && str_contains($komponen, 'latihan') && !str_contains($komponen, 'modul') && !str_contains($komponen, 'kuis'), $komponen);
    }

    // =====================================================================
    if ($jalan('M', 'Pemantauan pengerjaan (Admin & Pengajar)')) {
        if (!$prBerjalan || !isset($akt['matching'])) {
            throw new RuntimeException('Bagian M memerlukan data bagian E, A & P.');
        }
        $pantau = function (KlienUji $k, int $id) use ($kirim) {
            $r = $kirim($k, 'GET', "/evaluasi/{$id}/pemantauan");
            $baris = $r['json']['data']['baris'] ?? [];
            return [$r, $baris ? array_combine(array_map(fn ($b) => $b['peserta']['id'], $baris), $baris) : []];
        };
        [$r, $b] = $pantau($t1, $prBerjalan);
        $ring = $r['json']['data']['ringkasan'] ?? [];
        cek('Pemantauan Pretest: peserta A "Sudah Mengerjakan" nilai 60; ringkasan terdaftar/sudah/rata-rata; status sesuai frontend', $r['status'] === 200
            && ($b[$psA]['status'] ?? '') === 'Sudah Mengerjakan' && $b[$psA]['nilai'] === 60 && $ring['terdaftar'] === 1 && $ring['sudah'] === 1 && $ring['belum'] === 0
            && $ring['rataRata'] == 60 && $r['json']['data']['statusList'] === ['Belum Mengerjakan', 'Sedang Mengerjakan', 'Sudah Mengerjakan'], $r['body']);
        [$r, $b] = $pantau($t1, $akt['matching']);
        cek('Pemantauan Aktivitas: "Selesai", nilai = terbaik (100), 2 percobaan; daftar status aktivitas', ($b[$psA]['status'] ?? '') === 'Selesai' && $b[$psA]['nilai'] === 100
            && $b[$psA]['percobaan'] === 2 && $r['json']['data']['statusList'] === ['Belum Mengerjakan', 'Selesai'], $r['body']);
        [$r, $b] = $pantau($t1, $latBerjalan);
        cek('Pemantauan Latihan yang sedang diulang: "Sedang Mengerjakan", nilai terbaik 100', ($b[$psA]['status'] ?? '') === 'Sedang Mengerjakan' && $b[$psA]['nilai'] === 100
            && ($r['json']['data']['ringkasan']['sedang'] ?? 0) === 1, $r['body']);
        [$r, $b] = $pantau($admin, $kuisBerjalan);
        cek('Pemantauan Kuis (admin): nilai 33 dari percobaan yang diakhiri otomatis', ($b[$psA]['status'] ?? '') === 'Sudah Mengerjakan' && $b[$psA]['nilai'] === 33, $r['body']);
        cek('Pemantauan: pengajar lain → 403; peserta → 403; admin id tidak ada → 404', $kirim($t2, 'GET', "/evaluasi/{$prBerjalan}/pemantauan")['status'] === 403
            && $kirim($pa, 'GET', "/evaluasi/{$prBerjalan}/pemantauan")['status'] === 403 && $kirim($admin, 'GET', "/evaluasi/{$tidakAda}/pemantauan")['status'] === 404);
        // Peserta baru mulai TO lalu waktunya habis → pemantauan mengakhiri & menilai otomatis
        $psC = $peserta('c', $k1);
        $pcC = $masuk('uji-ev-ps-c');
        $p = $pc($kirim($pcC, 'POST', "/evaluasi/{$toPTS}/mulai"));
        $kirim($pcC, 'PUT', "/percobaan/{$p['id']}/jawaban", ['soalId' => $p['soal'][0]['soalId'], 'opsiId' => $kunciOpsi($p['soal'][0]['soalId'])]);
        [$r, $b] = $pantau($t1, $toPTS);
        $sebelumHabis = $b[$psC]['status'] ?? '';
        $q('UPDATE percobaan SET mulai = mulai - INTERVAL 91 MINUTE WHERE id = ?', [$p['id']]);
        [$r, $b] = $pantau($t1, $toPTS);
        cek('Pemantauan TO: "Sedang Mengerjakan" → setelah waktu habis diakhiri otomatis "Sudah Mengerjakan" (1/12 → 8)', $sebelumHabis === 'Sedang Mengerjakan'
            && ($b[$psC]['status'] ?? '') === 'Sudah Mengerjakan' && $b[$psC]['nilai'] === 8 && ($b[$psA]['nilai'] ?? null) === 0, $r['body']);
        // Peserta pindah kelas: tetap tampil di pemantauan kelas lama (pindahKelas), nilai tetap milik kelas lama
        $r = $kirim($admin, 'PUT', "/peserta/{$psB}", ['nama' => 'UJI Siswa b', 'email' => 'siswa-ev-b@uji.invalid', 'kelasId' => $k1, 'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $idPreK2 = (int) $satu("SELECT id FROM evaluasi WHERE kelas_id = ? AND jenis = 'pretest' AND deleted_at IS NULL", [$k2]);
        [$r2, $b] = $pantau($t2, $idPreK2);
        cek('Peserta B pindah ke kelas 1: pemantauan pretest kelas 2 tetap memuat B (pindahKelas, nilai tetap); terdaftar kelas 2 = 0', $r['status'] === 200
            && ($b[$psB]['pindahKelas'] ?? false) === true && $b[$psB]['status'] === 'Sudah Mengerjakan' && ($r2['json']['data']['ringkasan']['terdaftar'] ?? -1) === 0
            && (int) $satu('SELECT kelas_id FROM percobaan WHERE evaluasi_id = ? AND peserta_id = ?', [$idPreK2, $psB]) === $k2, $r2['body']);
        [$r, $b] = $pantau($t1, $prBerjalan);
        cek('Di kelas baru B tampil "Belum Mengerjakan"; B kini tidak dapat membuka evaluasi kelas lama (403)', ($b[$psB]['status'] ?? '') === 'Belum Mengerjakan'
            && $kirim($pb, 'GET', "/evaluasi/{$idPreK2}")['status'] === 403, $r['body']);
    }

    // =====================================================================
    if ($jalan('X', 'Pengerjaan bersamaan (paralel, Apache)')) {
        if ($urlApache === null) {
            echo "  [LEWAT] memerlukan --url Apache (server PHP bawaan melayani request satu per satu)\n";
            $dilewati++;
        } elseif (!$toPTS || !isset($akt['ordering'])) {
            throw new RuntimeException('Bagian X memerlukan data bagian T & A.');
        } else {
            $psD = $peserta('d', $k1);
            // Sesi berbeda untuk peserta yang sama (PHP mengunci file session per sesi → beda sesi = benar-benar paralel)
            $sesi = array_map(fn () => $masuk('uji-ev-ps-d'), range(1, 8));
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
            // 8 × mulai TO bersamaan → tepat satu percobaan
            $h = $paralel(array_map(fn ($k) => [$k, 'POST', "/evaluasi/{$toPTS}/mulai", null], $sesi));
            $id = array_unique(array_map(fn ($x) => (int) ($x[1]['data']['percobaan']['id'] ?? 0), $h));
            cek('8 × "mulai" TO bersamaan (peserta sama): satu 201, sisanya 200 dengan percobaan yang sama; 1 baris percobaan & 12 baris jawaban',
                count(array_filter($h, fn ($x) => $x[0] === 201)) === 1 && count(array_filter($h, fn ($x) => $x[0] === 200)) === 7 && count($id) === 1
                && (int) $satu('SELECT COUNT(*) FROM percobaan WHERE evaluasi_id = ? AND peserta_id = ?', [$toPTS, $psD]) === 1
                && (int) $satu('SELECT COUNT(*) FROM jawaban_peserta jp JOIN percobaan p ON p.id = jp.percobaan_id WHERE p.evaluasi_id = ? AND p.peserta_id = ?', [$toPTS, $psD]) === 12,
                $ringkas($h));
            $pcD = (int) reset($id);
            $soalD = $h[0][1]['data']['percobaan']['soal'] ?? [];
            // 8 × simpan jawaban berbeda bersamaan → tidak ada galat, baris jawaban tetap 12
            $h = $paralel(array_map(fn ($i) => [$sesi[$i], 'PUT', "/percobaan/{$pcD}/jawaban", ['soalId' => $soalD[$i]['soalId'], 'opsiId' => $kunciOpsi($soalD[$i]['soalId'])]], range(0, 7)));
            cek('8 × simpan jawaban bersamaan → semua 200; 8 soal terjawab, baris jawaban tetap 12', count(array_filter($h, fn ($x) => $x[0] === 200)) === 8
                && (int) $satu('SELECT COUNT(*) FROM jawaban_peserta WHERE percobaan_id = ? AND opsi_id IS NOT NULL', [$pcD]) === 8
                && (int) $satu('SELECT COUNT(*) FROM jawaban_peserta WHERE percobaan_id = ?', [$pcD]) === 12, $ringkas($h));
            // 8 × kirim bersamaan → dinilai sekali, semua mendapat hasil yang sama
            $h = $paralel(array_map(fn ($k) => [$k, 'POST', "/percobaan/{$pcD}/selesai", null], $sesi));
            $skor = array_unique(array_map(fn ($x) => $x[1]['data']['percobaan']['hasil']['skor'] ?? -1, $h));
            cek('8 × "kirim" bersamaan → semua 200, skor sama (8/12 → 67), percobaan Selesai satu kali', count(array_filter($h, fn ($x) => $x[0] === 200)) === 8
                && $skor === [67] && $satu('SELECT status FROM percobaan WHERE id = ?', [$pcD]) === 'Selesai', $ringkas($h) . ' skor ' . implode(',', $skor));
            $h = $paralel(array_map(fn ($k) => [$k, 'POST', "/evaluasi/{$toPTS}/mulai", null], $sesi));
            cek('8 × "mulai" lagi setelah selesai (TO sekali kerja) → semua 409, tidak ada percobaan kedua', count(array_filter($h, fn ($x) => $x[0] === 409)) === 8
                && (int) $satu('SELECT COUNT(*) FROM percobaan WHERE evaluasi_id = ? AND peserta_id = ?', [$toPTS, $psD]) === 1, $ringkas($h));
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
    cek('Data uji dihapus; jumlah baris tabel terkait kembali seperti sebelum uji', $hitung() === $sebelum, "{$dihapus} baris");
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
if ($dilewati) {
    echo "\nCatatan: {$dilewati} bagian DILEWATI (bukan lulus).\n";
}
selesaiUji();
