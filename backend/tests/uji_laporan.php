<?php
/**
 * Uji API Milestone 7 — Rekap nilai & dashboard:
 *   R perhitungan rekap (komponen, nilai dasar, nilai akhir, pembulatan, ringkasan) · F filter & urutan · A hak akses
 *   S Nilai Saya (peserta) · D dashboard Admin/Pengajar/Peserta · H item dihapus tidak dihitung + data historis tetap
 *   P pindah kelas · X data kosong, konsistensi API = view, paritas pembulatan dengan fungsi frontend (Node.js), keamanan parameter
 *
 * Jalankan:
 *   C:\xampp\php\php.exe backend\tests\uji_laporan.php
 *   C:\xampp\php\php.exe backend\tests\uji_laporan.php --url=http://localhost/dellearn/backend/public
 *
 * Uji paritas pembulatan memerlukan Node.js (menjalankan bulatkan() & hitungNilaiAkhir() asli dari assets/js/script.js);
 * tanpa Node.js uji itu DILEWATI. Bagian H & P mengubah data, jadi bagian dijalankan berurutan (tidak ada --bagian).
 * DATA UJI SEMENTARA: data berpenanda ("UJI …", "@uji.invalid") beserta tugas, pengumpulan, evaluasi, percobaan, nilai dasar,
 * modul & berkasnya DIHAPUS PERMANEN di akhir (blok finally). Data lain tidak disentuh.
 */

declare(strict_types=1);

require __DIR__ . '/_klien.php';
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/Services/RekapService.php';

use DelLearn\Services\RekapService;

date_default_timezone_set(dellearn_config()['APP_TIMEZONE']);

$pdo = db();
$q = function (string $sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
};
$satu = fn (string $sql, array $p = []) => $q($sql, $p)->fetchColumn();
$urlApache = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--url=')) {
        $urlApache = rtrim(substr($a, 6), '/');
    }
}
$dilewati = 0;
$bagian = fn (string $b, string $judul) => print("== {$b}. {$judul} ==\n");
$folderStorage = (function () {
    $c = (string) dellearn_config()['STORAGE_PATH'];
    return rtrim(preg_match('#^([A-Za-z]:)?[\\\\/]#', $c) ? $c : realpath(__DIR__ . '/..') . '/' . trim($c, '/\\'), '/\\');
})();

/** Hapus permanen data uji (urutan mengikuti FK) + isi berkas uji di disk. */
$bersihkan = function () use ($q, $folderStorage): int {
    $kelasUji = "SELECT id FROM kelas WHERE nama LIKE 'UJI %'";
    $evUji = "SELECT id FROM evaluasi WHERE kelas_id IN ({$kelasUji})";
    $psUji = "SELECT id FROM peserta WHERE email LIKE '%@uji.invalid'";
    $userUji = "SELECT id FROM users WHERE email LIKE '%@uji.invalid'";
    $pcUji = "SELECT id FROM percobaan WHERE evaluasi_id IN ({$evUji}) OR peserta_id IN ({$psUji})";
    $tgUji = "SELECT id FROM tugas WHERE kelas_id IN ({$kelasUji})";
    $pkUji = "SELECT id FROM pengumpulan_tugas WHERE tugas_id IN ({$tgUji}) OR peserta_id IN ({$psUji})";
    $n = 0;
    $n += $q("DELETE FROM jawaban_aktivitas WHERE percobaan_id IN ({$pcUji})")->rowCount();
    $n += $q("DELETE FROM jawaban_peserta WHERE percobaan_id IN ({$pcUji})")->rowCount();
    $n += $q("DELETE FROM percobaan WHERE id IN (SELECT id FROM ({$pcUji}) x)")->rowCount();
    $n += $q("DELETE FROM penilaian_tugas WHERE pengumpulan_id IN ({$pkUji})")->rowCount();
    $n += $q("DELETE FROM pengumpulan_tugas WHERE id IN (SELECT id FROM ({$pkUji}) x)")->rowCount();
    $n += $q("DELETE FROM tugas WHERE kelas_id IN ({$kelasUji})")->rowCount();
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
    $n += $q("DELETE FROM nilai WHERE peserta_id IN ({$psUji}) OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM kelas_peserta WHERE peserta_id IN ({$psUji}) OR kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM pertemuan WHERE kelas_id IN ({$kelasUji})")->rowCount();
    $n += $q("DELETE FROM peserta WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM kelas WHERE nama LIKE 'UJI %'")->rowCount();
    $n += $q("DELETE FROM pengajar WHERE email LIKE '%@uji.invalid'")->rowCount();
    $n += $q("DELETE FROM users WHERE email LIKE '%@uji.invalid'")->rowCount();
    return $n;
};
$tabel = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'modul', 'modul_file', 'progres_modul', 'berkas', 'evaluasi',
    'tryout', 'soal', 'opsi_jawaban', 'evaluasi_soal', 'percobaan', 'jawaban_peserta', 'tugas', 'pengumpulan_tugas', 'penilaian_tugas', 'nilai'];
$hitung = fn () => array_map(fn ($t) => (int) $satu("SELECT COUNT(*) FROM `{$t}`"), array_combine($tabel, $tabel));
$hitungFile = fn () => is_dir($folderStorage) ? iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folderStorage, FilesystemIterator::SKIP_DOTS))) : 0;

$sisa = $bersihkan();
if ($sisa) {
    echo "Catatan: {$sisa} baris data uji lama dibersihkan lebih dulu.\n";
}
$sebelum = $hitung();
$fileSebelum = $hitungFile();
$pdo->exec('SET SESSION group_concat_max_len = 4294967295');
$hashBank = fn () => (string) $satu('SELECT SHA2(GROUP_CONCAT(CONCAT_WS("|", s.id, s.teks, s.pembahasan, s.deleted_at, o.id, o.teks, o.is_benar) ORDER BY s.id, o.id SEPARATOR "#"), 256)
    FROM soal s JOIN opsi_jawaban o ON o.soal_id = s.id WHERE s.kelas_id IS NULL');
$bankSebelum = $hashBank();
[$url, $server] = siapkanServer($argv, 8098);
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
$data = fn (array $r) => $r['json']['data'] ?? [];
$err = fn (array $r, string $f) => $r['json']['errors'][$f] ?? null;
$pengajar = function (string $kode, string $gelar = '', int $mapelId = 1) use ($q, $pdo, $akun): int {
    $q('INSERT INTO pengajar (kode, nama, gelar, email, mata_pelajaran_id) VALUES (?, ?, ?, ?, ?)', ["UJI-{$kode}", "UJI Pengajar {$kode}", $gelar, strtolower($kode) . '@uji.invalid', $mapelId]);
    $id = (int) $pdo->lastInsertId();
    $q('UPDATE pengajar SET user_id = ? WHERE id = ?', [$akun('uji-lp-' . strtolower($kode), 'pengajar'), $id]);
    return $id;
};
$hari = fn (int $n) => (new DateTimeImmutable('today'))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d');
$tidakAda = 2_000_000_000;
$sama = fn ($a, $b) => $a === null ? $b === null : ($b !== null && abs((float) $a - (float) $b) < 1e-9);
$baris = fn (array $r) => $r['json']['data']['baris'] ?? [];
$perPeserta = function (array $r) use ($baris): array {
    $h = [];
    foreach ($baris($r) as $b) {
        $h[$b['peserta']['id']] = $b;
    }
    return $h;
};

try {
    // =========================================================== persiapan
    $akun('uji-lp-admin', 'admin');
    $admin = $masuk('uji-lp-admin');
    $tamu = new KlienUji($url);
    $pg1 = $pengajar('L1', 'S.Pd.');
    $pg2 = $pengajar('L2');
    $pg3 = $pengajar('L3');
    $pg4 = $pengajar('L4', '', 3);   // IPA
    $kelas = function (?int $pg,string $nama, string $mapel = 'Matematika') use ($kirim, $admin): int {
        $r = $kirim($admin, 'POST', '/kelas', ['nama' => $nama, 'mapel' => $mapel, 'tingkat' => 'SMP Kelas 8', 'pengajarId' => $pg, 'kapasitas' => 20, 'status' => 'Aktif']);
        $id = (int) ($r['json']['data']['kelas']['id'] ?? 0);
        if (!$id) {
            throw new RuntimeException("Persiapan kelas {$nama} gagal: {$r['status']} {$r['body']}");
        }
        return $id;
    };
    $k1 = $kelas($pg1, 'UJI Kelas Laporan 1');
    $k2 = $kelas($pg1, 'UJI Kelas Laporan 2');
    $k3 = $kelas($pg2, 'UJI Kelas Laporan 3');
    $k4 = $kelas($pg4, 'UJI Kelas Laporan IPA', 'IPA');
    $k5 = $kelas($pg1, 'UJI Kelas Laporan Kosong');
    $pertemuan = function (int $k, int $nomor, int $geser) use ($kirim, $admin, $hari): int {
        $r = $kirim($admin, 'POST', "/kelas/{$k}/pertemuan", ['nomor' => $nomor, 'judul' => "UJI Topik {$nomor}", 'tanggal' => $hari($geser), 'status' => 'Belum Dimulai', 'komponen' => []]);
        return (int) ($r['json']['data']['pertemuan']['id'] ?? 0);
    };
    $p11 = $pertemuan($k1, 1, -1);    // Berjalan
    $p12 = $pertemuan($k1, 2, 5);     // Belum Dimulai
    $p21 = $pertemuan($k2, 1, 3);     // Belum Dimulai
    $p31 = $pertemuan($k3, 1, -1);
    $nis = [];
    $peserta = function (string $kode, string $nama, ?int $kelasId) use ($kirim, $admin, $akun, $q, &$nis): int {
        $r = $kirim($admin, 'POST', '/peserta', ['nama' => $nama, 'email' => "siswa-lp-{$kode}@uji.invalid", 'kelasId' => $kelasId, 'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
        $id = (int) ($r['json']['data']['peserta']['id'] ?? 0);
        if (!$id) {
            throw new RuntimeException("Persiapan peserta {$kode} gagal: {$r['status']} {$r['body']}");
        }
        $nis[$id] = $r['json']['data']['peserta']['nis'];
        $q('UPDATE peserta SET user_id = ? WHERE id = ?', [$akun("uji-lp-ps-{$kode}", 'peserta'), $id]);
        return $id;
    };
    $psA = $peserta('a', 'UJI Siswa Alfa', $k1);
    $psB = $peserta('b', 'UJI Siswa Bravo', $k1);
    $psC = $peserta('c', 'UJI Siswa Charlie', $k1);
    $psE = $peserta('e', 'UJI Siswa Echo', $k1);
    $psF = $peserta('f', 'UJI Siswa Foxtrot', $k2);
    $psD = $peserta('d', 'UJI Siswa Delta', $k3);
    $psG = $peserta('g', 'UJI Siswa Golf', $k4);
    $psN = $peserta('n', 'UJI Siswa November', null);
    if (!$p11 || !$p12 || !$p21 || !$p31) {
        throw new RuntimeException('Persiapan pertemuan gagal.');
    }
    $t1 = $masuk('uji-lp-l1');
    $t2 = $masuk('uji-lp-l2');
    $t3 = $masuk('uji-lp-l3');
    $pa = $masuk('uji-lp-ps-a');
    $pb = $masuk('uji-lp-ps-b');
    $pd = $masuk('uji-lp-ps-d');
    $pn = $masuk('uji-lp-ps-n');

    // Nilai dasar (tabel nilai): A sebagian ditimpa hasil nyata, B hanya nilai dasar, F/D/G lengkap
    $dasar = fn (int $ps, int $k, ?float $t, ?float $ku, ?float $pts, ?float $pas) => $q('INSERT INTO nilai (peserta_id, kelas_id, nilai_tugas, nilai_kuis, nilai_pts, nilai_pas, sumber) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$ps, $k, $t, $ku, $pts, $pas, 'manual']);
    $dasar($psA, $k1, 80, 70, 60, 50);
    $dasar($psB, $k1, 85, 90, 80, 75);
    $dasar($psF, $k2, 90, 90, 90, 90);
    $dasar($psD, $k3, 70, 70, 70, 70);
    $dasar($psG, $k4, 75, 75, 75, 75);

    // Tugas lewat API (M6): A mengumpulkan 3 tugas, dua dinilai (85 & 90), satu belum dinilai
    $tugas = function (string $judul) use ($kirim, $t1, $k1, $p11, $hari): int {
        $r = $kirim($t1, 'POST', '/tugas', ['kelasId' => $k1, 'pertemuanId' => $p11, 'judul' => $judul, 'deskripsi' => 'Deskripsi tugas uji laporan.',
            'soal' => 'Kerjakan soal berikut dengan runtut.', 'metode' => 'ketik', 'deadline' => $hari(6) . 'T23:59', 'status' => 'Aktif']);
        return (int) ($r['json']['data']['tugas']['id'] ?? 0);
    };
    $tg1 = $tugas('UJI Tugas Laporan 1');
    $tg2 = $tugas('UJI Tugas Laporan 2');
    $tg3 = $tugas('UJI Tugas Laporan 3');
    $pk = [];
    foreach ([$tg1, $tg2, $tg3] as $tg) {
        $r = $kirim($pa, 'POST', "/tugas/{$tg}/kumpul", ['metode' => 'ketik', 'teks' => 'Jawaban uji laporan yang cukup panjang.']);
        $pk[$tg] = (int) ($r['json']['data']['pengumpulan']['id'] ?? 0);
    }
    $n1 = $kirim($t1, 'PUT', "/pengumpulan/{$pk[$tg1]}/nilai", ['nilai' => 85, 'catatan' => 'Cukup baik.'])['status'];
    $n2 = $kirim($t1, 'PUT', "/pengumpulan/{$pk[$tg2]}/nilai", ['nilai' => 90, 'catatan' => ''])['status'];
    if (!$tg1 || !$tg2 || !$tg3 || in_array(0, $pk, true) || $n1 !== 200 || $n2 !== 200) {
        throw new RuntimeException('Persiapan tugas gagal.');
    }

    // Kuis & TO lewat API (Draft), hasil pengerjaan disisipkan langsung (skor sudah dinilai server di M5)
    $kuis = function (string $judul) use ($kirim, $t1, $k1, $p11): int {
        $r = $kirim($t1, 'POST', '/evaluasi', ['jenis' => 'kuis', 'kelasId' => $k1, 'pertemuanId' => $p11, 'judul' => $judul, 'deskripsi' => 'Kuis uji',
            'jumlahSoal' => 3, 'durasi' => 10, 'status' => 'Draft']);
        return (int) ($r['json']['data']['evaluasi']['id'] ?? 0);
    };
    $kuA = $kuis('UJI Kuis Laporan A');
    $kuB = $kuis('UJI Kuis Laporan B');
    $to = function (string $jenis, int $kelasId, int $geser, string $judul) use ($kirim, $admin, $hari): int {
        $r = $kirim($admin, 'POST', '/tryout', ['jenis' => $jenis, 'kelasId' => $kelasId, 'judul' => $judul, 'tanggal' => $hari($geser), 'waktu' => '08:00',
            'durasi' => 90, 'jumlahSoal' => 30, 'status' => 'Draft']);
        return (int) ($r['json']['data']['tryout']['id'] ?? 0);
    };
    $toPts1 = $to('PTS', $k1, 30, 'UJI TO PTS Laporan 1');
    $toPts2 = $to('PTS', $k2, 10, 'UJI TO PTS Laporan 2');
    if (!$kuA || !$kuB || !$toPts1 || !$toPts2) {
        throw new RuntimeException('Persiapan kuis/TO gagal.');
    }
    $q("UPDATE evaluasi SET status = 'Terjadwal' WHERE id = ?", [$toPts1]);   // TO terlihat peserta (status Terjadwal)
    // Database yang sudah berisi data (mis. hasil migrasi) bisa punya TO PTS belum Selesai yang lebih awal dari
    // fixture ini. Supaya pemeriksaan "TO mendatang = TO PTS Laporan 2" tetap bermakna tanpa menyentuh data lain,
    // tanggal TO milik uji ini sendiri dimajukan ke 1 hari sebelum TO PTS belum-Selesai paling awal yang ada.
    $awalLain = $satu("SELECT MIN(t.tanggal) FROM tryout t JOIN evaluasi e ON e.id = t.evaluasi_id
        WHERE t.jenis = 'PTS' AND e.status <> 'Selesai' AND e.deleted_at IS NULL AND t.evaluasi_id NOT IN (?, ?)", [$toPts1, $toPts2]);
    if ($awalLain !== null && $awalLain !== false && (string) $awalLain <= $hari(10)) {
        $q('UPDATE tryout SET tanggal = ? WHERE evaluasi_id = ?', [(new DateTimeImmutable((string) $awalLain))->modify('-1 day')->format('Y-m-d'), $toPts2]);
    }
    $hasilKerja = fn (int $ev, int $ps, int $k, int $skor, int $jamLalu) => $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai, selesai, skor)
        VALUES (?, ?, ?, 1, 'Selesai', NOW() - INTERVAL ? HOUR, NOW() - INTERVAL ? HOUR, ?)", [$ev, $ps, $k, $jamLalu + 1, $jamLalu, $skor]);
    $hasilKerja($kuA, $psA, $k1, 70, 3);
    $hasilKerja($kuB, $psA, $k1, 81, 1);
    $hasilKerja($toPts1, $psA, $k1, 64, 2);
    $hasilKerja($kuA, $psE, $k1, 95, 4);
    $q("INSERT INTO percobaan (evaluasi_id, peserta_id, kelas_id, percobaan_ke, status, mulai) VALUES (?, ?, ?, 1, 'Sedang dikerjakan', NOW())", [$kuB, $psE, $k1]);

    // Modul Aktif di Pertemuan 1 kelas 1 (untuk progres & dashboard)
    $r = $kirim($t1, 'POST', '/modul', ['kelasId' => $k1, 'pertemuanId' => $p11, 'judul' => 'UJI Modul Laporan', 'deskripsi' => 'Deskripsi modul untuk pengujian.',
        'format' => 'Tulis Materi', 'isi' => '## Tujuan\nMateri uji yang cukup panjang untuk lolos.', 'contoh' => 'Contoh singkat.', 'rangkuman' => 'Rangkuman singkat.', 'status' => 'Aktif']);
    $modul = (int) ($r['json']['data']['modul']['id'] ?? 0);
    if (!$modul) {
        throw new RuntimeException("Persiapan modul gagal: {$r['status']} {$r['body']}");
    }

    // =====================================================================
    $bagian('R', 'Perhitungan rekap: komponen, nilai dasar, nilai akhir, pembulatan, ringkasan');
    $r = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}");
    $per = $perPeserta($r);
    $a = $per[$psA] ?? [];
    cek('Rekap kelas → 200; baris = semua peserta aktif kelas (urut ID peserta); bobot 20/20/30/30', $r['status'] === 200
        && array_column(array_column($baris($r), 'peserta'), 'id') === [$psA, $psB, $psC, $psE] && $data($r)['bobot'] === ['tugas' => 20, 'kuis' => 20, 'pts' => 30, 'pas' => 30], $r['body']);
    cek('Tugas = Math.round(rata-rata tugas DINILAI) = round(87,5) = 88 (tugas yang belum dinilai tidak ikut)', ($a['nilai']['tugas'] ?? null) === 88);
    cek('Kuis = Math.round(rata-rata skor kuis Selesai) = round(75,5) = 76', ($a['nilai']['kuis'] ?? null) === 76);
    cek('TO PTS = skor TO = 64; TO PAS tanpa hasil → nilai dasar 50', ($a['nilai']['pts'] ?? null) === 64 && ($a['nilai']['pas'] ?? null) === 50);
    cek('Sumber per komponen: hasil/hasil/hasil/awal; lengkap', ($a['nilai']['sumber'] ?? null) === ['tugas' => 'hasil', 'kuis' => 'hasil', 'pts' => 'hasil', 'pas' => 'awal']
        && $a['nilai']['lengkap'] === true);
    cek('Nilai akhir = 88×20% + 76×20% + 64×30% + 50×30% = 67,0; status Lengkap', $sama($a['akhir'] ?? null, 67.0) && $a['status'] === 'Lengkap', json_encode($a));
    $b = $per[$psB] ?? [];
    cek('Hanya nilai dasar → dipakai apa adanya (sumber awal); akhir 85×0,2 + 90×0,2 + 80×0,3 + 75×0,3 = 81,5', ($b['nilai']['tugas'] ?? null) === 85
        && $b['nilai']['sumber'] === ['tugas' => 'awal', 'kuis' => 'awal', 'pts' => 'awal', 'pas' => 'awal'] && $sama($b['akhir'], 81.5));
    $c = $per[$psC] ?? [];
    cek('Belum ada nilai sama sekali → nilai null, akhir null, "Belum dinilai"', array_key_exists('nilai', $c) && $c['nilai'] === null && $c['akhir'] === null
        && $c['status'] === 'Belum dinilai');
    $e = $per[$psE] ?? [];
    cek('Sebagian komponen (hanya kuis 95; percobaan yang sedang dikerjakan tidak dihitung) → "Belum lengkap", akhir null',
        ($e['nilai']['kuis'] ?? null) === 95 && $e['nilai']['tugas'] === null && $e['nilai']['sumber']['tugas'] === null && $e['nilai']['lengkap'] === false
        && $e['akhir'] === null && $e['status'] === 'Belum lengkap', json_encode($e));
    $rk = $data($r)['ringkasan'] ?? [];
    cek('Ringkasan: jumlah 4, dinilai 2 (hanya baris lengkap), belum 2', ($rk['jumlah'] ?? 0) === 4 && $rk['dinilai'] === 2 && $rk['belumDinilai'] === 2);
    cek('Rata-rata per komponen dari baris lengkap (1 desimal): 86,5 / 83 / 72 / 62,5', $sama($rk['rataRata']['tugas'], 86.5) && $sama($rk['rataRata']['kuis'], 83)
        && $sama($rk['rataRata']['pts'], 72) && $sama($rk['rataRata']['pas'], 62.5), json_encode($rk));
    cek('Rata-rata nilai akhir (67 + 81,5) / 2 = 74,25 → 74,3 (Math.round, setengah ke atas)', $sama($rk['rataRata']['akhir'], 74.3));
    cek('Tertinggi Bravo 81,5; terendah Alfa 67,0 (beserta NIS)', ($rk['tertinggi']['pesertaId'] ?? 0) === $psB && $sama($rk['tertinggi']['akhir'], 81.5)
        && $rk['tertinggi']['nis'] === $nis[$psB] && ($rk['terendah']['pesertaId'] ?? 0) === $psA && $sama($rk['terendah']['akhir'], 67.0));
    cek('Identitas baris: NIS, kelas, mapel, pengajar', ($a['peserta']['nis'] ?? '') === $nis[$psA] && $a['kelas'] === ['id' => $k1, 'nama' => 'UJI Kelas Laporan 1',
        'mapel' => 'Matematika', 'pengajar' => 'UJI Pengajar L1']);
    $v = $q('SELECT nilai_tugas, nilai_kuis, nilai_pts, nilai_pas FROM v_rekap_nilai WHERE peserta_id = ? AND kelas_id = ?', [$psA, $k1])->fetch();
    cek('Komponen API = v_rekap_nilai (satu sumber rumus)', (float) $v['nilai_tugas'] === 88.0 && (float) $v['nilai_kuis'] === 76.0 && (float) $v['nilai_pts'] === 64.0
        && (float) $v['nilai_pas'] === 50.0);
    cek('Tidak ada nilai ganda: tiap peserta satu baris per kelas aktifnya', count($baris($r)) === count(array_unique(array_column(array_column($baris($r), 'peserta'), 'id'))));

    // =====================================================================
    $bagian('F', 'Filter & urutan');
    $r = $kirim($admin, 'GET', '/rekap-nilai');
    $uji = array_values(array_filter($baris($r), fn ($x) => str_starts_with($x['kelas']['nama'], 'UJI ')));
    cek('Admin tanpa filter: semua kelas (7 peserta uji: kelas 1 ×4, kelas 2, 3, IPA); peserta tanpa kelas tidak tampil', $r['status'] === 200 && count($uji) === 7
        && !in_array($psN, array_column(array_column($uji, 'peserta'), 'id'), true));
    $ids = array_column(array_column($baris($r), 'peserta'), 'id');
    $urut = $ids;
    sort($urut);
    cek('Urutan baris = ID peserta naik (sama dengan getAllPeserta())', $ids === $urut);
    $r = $kirim($admin, 'GET', '/rekap-nilai?mapel=IPA');
    cek('Filter mapel IPA → hanya kelas IPA', array_column(array_column(array_filter($baris($r), fn ($x) => str_starts_with($x['kelas']['nama'], 'UJI ')), 'peserta'), 'id') === [$psG]);
    $r = $kirim($admin, 'GET', '/rekap-nilai?mapel=Matematika');
    cek('Filter mapel Matematika tidak memuat kelas IPA', !in_array($psG, array_column(array_column($baris($r), 'peserta'), 'id'), true) && count($baris($r)) >= 6);
    cek('Cari nama tanpa beda huruf besar/kecil ("aLFa") → Alfa', array_column(array_column($baris($kirim($admin, 'GET', '/rekap-nilai?cari=aLFa')), 'peserta'), 'id') === [$psA]);
    cek('Cari NIS → peserta pemilik NIS', array_column(array_column($baris($kirim($admin, 'GET', '/rekap-nilai?cari=' . $nis[$psB])), 'peserta'), 'id') === [$psB]);
    cek('Filter gabungan kelas + cari', array_column(array_column($baris($kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}&cari=echo")), 'peserta'), 'id') === [$psE]);
    $r = $kirim($admin, 'GET', '/rekap-nilai?cari=' . rawurlencode('tidak-ada-yang-cocok'));
    cek('Tidak ada yang cocok → baris [], ringkasan nol & null', $r['status'] === 200 && $baris($r) === [] && $data($r)['ringkasan']['jumlah'] === 0
        && $data($r)['ringkasan']['rataRata']['akhir'] === null && $data($r)['ringkasan']['tertinggi'] === null);
    cek('Ringkasan mengikuti filter (kelas 1 + cari "bravo" → rata-rata akhir = 81,5)', $sama($data($kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}&cari=bravo"))['ringkasan']['rataRata']['akhir'] ?? null, 81.5));
    $r1 = $kirim($admin, 'GET', '/rekap-nilai?kelasId=abc');
    $r2 = $kirim($admin, 'GET', '/rekap-nilai?kelasId=-1');
    $r3 = $kirim($admin, 'GET', '/rekap-nilai?mapel=' . str_repeat('m', 101));
    $r4 = $kirim($admin, 'GET', '/rekap-nilai?kelasId=' . rawurlencode('1 OR 1=1'));
    cek('Parameter tidak valid → 422 berformat baku (kelasId bukan angka/negatif/injeksi, mapel > 100)', $r1['status'] === 422 && $err($r1, 'kelasId') === 'Filter tidak valid.'
        && $r2['status'] === 422 && $r3['status'] === 422 && $err($r3, 'mapel') !== null && $r4['status'] === 422 && formatGagal($r1));
    $r = $kirim($admin, 'GET', '/rekap-nilai?cari=' . rawurlencode("' OR 1=1 -- "));
    cek('Teks cari berisi SQL tidak berpengaruh (200, baris [])', $r['status'] === 200 && $baris($r) === []);
    cek('Admin: kelas tidak ada → 404', $kirim($admin, 'GET', "/rekap-nilai?kelasId={$tidakAda}")['status'] === 404);

    // =====================================================================
    $bagian('A', 'Hak akses rekap & Nilai Saya');
    $r = $kirim($t1, 'GET', '/rekap-nilai');
    $kelasT1 = array_unique(array_column(array_column($baris($r), 'kelas'), 'id'));
    sort($kelasT1);
    cek('Pengajar tanpa filter: hanya kelas yang diampu (kelas 1 & 2), bukan kelas 3/IPA', $r['status'] === 200 && $kelasT1 === [$k1, $k2]);
    cek('Pengajar memfilter kelas yang tidak diampu → 403; kelas tidak ada → 403', $kirim($t1, 'GET', "/rekap-nilai?kelasId={$k3}")['status'] === 403
        && $kirim($t1, 'GET', "/rekap-nilai?kelasId={$tidakAda}")['status'] === 403);
    $r = $kirim($t2, 'GET', '/rekap-nilai');
    cek('Pengajar lain hanya melihat kelasnya (Delta), tidak ada data kelas 1', array_column(array_column($baris($r), 'peserta'), 'id') === [$psD] && !str_contains($r['body'], 'Alfa'));
    cek('Pengajar tanpa kelas → baris [] (bukan semua data)', $baris($kirim($t3, 'GET', '/rekap-nilai')) === []);
    cek('Peserta tidak dapat membuka rekap kelas (403)', $kirim($pa, 'GET', '/rekap-nilai')['status'] === 403 && $kirim($pa, 'GET', "/rekap-nilai?kelasId={$k1}")['status'] === 403);
    cek('Tanpa login: rekap, Nilai Saya, dashboard → 401', $tamu->kirim('GET', '/rekap-nilai')['status'] === 401 && $tamu->kirim('GET', '/nilai-saya')['status'] === 401
        && $tamu->kirim('GET', '/dashboard')['status'] === 401);
    cek('Admin/Pengajar tidak memakai /nilai-saya (403)', $kirim($admin, 'GET', '/nilai-saya')['status'] === 403 && $kirim($t1, 'GET', '/nilai-saya')['status'] === 403);
    $r = $kirim($admin, 'POST', '/rekap-nilai', []);
    cek('Metode selain GET ditolak (rute hanya baca)', in_array($r['status'], [404, 405], true) && formatGagal($r), (string) $r['status']);

    // =====================================================================
    $bagian('S', 'Nilai Saya (peserta)');
    $r = $kirim($pa, 'GET', '/nilai-saya');
    $s = $data($r);
    cek('Nilai Saya = baris rekapnya sendiri (komponen, sumber, akhir 67,0)', $r['status'] === 200 && ($s['nilai']['tugas'] ?? null) === 88 && $s['nilai']['pas'] === 50
        && $s['nilai']['sumber']['pas'] === 'awal' && $sama($s['akhir'], 67.0) && $s['status'] === 'Lengkap' && $s['kelas']['id'] === $k1 && $s['peserta']['id'] === $psA, $r['body']);
    cek('Jumlah hasil per komponen: tugas 2, kuis 2, PTS 1, PAS 0', ($s['jumlahHasil'] ?? null) === ['tugas' => 2, 'kuis' => 2, 'pts' => 1, 'pas' => 0]);
    $rw = $s['riwayat'] ?? [];
    cek('Riwayat: tugas dinilai (dengan catatan), kuis & TO selesai; terbaru dulu; tugas belum dinilai tidak ikut', count($rw) === 5
        && array_column($rw, 'jenis') === ['tugas', 'tugas', 'kuis', 'to', 'kuis'] && $rw[3]['jenisTO'] === 'PTS'
        && in_array('Cukup baik.', array_column($rw, 'catatan'), true) && !in_array($tg3, array_column(array_filter($rw, fn ($x) => $x['jenis'] === 'tugas'), 'itemId'), true), json_encode($rw));
    cek('Privasi: Nilai Saya tidak memuat data peserta lain', !str_contains($r['body'], 'Bravo') && !str_contains($r['body'], 'Echo') && !str_contains($r['body'], (string) $nis[$psB]));
    $r = $kirim($pn, 'GET', '/nilai-saya');
    cek('Peserta tanpa kelas → kelas null, nilai null, riwayat [] (keadaan kosong)', $r['status'] === 200 && $data($r)['kelas'] === null && $data($r)['nilai'] === null
        && $data($r)['riwayat'] === [] && $data($r)['status'] === 'Belum dinilai');

    // =====================================================================
    $bagian('D', 'Dashboard Admin, Pengajar, Peserta');
    $r = $kirim($admin, 'GET', '/dashboard');
    $d = $data($r);
    $kl = $data($kirim($admin, 'GET', '/kelas'))['kelas'] ?? [];
    $pgList = $data($kirim($admin, 'GET', '/pengajar'))['pengajar'] ?? [];
    $aktifPg = array_values(array_filter($pgList, fn ($p) => $p['status'] === 'Aktif'));
    $pengampu = array_filter(array_column($kl, 'pengajarId'));
    $totalPs = array_sum(array_column($kl, 'peserta'));
    $totalKap = array_sum(array_column($kl, 'kapasitas'));
    $st = $d['statistik'] ?? [];
    cek('Admin: statistik kelas = getKelasStats() dari daftar kelas (total, aktif, peserta, kapasitas, persen, rata-rata)', $r['status'] === 200 && $d['role'] === 'admin'
        && $st['totalKelas'] === count($kl) && $st['kelasAktif'] === count(array_filter($kl, fn ($k) => $k['status'] === 'Aktif'))
        && $st['totalPeserta'] === $totalPs && $st['totalKapasitas'] === $totalKap
        && $sama($st['persenKapasitas'], RekapService::bulatkan($totalPs / $totalKap * 100)) && $sama($st['rataPeserta'], RekapService::bulatkan($totalPs / count($kl))), json_encode($st));
    cek('Admin: pengajar aktif, belum ditugaskan, rasio peserta per pengajar', $st['pengajarAktif'] === count($aktifPg)
        && $st['belumDitugaskan'] === count(array_filter($aktifPg, fn ($p) => !in_array($p['id'], $pengampu, true)))
        && $sama($st['rasioPeserta'], RekapService::mathRound($totalPs / count($aktifPg))) && in_array(8, $st['tingkat'], true));
    $toList = $data($kirim($admin, 'GET', '/tryout?jenis=PTS'))['tryout'] ?? [];
    $belumPts = array_values(array_filter($toList, fn ($t) => $t['status'] !== 'Selesai'));
    usort($belumPts, fn ($x, $y) => [$x['tanggal'] . ' ' . $x['waktu'], $x['id']] <=> [$y['tanggal'] . ' ' . $y['waktu'], $y['id']]);
    $toPts = array_values(array_filter($d['toMendatang'] ?? [], fn ($x) => $x['to']['jenis'] === 'PTS'))[0] ?? null;
    cek('Admin: TO mendatang PTS = TO terdekat yang belum Selesai (+ jumlah TO lain)', $toPts !== null && $toPts['to']['id'] === $belumPts[0]['id'] && $toPts['lain'] === count($belumPts) - 1
        && $toPts['to']['id'] === $toPts2 && $toPts['kelas']['nama'] === 'UJI Kelas Laporan 2', json_encode($d['toMendatang'] ?? null));
    $modulAdmin = $data($kirim($admin, 'GET', '/modul'))['modul'] ?? [];
    cek('Admin: distribusi modul (total, aktif, draft, kelas dengan modul aktif)', ($d['modul']['total'] ?? -1) === count($modulAdmin)
        && $d['modul']['aktif'] === count(array_filter($modulAdmin, fn ($m) => $m['status'] === 'Aktif')) && $d['modul']['totalKelas'] === count($kl) && $d['modul']['kelasAktif'] >= 1);
    cek('Admin: daftar kelas untuk tabel & grafik = GET /kelas', ($d['kelas'] ?? null) === $kl);

    $r = $kirim($t1, 'GET', '/dashboard');
    $d = $data($r);
    $tugasT1 = $data($kirim($t1, 'GET', '/tugas'))['tugas'] ?? [];
    $kuisT1 = $data($kirim($t1, 'GET', '/evaluasi?jenis=kuis'))['evaluasi'] ?? [];
    cek('Pengajar: statistik kelas yang diampu (kelas 3, peserta, modul, tugas, kuis)', $r['status'] === 200 && $d['role'] === 'pengajar'
        && $d['statistik'] === ['kelas' => 3, 'kelasAktif' => 3, 'peserta' => 5, 'modul' => 1, 'modulAktif' => 1, 'tugas' => count($tugasT1), 'kuis' => count($kuisT1)]
        && count($tugasT1) === 3 && count($kuisT1) === 2 && $d['pengajar']['nama'] === 'UJI Pengajar L1' && $d['pengajar']['mapel'] === 'Matematika', json_encode($d['statistik'] ?? null));
    $kartu = array_column($d['kelas'] ?? [], null, 'id');
    cek('Pengajar: kartu kelas (peserta, pertemuan & yang selesai, jadwal TO PTS/PAS)', ($kartu[$k1]['peserta'] ?? 0) === 4 && $kartu[$k1]['pertemuan'] === 2
        && $kartu[$k1]['pertemuanSelesai'] === 0 && ($kartu[$k1]['to']['PTS']['id'] ?? 0) === $toPts1 && $kartu[$k1]['to']['PTS']['status'] === 'Terjadwal'
        && $kartu[$k1]['to']['PAS'] === null && ($kartu[$k2]['to']['PTS']['status'] ?? '') === 'Draft');
    cek('Pengajar: pertemuan mendatang (belum selesai) urut tanggal: K1-P1, K2-P1, K1-P2', array_column($d['pertemuanMendatang'] ?? [], 'id') === [$p11, $p21, $p12]
        && $d['pertemuanMendatang'][0]['komponenTotal'] === 5);
    $akt = array_column($d['aktivitas'] ?? [], null, 'jenis');
    cek('Pengajar: aktivitas terbaru (modul, tugas & kuis terbaru — termasuk Draft untuk pengajar)', ($akt['tugas']['id'] ?? 0) === $tg3 && ($akt['kuis']['id'] ?? 0) === $kuB
        && ($akt['modul']['id'] ?? 0) === $modul && !isset($akt['pertemuan']), json_encode($d['aktivitas'] ?? null));
    $r = $kirim($t2, 'GET', '/dashboard');
    cek('Pengajar lain: hanya kelasnya; tidak ada data kelas 1', $r['status'] === 200 && array_column($data($r)['kelas'], 'id') === [$k3] && !str_contains($r['body'], 'UJI Kelas Laporan 1')
        && !str_contains($r['body'], 'UJI Tugas Laporan'));
    $r = $kirim($t3, 'GET', '/dashboard');
    cek('Pengajar tanpa kelas: statistik nol, daftar kosong', $data($r)['statistik'] === ['kelas' => 0, 'kelasAktif' => 0, 'peserta' => 0, 'modul' => 0, 'modulAktif' => 0, 'tugas' => 0, 'kuis' => 0]
        && $data($r)['kelas'] === [] && $data($r)['pertemuanMendatang'] === [] && $data($r)['aktivitas'] === []);

    $r = $kirim($pa, 'GET', '/dashboard');
    $d = $data($r);
    cek('Peserta: kelas & pengajar (nama + gelar)', $r['status'] === 200 && $d['role'] === 'peserta' && $d['kelas'] === ['id' => $k1, 'nama' => 'UJI Kelas Laporan 1',
        'mapel' => 'Matematika', 'pengajar' => 'UJI Pengajar L1, S.Pd.'] && $d['peserta']['nis'] === $nis[$psA], $r['body']);
    cek('Peserta: progres = item tuntas / semua item (modul belum, 3 tugas dikumpulkan; kuis Draft tidak dihitung) = 3/4 = 75%',
        ($d['progres'] ?? null) === ['total' => 4, 'selesai' => 3, 'persen' => 75] && $d['statistik']['progres'] === 75);
    cek('Peserta: lanjutkan belajar = Pertemuan 1 "Sedang dipelajari", berikutnya modul', ($d['lanjut']['pertemuan']['id'] ?? 0) === $p11
        && $d['lanjut']['status'] === 'Sedang dipelajari' && ($d['lanjut']['berikut']['jenis'] ?? '') === 'modul' && $d['lanjut']['berikut']['id'] === $modul);
    cek('Peserta: statistik modul 0/1, kuis 0/0, nilai akhir 67,0 (= rekap)', $d['statistik']['modul'] === ['selesai' => 0, 'total' => 1]
        && $d['statistik']['kuis'] === ['selesai' => 0, 'total' => 0] && $sama($d['statistik']['nilaiAkhir'], 67.0) && $d['statistik']['statusNilai'] === 'Lengkap');
    cek('Peserta: kartu TO PTS (Terjadwal, sudah dikerjakan: Selesai, skor 64); PAS belum dijadwalkan (null)', ($d['to']['PTS']['to']['id'] ?? 0) === $toPts1
        && $d['to']['PTS']['status'] === 'Selesai' && $d['to']['PTS']['skor'] === 64 && $d['to']['PAS'] === null);
    cek('Peserta: riwayat 5 terbaru (3 tugas dikumpulkan, lalu kuis B, TO)', array_column($d['riwayat'] ?? [], 'jenis') === ['tugas', 'tugas', 'tugas', 'kuis', 'to']
        && $d['riwayat'][3]['itemId'] === $kuB && $d['riwayat'][3]['nilai'] === 81 && $d['terbaruKelas'] === [], json_encode($d['riwayat'] ?? null));
    cek('Privasi dashboard peserta: tidak ada data peserta lain', !str_contains($r['body'], 'Bravo') && !str_contains($r['body'], 'Echo'));
    $r = $kirim($pd, 'GET', '/dashboard');
    cek('Peserta kelas lain: kelasnya sendiri; tanpa riwayat → aktivitas terbaru kelas', $data($r)['kelas']['id'] === $k3 && $data($r)['riwayat'] === []
        && !str_contains($r['body'], 'UJI Kelas Laporan 1') && is_array($data($r)['terbaruKelas']));
    $r = $kirim($pn, 'GET', '/dashboard');
    cek('Peserta tanpa kelas: keadaan kosong (kelas null, tanpa data belajar)', $r['status'] === 200 && $data($r)['kelas'] === null && !array_key_exists('progres', $data($r))
        && $data($r)['peserta']['id'] === $psN);

    // =====================================================================
    $bagian('H', 'Item dihapus tidak dihitung; data historis tetap');
    $histSebelum = [(int) $satu('SELECT COUNT(*) FROM pengumpulan_tugas WHERE peserta_id = ?', [$psA]), (int) $satu('SELECT COUNT(*) FROM penilaian_tugas pn JOIN pengumpulan_tugas pt ON pt.id = pn.pengumpulan_id WHERE pt.peserta_id = ?', [$psA]),
        (int) $satu('SELECT COUNT(*) FROM percobaan WHERE peserta_id = ?', [$psA])];
    $h1 = $kirim($t1, 'DELETE', "/tugas/{$tg1}")['status'];
    $r = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}");
    cek('Tugas bernilai 85 dihapus → komponen tugas = 90 (hanya tugas tersisa)', $h1 === 200 && ($perPeserta($r)[$psA]['nilai']['tugas'] ?? null) === 90);
    $h2 = $kirim($t1, 'DELETE', "/evaluasi/{$kuB}")['status'];
    $r = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}");
    cek('Kuis bernilai 81 dihapus → komponen kuis = 70', $h2 === 200 && ($perPeserta($r)[$psA]['nilai']['kuis'] ?? null) === 70);
    $h3 = $kirim($admin, 'DELETE', "/tryout/{$toPts1}")['status'];
    $r = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}");
    $a = $perPeserta($r)[$psA] ?? [];
    cek('TO dihapus → PTS kembali ke nilai dasar 60 (sumber awal); akhir 90×0,2 + 70×0,2 + 60×0,3 + 50×0,3 = 65,0', $h3 === 200 && ($a['nilai']['pts'] ?? null) === 60
        && $a['nilai']['sumber']['pts'] === 'awal' && $sama($a['akhir'], 65.0), json_encode($a));
    $v = $q('SELECT nilai_tugas, nilai_kuis, nilai_pts, nilai_akhir FROM v_rekap_nilai WHERE peserta_id = ? AND kelas_id = ?', [$psA, $k1])->fetch();
    cek('v_rekap_nilai juga tidak menghitung item terhapus (90 / 70 / 60, akhir 65,0)', (float) $v['nilai_tugas'] === 90.0 && (float) $v['nilai_kuis'] === 70.0
        && (float) $v['nilai_pts'] === 60.0 && (float) $v['nilai_akhir'] === 65.0);
    $histSesudah = [(int) $satu('SELECT COUNT(*) FROM pengumpulan_tugas WHERE peserta_id = ?', [$psA]), (int) $satu('SELECT COUNT(*) FROM penilaian_tugas pn JOIN pengumpulan_tugas pt ON pt.id = pn.pengumpulan_id WHERE pt.peserta_id = ?', [$psA]),
        (int) $satu('SELECT COUNT(*) FROM percobaan WHERE peserta_id = ?', [$psA])];
    cek('Data historis tetap tersimpan (pengumpulan 3, penilaian 2, percobaan 3 — tidak ada yang dihapus permanen)', $histSebelum === $histSesudah && $histSesudah === [3, 2, 3]
        && (int) $satu('SELECT COUNT(*) FROM tugas WHERE id = ? AND deleted_at IS NOT NULL', [$tg1]) === 1, json_encode([$histSebelum, $histSesudah]));
    $s = $data($kirim($pa, 'GET', '/nilai-saya'));
    cek('Nilai Saya ikut: riwayat tanpa item terhapus; jumlah hasil 1/1/0/0', array_column($s['riwayat'], 'jenis') === ['tugas', 'kuis'] && $s['jumlahHasil'] === ['tugas' => 1, 'kuis' => 1, 'pts' => 0, 'pas' => 0]
        && $sama($s['akhir'], 65.0));
    $d = $data($kirim($pa, 'GET', '/dashboard'));
    cek('Dashboard peserta ikut: riwayat tanpa item terhapus; nilai akhir 65,0; kartu TO PTS hilang', !in_array($kuB, array_column($d['riwayat'], 'itemId'), true)
        && !in_array($tg1, array_column(array_filter($d['riwayat'], fn ($x) => $x['jenis'] === 'tugas'), 'itemId'), true) && $sama($d['statistik']['nilaiAkhir'], 65.0) && $d['to']['PTS'] === null);
    $e = $perPeserta($r)[$psE] ?? [];
    cek('Peserta lain tidak terpengaruh (Echo tetap kuis 95)', ($e['nilai']['kuis'] ?? null) === 95);

    // =====================================================================
    $bagian('P', 'Pindah kelas');
    $r = $kirim($admin, 'PUT', "/peserta/{$psB}", ['nama' => 'UJI Siswa Bravo', 'email' => 'siswa-lp-b@uji.invalid', 'kelasId' => $k2, 'status' => 'Aktif', 'sekolah' => '', 'gender' => '']);
    $r1 = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k1}");
    $r2 = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k2}");
    cek('Peserta pindah: tidak lagi di rekap kelas lama; di kelas baru tanpa nilai (nilai lama milik kelas lama, tetap tersimpan)', $r['status'] === 200
        && !isset($perPeserta($r1)[$psB]) && array_key_exists($psB, $perPeserta($r2)) && $perPeserta($r2)[$psB]['nilai'] === null
        && (int) $satu('SELECT COUNT(*) FROM nilai WHERE peserta_id = ? AND kelas_id = ?', [$psB, $k1]) === 1, $r['body']);
    cek('Ringkasan kelas lama dihitung ulang (dinilai 1 → rata-rata akhir 65,0)', $data($r1)['ringkasan']['dinilai'] === 1 && $sama($data($r1)['ringkasan']['rataRata']['akhir'], 65.0));
    $s = $data($kirim($pb, 'GET', '/nilai-saya'));
    cek('Nilai Saya peserta yang pindah: kelas baru, belum dinilai', $s['kelas']['id'] === $k2 && $s['nilai'] === null && $s['status'] === 'Belum dinilai');

    // =====================================================================
    $bagian('X', 'Data kosong, konsistensi API = view, paritas pembulatan dengan frontend');
    $r = $kirim($admin, 'GET', "/rekap-nilai?kelasId={$k5}");
    cek('Kelas tanpa peserta → baris [], ringkasan nol/null', $r['status'] === 200 && $baris($r) === [] && $data($r)['ringkasan'] === ['jumlah' => 0, 'dinilai' => 0, 'belumDinilai' => 0,
        'rataRata' => ['tugas' => null, 'kuis' => null, 'pts' => null, 'pas' => null, 'akhir' => null], 'tertinggi' => null, 'terendah' => null]);
    $r = $kirim($admin, 'GET', '/rekap-nilai');
    $cocok = true;
    $info = '';
    foreach ($baris($r) as $x) {
        $v = $q('SELECT nilai_tugas, nilai_kuis, nilai_pts, nilai_pas FROM v_rekap_nilai WHERE peserta_id = ? AND kelas_id = ?', [$x['peserta']['id'], $x['kelas']['id']])->fetch();
        foreach (['tugas', 'kuis', 'pts', 'pas'] as $k) {
            $api = $x['nilai'][$k] ?? null;
            $db = $v["nilai_{$k}"];
            if (!($db === null ? $api === null : $sama($api, $db))) {
                $cocok = false;
                $info .= "{$x['peserta']['id']}:{$k} ";
            }
        }
    }
    cek('Semua baris: komponen API = v_rekap_nilai', $cocok && $baris($r) !== [], $info);
    cek('Bank soal tidak berubah (hash sama)', $hashBank() === $bankSebelum);

    // Paritas pembulatan: bulatkan() & hitungNilaiAkhir() ASLI dari script.js (Node.js) vs RekapService
    $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
    $node = $node !== '' ? strtok($node, "\r\n") : '';
    if ($node === '') {
        echo "  [LEWAT] paritas pembulatan: Node.js tidak tersedia\n";
        $dilewati++;
    } else {
        $js = (string) file_get_contents(__DIR__ . '/../../assets/js/script.js');
        $ambil = function (string $pola) use ($js): string {
            return preg_match($pola, $js, $m) ? $m[0] : '';
        };
        $kode = $ambil('/const BOBOT_NILAI = \{[^}]*\};/') . "\n" . $ambil('/function bulatkan\(angka, digit = 1\) \{.*?\n\}/s') . "\n"
            . $ambil('/function hitungNilaiAkhir\(nilai\) \{.*?\n\}/s');
        mt_srand(20261210);
        $kasus = [];
        for ($i = 0; $i < 400; $i++) {
            $n = [];
            foreach (['tugas', 'kuis', 'pts', 'pas'] as $k) {
                // campuran bilangan bulat (hasil) & DECIMAL(5,2) nilai dasar — termasuk nilai batas .x5
                $n[$k] = $i % 2 ? mt_rand(0, 100) : mt_rand(0, 10000) / 100;
            }
            $kasus[] = $n;
        }
        $kasus[] = ['tugas' => 81.25, 'kuis' => 80, 'pts' => 80.75, 'pas' => 80];   // 80,475 → batas pembulatan
        $berkasJs = sys_get_temp_dir() . '/dellearn-paritas-' . bin2hex(random_bytes(4)) . '.js';
        file_put_contents($berkasJs, $kode . "\nconst kasus = " . json_encode($kasus) . ";\n"
            . "const akhir = kasus.map(hitungNilaiAkhir);\n"
            . "const rata = bulatkan(akhir.reduce((s, x) => s + x, 0) / akhir.length);\n"
            . "const rataTugas = bulatkan(kasus.reduce((s, n) => s + n.tugas, 0) / kasus.length);\n"
            . "console.log(JSON.stringify({ akhir, rata, rataTugas, persen: bulatkan((7 / 9) * 100, 0) }));\n");
        $keluar = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($berkasJs)), true);
        @unlink($berkasJs);
        $php = array_map([RekapService::class, 'nilaiAkhir'], $kasus);
        $beda = [];
        foreach ($php as $i => $x) {
            if (!is_array($keluar) || (float) $keluar['akhir'][$i] !== $x) {
                $beda[] = $i;
            }
        }
        $ringkas = RekapService::ringkasan(array_map(fn ($n, $x) => ['peserta' => ['id' => 0, 'nama' => '', 'nis' => ''], 'kelas' => ['id' => 0],
            'nilai' => $n, 'akhir' => $x], $kasus, $php));
        cek('Paritas: nilai akhir 401 kasus (termasuk batas .x5) identik dengan hitungNilaiAkhir() frontend', is_array($keluar) && $kode !== '' && $beda === [],
            'beda: ' . implode(',', array_slice($beda, 0, 10)));
        cek('Paritas: rata-rata ringkasan & persen identik dengan bulatkan() frontend', is_array($keluar) && (float) $keluar['rata'] === $ringkas['rataRata']['akhir']
            && (float) $keluar['rataTugas'] === $ringkas['rataRata']['tugas'] && (float) $keluar['persen'] === RekapService::bulatkan(7 / 9 * 100, 0));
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
    cek('Bank soal tetap utuh & storage kembali seperti semula', $hashBank() === $bankSebelum && $hitungFile() === $fileSebelum);
    echo '  file session uji dihapus: ' . bersihkanSesiUji() . "\n";
}
if ($dilewati) {
    echo "\nCatatan: {$dilewati} uji DILEWATI (bukan lulus).\n";
}
selesaiUji();
