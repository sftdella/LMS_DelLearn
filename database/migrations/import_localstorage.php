<?php
/**
 * DelLearn — impor data lama (localStorage + IndexedDB) ke dellearn_db.
 *
 * Masukan: file hasil tools/lengkapi-ekspor.js (format "dellearn-ekspor-lengkap").
 *
 * Pemakaian (dari folder project):
 *   C:\xampp\php\php.exe database\migrations\import_localstorage.php <ekspor-lengkap.json> [--laporan=<file.json>]   ← DRY-RUN
 *   C:\xampp\php\php.exe database\migrations\import_localstorage.php <ekspor-lengkap.json> --execute               ← DIKUNCI
 *
 * DRY-RUN (satu-satunya mode yang aktif, M8 Tahap 6): TIDAK ADA INSERT/UPDATE/DELETE. Koneksi dibuat READ ONLY
 *           (SET SESSION TRANSACTION READ ONLY; penulisan apa pun akan ditolak MariaDB). Setiap baris yang akan
 *           disimpan disimulasikan di memori oleh SimulasiDb (simulasi_db.php) terhadap struktur database yang
 *           sebenarnya: kolom, tipe, CHECK, kolom generated, UNIQUE, FOREIGN KEY, trigger. Tidak ada file ditulis.
 *           Di akhir dicetak penghitung perintah sesi MariaDB (Com_insert, Com_update, …) sebagai bukti.
 * --execute: DINONAKTIFKAN (EKSEKUSI_DIIZINKAN = false). Baru boleh diaktifkan setelah persetujuan eksplisit
 *           pemilik. Bila diaktifkan: hanya bila tabel data dellearn_db masih kosong (selain seed); satu transaksi:
 *           bila ada satu saja kesalahan, SEMUA dibatalkan dan file yang sempat ditulis dihapus kembali.
 * Data di browser tidak pernah diubah oleh skrip ini.
 *
 * Penanda asal (M8 Tahap 6c): kolom `sumber` di kelas, peserta, pengajar, pertemuan, modul, tugas, evaluasi (termasuk
 * kuis & TO), soal, progres_modul, nilai, percobaan, pengumpulan_tugas diisi 'data_awal' (identik dengan data bawaan
 * aplikasi) atau 'migrasi' (data browser lainnya). Soal baru mengikuti asal pemakainya. Data yang kelak dibuat aplikasi
 * memakai DEFAULT 'manual'. Skrip menolak berjalan bila kolom tersebut belum lengkap (perubahan 002), bila file berasal
 * dari ekspor Chrome Default (arsip saja), atau bila ada koleksi lama/asing. Akun login TIDAK pernah dibuat di sini.
 *
 * Persiapan akhir (M8 Tahap 6d, docs/M8-MIGRATION-PREFLIGHT.md):
 *  - --execute hanya menerima file dengan SHA-256 = SHA256_EKSPOR_DISETUJUI, hanya satu proses sekaligus (GET_LOCK),
 *    dan menolak bila folder storage migrasi/ sudah berisi file (migrasi ganda).
 *  - Normalisasi waktu (selesai < mulai → selesai = mulai) harus TEPAT sama dengan NORMALISASI_WAKTU_DISETUJUI.
 *  - Gerbang eksekusi: record dilewati, relasi hilang, file yang dirujuk tidak tersedia, waktu kosong, atau jawaban
 *    yang tidak dapat dipetakan → dry-run tidak lulus dan --execute di-rollback.
 */

declare(strict_types=1);

/** Kunci pengaman migrasi sungguhan. JANGAN diubah tanpa persetujuan eksplisit pemilik proyek. */
const EKSEKUSI_DIIZINKAN = false;

/**
 * SHA-256 file ekspor lengkap Chrome Profile 1 yang sudah diaudit (M8 Tahap 6d, docs/M8-MIGRATION-PREFLIGHT.md):
 * database/migrations/ekspor/dellearn-lengkap-profile1-20261211.json. --execute menolak file lain.
 */
const SHA256_EKSPOR_DISETUJUI = '9d6c01573e0af3b2f49278e6b84b5580345b6af4c472adbf8056b903cb31c399';

/**
 * ID hasil (= percobaan.id) yang disetujui pemilik untuk dinormalisasi `selesai = mulai` karena waktu selesai lebih
 * awal daripada waktu mulai (20 hasil kuis data awal). Catatan bermasalah di luar daftar ini, atau daftar yang tidak
 * terpenuhi tepat, membuat impor DITOLAK (gerbang eksekusi) — aturan tidak disesuaikan diam-diam.
 */
const NORMALISASI_WAKTU_DISETUJUI = [20, 35, 172, 187, 324, 339, 476, 491, 628, 643, 787, 923, 1046, 1061, 1198, 1213, 1350, 1365, 1502, 1517];

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

require __DIR__ . '/../../backend/config/database.php';
require __DIR__ . '/simulasi_db.php';

// ---------------------------------------------------------------- argumen & masukan
$fileMasuk = null;
$execute = false;
$fileLaporan = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--execute') {
        $execute = true;
    } elseif (str_starts_with($arg, '--laporan=')) {
        $fileLaporan = substr($arg, 10);
    } elseif ($fileMasuk === null) {
        $fileMasuk = $arg;
    }
}
if ($execute && !EKSEKUSI_DIIZINKAN) {
    fwrite(STDERR, "DITOLAK: mode --execute dinonaktifkan (EKSEKUSI_DIIZINKAN = false).\n"
        . "Migrasi sungguhan baru boleh dijalankan setelah persetujuan eksplisit pemilik proyek. Jalankan tanpa --execute untuk dry-run.\n");
    exit(4);
}
if ($fileMasuk === null || !is_readable($fileMasuk)) {
    fwrite(STDERR, "Pemakaian: php import_localstorage.php <ekspor-lengkap.json> [--laporan=<file.json>]\n");
    exit(2);
}
$sha256Masuk = hash_file('sha256', $fileMasuk);   // sidik file masukan (file tidak pernah diubah skrip ini)
$data = json_decode((string) file_get_contents($fileMasuk), true);
if (!is_array($data) || ($data['format'] ?? '') !== 'dellearn-ekspor-lengkap') {
    fwrite(STDERR, "File bukan keluaran lengkapi-ekspor.js (format dellearn-ekspor-lengkap). Jalankan alat itu terlebih dahulu.\n");
    exit(2);
}
$K = $data['koleksi'];
$tersimpan = $data['tersimpan'] ?? [];
$rootProject = dirname(__DIR__, 2);
$config = dellearn_config();
// STORAGE_PATH relatif terhadap folder backend/, atau path absolut
$storageDir = preg_match('#^([A-Za-z]:)?[\\\\/]#', $config['STORAGE_PATH'])
    ? rtrim($config['STORAGE_PATH'], '/\\')
    : dirname(__DIR__, 2) . '/backend/' . trim($config['STORAGE_PATH'], '/\\');

// ---------------------------------------------------------------- laporan
$jumlah = [];
$peringatan = [];
$galat = [];
$normalisasiWaktu = [];   // catatan yang waktu selesainya disamakan dengan waktu mulai (dilaporkan per ID)
$statBerkas = ['baris' => 0, 'file_disalin' => 0, 'byte' => 0, 'per_sumber' => []];
function tambah(string $tabel, int $n = 1): void
{
    global $jumlah;
    $jumlah[$tabel] = ($jumlah[$tabel] ?? 0) + $n;
}
function peringatan(string $kategori, string $pesan): void
{
    global $peringatan;
    $peringatan[$kategori][] = $pesan;
}
function galat(string $pesan): void
{
    global $galat;
    $galat[] = $pesan;
}

// ---------------------------------------------------------------- helper DB
$pdo = db();
$sim = null;
if (!$execute) {
    // Dry-run: seluruh sesi hanya-baca. INSERT/UPDATE/DELETE apa pun akan ditolak server (galat 1792).
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
}
$stmtCache = [];
/** INSERT satu baris (prepared statement) — atau simulasinya saat dry-run. Hasil: ID baris. */
function ins(string $tabel, array $baris): int
{
    global $pdo, $stmtCache, $sim;
    if ($sim !== null) {
        $id = $sim->insert($tabel, $baris);
        tambah($tabel);
        return $id;
    }
    $kolom = array_keys($baris);
    $kunci = $tabel . '|' . implode(',', $kolom);
    if (!isset($stmtCache[$kunci])) {
        $sql = sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $tabel, implode('`,`', $kolom), implode(',', array_map(fn ($k) => ':' . $k, $kolom)));
        $stmtCache[$kunci] = $pdo->prepare($sql);
    }
    $stmtCache[$kunci]->execute($baris);
    tambah($tabel);
    $id = (int) $pdo->lastInsertId();
    return $id ?: (int) ($baris['id'] ?? 0);
}
function nilaiSatu(string $sql, array $p = [])
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}

/** "2026-09-05", "2026-09-05T08:00", "2026-09-05T08:00:15" → "Y-m-d H:i:s"; null bila kosong/tidak valid. */
function waktu($teks): ?string
{
    if (!is_string($teks) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?/', $teks, $m)) {
        return null;
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00');
}
function teks($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string) ($v ?? '')));
}
function kosongNull($v): ?string
{
    $t = trim((string) ($v ?? ''));
    return $t === '' ? null : $t;
}

// ---------------------------------------------------------------- pemeriksaan awal
$tabelData = ['users', 'pengajar', 'peserta', 'kelas', 'kelas_peserta', 'pertemuan', 'berkas', 'modul', 'evaluasi', 'percobaan',
    'progres_modul', 'nilai', 'tugas', 'pengumpulan_tugas', 'migrasi_peta_id'];
$terisi = [];
foreach ($tabelData as $t) {
    $n = (int) nilaiSatu("SELECT COUNT(*) FROM `{$t}`");
    if ($n > 0) {
        $terisi[] = "{$t} ({$n})";
    }
}
$soalNonBank = (int) nilaiSatu('SELECT COUNT(*) FROM soal WHERE kelas_id IS NOT NULL OR ref_bank IS NULL');
if ($soalNonBank > 0) {
    $terisi[] = "soal non-bank ({$soalNonBank})";
}
if ($terisi) {
    fwrite(STDERR, "DIBATALKAN: database {$config['DB_NAME']} sudah berisi data (" . implode(', ', $terisi) . ").\n"
        . "Impor hanya untuk database kosong (berisi seed saja) agar tidak ada data ganda atau tertimpa.\n");
    exit(3);
}
if ((int) nilaiSatu('SELECT COUNT(*) FROM mata_pelajaran') < 5) {
    fwrite(STDERR, "DIBATALKAN: seed 001_mata_pelajaran.sql belum dijalankan.\n");
    exit(3);
}
// Kolom penanda asal (perubahan 002, M8 Tahap 6c): harus lengkap SEBELUM impor. Tanpa ini data migrasi akan
// terlanjur bertanda DEFAULT 'manual' → importer menolak (dry-run maupun --execute).
$tabelSumber = ['kelas', 'peserta', 'pengajar', 'pertemuan', 'modul', 'tugas', 'evaluasi', 'soal', 'progres_modul', 'nilai', 'percobaan', 'pengumpulan_tugas'];
$kolomSumber = [];
foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'sumber'") as $r) {
    $kolomSumber[$r['TABLE_NAME']] = $r['COLUMN_TYPE'] === "enum('data_awal','manual','migrasi')" && $r['IS_NULLABLE'] === 'NO'
        && trim((string) $r['COLUMN_DEFAULT'], "'") === 'manual';
}
$kolomKurang = array_values(array_filter($tabelSumber, fn ($t) => empty($kolomSumber[$t])));
if ($kolomKurang) {
    fwrite(STDERR, "DIBATALKAN: kolom sumber ENUM('data_awal','manual','migrasi') NOT NULL DEFAULT 'manual' belum lengkap di: "
        . implode(', ', $kolomKurang) . ".\nJalankan database/perubahan/002_m8_kolom_sumber.sql (sebagai root) terlebih dahulu.\n");
    exit(3);
}
$bankDataAwal = (int) nilaiSatu("SELECT COUNT(*) FROM soal WHERE kelas_id IS NULL AND ref_bank IS NOT NULL AND sumber = 'data_awal'");
$bankSemua = (int) nilaiSatu('SELECT COUNT(*) FROM soal WHERE kelas_id IS NULL AND ref_bank IS NOT NULL');
if ($bankDataAwal !== $bankSemua) {
    fwrite(STDERR, "DIBATALKAN: {$bankDataAwal} dari {$bankSemua} bank soal bertanda data_awal (harus semua). Periksa perubahan 002.\n");
    exit(3);
}
// Sumber migrasi: hanya Chrome Profile 1. Ekspor Chrome Default = arsip backup saja; koleksi lama (kuis.v1, tugas.v1,
// banksoal.v1) tidak pernah ada di `koleksi` (lengkapi-ekspor.js menaruhnya di kunciDiabaikan).
$fileSumber = (string) ($data['sumber']['file'] ?? '');
if (stripos($fileSumber, 'default') !== false || stripos(basename((string) $fileMasuk), 'default') !== false) {
    fwrite(STDERR, "DIBATALKAN: ekspor Chrome Default hanya arsip backup dan tidak dimigrasi (keputusan pemilik).\n");
    exit(3);
}
if ($execute && stripos($fileSumber, 'profile1') === false) {
    fwrite(STDERR, "DIBATALKAN: --execute hanya untuk ekspor Chrome Profile 1 (sumber file: " . ($fileSumber !== '' ? $fileSumber : 'data bawaan') . ").\n");
    exit(3);
}
$eksporDisetujui = hash_equals(SHA256_EKSPOR_DISETUJUI, $sha256Masuk);
if ($execute && !$eksporDisetujui) {
    fwrite(STDERR, "DIBATALKAN: --execute hanya menerima file ekspor Profile 1 yang sudah diaudit (SHA-256 berbeda: {$sha256Masuk}).\n");
    exit(3);
}
// Cegah dua proses impor berjalan bersamaan (kunci tingkat server, lepas otomatis saat koneksi ditutup).
if ((int) nilaiSatu("SELECT GET_LOCK('dellearn_import_localstorage', 0)") !== 1) {
    fwrite(STDERR, "DIBATALKAN: proses impor lain sedang berjalan.\n");
    exit(3);
}
// Sisa file migrasi sebelumnya di storage = tanda migrasi pernah dijalankan (atau gagal dibersihkan) → --execute ditolak.
$folderMigrasi = "{$storageDir}/migrasi";
$sisaFileMigrasi = 0;
if (is_dir($folderMigrasi)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folderMigrasi, FilesystemIterator::SKIP_DOTS)) as $f) {
        $sisaFileMigrasi += (int) $f->isFile();
    }
}
if ($execute && $sisaFileMigrasi > 0) {
    fwrite(STDERR, "DIBATALKAN: folder storage migrasi/ sudah berisi {$sisaFileMigrasi} file (migrasi pernah dijalankan?). Periksa sebelum mengulang.\n");
    exit(3);
}
$koleksiSah = ['kelas', 'peserta', 'pengajar', 'pertemuan', 'modul', 'tugas', 'kuis', 'to', 'nilai', 'evaluasi', 'hasil', 'progresmodul'];
$koleksiAsing = array_values(array_diff(array_keys($K), $koleksiSah));
if ($koleksiAsing) {
    fwrite(STDERR, 'DIBATALKAN: koleksi tidak dikenal / lama di file ekspor: ' . implode(', ', $koleksiAsing) . ".\n");
    exit(3);
}

$mapelId = [];
foreach ($pdo->query('SELECT id, nama FROM mata_pelajaran') as $r) {
    $mapelId[$r['nama']] = (int) $r['id'];
}
$autoIncAwal = [];
if (!$execute) {
    $sim = new SimulasiDb($pdo);
    foreach (['evaluasi', 'soal', 'opsi_jawaban', 'berkas', 'kelas_peserta', 'aktivitas_item'] as $t) {
        $autoIncAwal[$t] = $sim->autoIncSekarang($t);
    }
}

// ---------------------------------------------------------------- statistik per koleksi (laporan dry-run)
$koleksiStat = [];
foreach ($K as $n => $list) {
    $koleksiStat[$n] = ['ditemukan' => count($list), 'dimigrasi' => 0];
}
function berhasil(string $koleksi): void
{
    global $koleksiStat;
    $koleksiStat[$koleksi]['dimigrasi']++;
}
$fileIdbDirujuk = [];

// ---------------------------------------------------------------- penanda sumber 'data_awal' (keputusan pemilik)
// Record ditandai 'data_awal' bila koleksinya tidak tersimpan di browser (aplikasi memakai data bawaan) atau
// isinya SAMA PERSIS dengan data bawaan aplikasi (identikBawaan dari lengkapi-ekspor.js). Selain itu 'migrasi'.
// Hanya kolom `sumber` yang dipengaruhi — isi dan relasi data tidak diubah. File ekspor lama tanpa identikBawaan:
// $cadangan dipakai (nilai: koleksi tersimpan → 'migrasi'; hasil: penanda awal=true).
$identikBawaan = null;
if (isset($data['identikBawaan']) && is_array($data['identikBawaan'])) {
    $identikBawaan = [];
    foreach ($data['identikBawaan'] as $n => $ids) {
        $identikBawaan[$n] = array_fill_keys(array_map('strval', (array) $ids), true);
    }
}
$statSumber = [];   // [tabel][sumber] = jumlah
function sumberData(string $koleksi, $id, bool $cadangan): string
{
    global $identikBawaan, $tersimpan;
    if (empty($tersimpan[$koleksi])) {
        $awal = true;
    } elseif ($identikBawaan !== null) {
        $awal = isset($identikBawaan[$koleksi][(string) $id]);
    } else {
        $awal = $cadangan;
    }
    return $awal ? 'data_awal' : 'migrasi';
}
function catatSumber(string $tabel, string $sumber): void
{
    global $statSumber;
    $statSumber[$tabel][$sumber] = ($statSumber[$tabel][$sumber] ?? 0) + 1;
}
/** Nilai kolom `sumber` record koleksi browser (data_awal / migrasi) + dicatat untuk laporan per tabel. */
function tandai(string $koleksi, string $tabel, $id): string
{
    $s = sumberData($koleksi, $id, false);
    catatSumber($tabel, $s);
    return $s;
}

// ---------------------------------------------------------------- berkas (file)
$filesIdb = [];
foreach (($data['indexedDB']['files'] ?? []) as $f) {
    $filesIdb[(string) $f['id']] = $f;
}
$berkasPerSha = [];
$fileDitulis = [];
const PDF_CONTOH = ['modul-pola-bilangan.pdf', 'modul-greetings-and-vocabulary.pdf', 'modul-sistem-pernapasan.pdf',
    'modul-globalisasi.pdf', 'modul-teks-pidato-persuasif.pdf'];

/** Data URL → [bytes, mime] atau null */
function bacaDataUrl(string $url): ?array
{
    if (!preg_match('/^data:([^;,]*)((?:;[^;,]*)*),(.*)$/s', $url, $m)) {
        return null;
    }
    $isi = stripos($m[2], ';base64') !== false ? base64_decode($m[3], true) : rawurldecode($m[3]);
    return $isi === false ? null : [$isi, $m[1] ?: 'application/octet-stream'];
}

/**
 * Simpan metadata file (+ isi file di folder storage saat --execute). Hasil: id berkas, atau null bila tidak ada file.
 * Isi diambil dari: data URL (localStorage) → IndexedDB (fileId) → PDF contoh di assets/pdf. Bila tidak ada, hanya metadata.
 */
function simpanBerkas($file, string $konteks): ?int
{
    global $filesIdb, $berkasPerSha, $fileDitulis, $execute, $storageDir, $rootProject, $fileIdbDirujuk;
    if (!is_array($file) || empty($file['nama'])) {
        return null;
    }
    $nama = (string) $file['nama'];
    $isi = null;
    $mime = (string) ($file['tipe'] ?? $file['mime'] ?? '');
    $sumber = 'migrasi_metadata';
    $legacyId = null;
    if (!empty($file['data']) && ($d = bacaDataUrl((string) $file['data']))) {
        [$isi, $mimeData] = $d;
        $mime = $mime ?: $mimeData;
        $sumber = 'migrasi_localstorage';
    } elseif (!empty($file['fileId'])) {
        $legacyId = (string) $file['fileId'];
        $fileIdbDirujuk[$legacyId] = true;
        $f = $filesIdb[$legacyId] ?? null;
        if ($f && !empty($f['dataUrl']) && ($d = bacaDataUrl((string) $f['dataUrl']))) {
            [$isi, $mimeData] = $d;
            $mime = $mime ?: ($f['tipe'] ?? '') ?: $mimeData;
            $sumber = 'migrasi_indexeddb';
        } else {
            peringatan('File IndexedDB tidak ada di ekspor', "{$konteks}: {$nama} (fileId {$legacyId}) — hanya metadata yang dimigrasi");
        }
    } elseif (in_array($nama, PDF_CONTOH, true) && is_readable("{$rootProject}/assets/pdf/{$nama}")) {
        $isi = (string) file_get_contents("{$rootProject}/assets/pdf/{$nama}");
        $mime = 'application/pdf';
        $sumber = 'aset_bawaan';
    } else {
        peringatan('File tanpa isi (hanya nama tercatat)', "{$konteks}: {$nama}");
    }

    $sha = $isi !== null ? hash('sha256', $isi) : null;
    if ($sha !== null && isset($berkasPerSha[$sha])) {
        return $berkasPerSha[$sha];   // isi sama → pakai berkas yang sama
    }
    $path = null;
    if ($isi !== null) {
        $ext = strtolower(pathinfo($nama, PATHINFO_EXTENSION)) ?: 'bin';
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
        $path = 'migrasi/' . substr($sha, 0, 2) . "/{$sha}.{$ext}";
        if ($execute) {
            $tujuan = "{$storageDir}/{$path}";
            if (!is_dir(dirname($tujuan)) && !mkdir(dirname($tujuan), 0775, true) && !is_dir(dirname($tujuan))) {
                throw new RuntimeException("Folder penyimpanan tidak dapat dibuat: " . dirname($tujuan));
            }
            if (!file_exists($tujuan)) {
                if (file_put_contents($tujuan, $isi) === false) {
                    throw new RuntimeException("File tidak dapat ditulis: {$tujuan}");
                }
                $fileDitulis[] = $tujuan;
            }
        }
    }
    $id = ins('berkas', [
        'nama_asli'      => mb_substr($nama, 0, 255),
        'path_simpan'    => $path,
        'mime'           => $mime !== '' ? mb_substr($mime, 0, 100) : null,
        'ukuran'         => $isi !== null ? strlen($isi) : max(0, (int) ($file['ukuran'] ?? 0)),
        'sha256'         => $sha,
        'sumber'         => $sumber,
        'legacy_file_id' => $legacyId,
    ]);
    if ($sha !== null) {
        $berkasPerSha[$sha] = $id;
    }
    global $statBerkas;
    $statBerkas['baris']++;
    $statBerkas['per_sumber'][$sumber] = ($statBerkas['per_sumber'][$sumber] ?? 0) + 1;
    if ($path !== null) {
        $statBerkas['file_disalin']++;   // file yang ditulis ke storage saat --execute
        $statBerkas['byte'] += strlen($isi);
    }
    return $id;
}

// ---------------------------------------------------------------- soal
/** Normalisasi soal sama seperti normalisasiSoal() di script.js */
function normalSoal(array $s): array
{
    $tipe = in_array($s['tipe'] ?? '', ['pg', 'bs', 'jodoh'], true) ? $s['tipe'] : 'pg';
    $hasil = ['tipe' => $tipe, 'teks' => trim((string) ($s['teks'] ?? '')), 'pembahasan' => trim((string) ($s['pembahasan'] ?? ''))];
    if ($tipe === 'jodoh') {
        $hasil['kiri'] = array_map(fn ($x) => trim((string) $x), $s['kiri'] ?? []);
        $hasil['opsi'] = array_map(fn ($x) => trim((string) $x), $s['opsi'] ?? []);
        $hasil['kunci'] = array_map('intval', $s['kunci'] ?? []);
    } else {
        $hasil['opsi'] = $tipe === 'bs' ? ['Benar', 'Salah'] : array_map(fn ($x) => trim((string) $x), $s['opsi'] ?? []);
        $hasil['kunci'] = (int) ($s['kunci'] ?? -1);
    }
    $hasil['ref'] = isset($s['ref']) ? (string) $s['ref'] : null;
    return $hasil;
}
/** Hash isi soal — SAMA dengan hashSoal() di database/seeds/tools/generate-bank-soal.js */
function hashSoal(array $s): string
{
    $d = $s['tipe'] === 'jodoh'
        ? [$s['tipe'], $s['teks'], $s['kiri'], $s['opsi'], $s['kunci'], $s['pembahasan']]
        : [$s['tipe'], $s['teks'], $s['opsi'], $s['kunci'], $s['pembahasan']];
    return hash('sha256', json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
}

$soalBankPerHash = [];
foreach ($pdo->query('SELECT id, hash_konten FROM soal WHERE kelas_id IS NULL AND hash_konten IS NOT NULL ORDER BY id') as $r) {
    $soalBankPerHash[$r['hash_konten']] ??= (int) $r['id'];
}
$soalBankPerRef = [];
foreach ($pdo->query('SELECT id, ref_bank FROM soal WHERE kelas_id IS NULL AND ref_bank IS NOT NULL ORDER BY id') as $r) {
    $soalBankPerRef[$r['ref_bank']] ??= (int) $r['id'];
}
$soalBaruPerHash = [];   // "kelasId|hash" → info soal
$statSoal = ['pakai_bank' => 0, 'pakai_ulang' => 0, 'baru' => 0];

/**
 * Soal untuk kelas tertentu. Soal yang isinya identik dengan soal bank dipakai ulang (tidak disalin);
 * soal identik dalam satu kelas juga dipakai ulang. Hasil: ['id', 'tipe', 'kunci', 'opsi' => [idx => opsiId], 'baris' => [idx kiri => opsiId]]
 */
function soalUntuk(array $mentah, int $kelasId, string $konteks, string $sumber): ?array
{
    global $soalBankPerHash, $soalBankPerRef, $soalBaruPerHash, $statSoal, $pdo, $sim;
    $s = normalSoal($mentah);
    $hash = hashSoal($s);
    $len = mb_strlen($s['teks']);
    if ($len < 1 || $len > 1000) {
        galat("{$konteks}: teks soal kosong atau lebih dari 1000 karakter");
        return null;
    }
    $info = ['tipe' => $s['tipe'], 'kunci' => $s['kunci'], 'opsiTeks' => $s['opsi']];
    if (isset($soalBankPerHash[$hash])) {
        $statSoal['pakai_bank']++;
        $info['id'] = $soalBankPerHash[$hash];
    } elseif (isset($soalBaruPerHash["{$kelasId}|{$hash}"])) {
        $statSoal['pakai_ulang']++;
        return $soalBaruPerHash["{$kelasId}|{$hash}"];
    } else {
        $statSoal['baru']++;
        $info['id'] = ins('soal', [
            'tipe'        => $s['tipe'],
            'teks'        => $s['teks'],
            'pembahasan'  => $s['pembahasan'] !== '' ? $s['pembahasan'] : null,
            'kelas_id'    => $kelasId,
            'ref_bank'    => $s['ref'],
            'induk_id'    => $s['ref'] !== null ? ($soalBankPerRef[$s['ref']] ?? null) : null,   // asal soal di bank
            'hash_konten' => $hash,
            'sumber'      => $sumber,   // soal baru mengikuti asal evaluasi/kuis/TO pemakainya yang pertama
        ]);
        catatSumber('soal', $sumber);
        if ($s['tipe'] === 'jodoh') {
            foreach ($s['kiri'] as $p => $kiri) {
                $kanan = $s['opsi'][$s['kunci'][$p] ?? -1] ?? null;
                if ($kanan === null) {
                    galat("{$konteks}: pasangan menjodohkan ke-" . ($p + 1) . ' tidak valid');
                    continue;
                }
                ins('opsi_jawaban', ['soal_id' => $info['id'], 'urutan' => $p + 1, 'teks' => mb_substr($kanan, 0, 300), 'teks_kiri' => mb_substr($kiri, 0, 200), 'is_benar' => 1]);
            }
        } else {
            if (count($s['opsi']) < 2 || $s['kunci'] < 0 || $s['kunci'] >= count($s['opsi'])) {
                galat("{$konteks}: pilihan/kunci soal tidak valid");
            }
            foreach ($s['opsi'] as $u => $teksOpsi) {
                if (mb_strlen($teksOpsi) > 300) {
                    galat("{$konteks}: pilihan jawaban lebih dari 300 karakter");
                }
                ins('opsi_jawaban', ['soal_id' => $info['id'], 'urutan' => $u + 1, 'teks' => $teksOpsi, 'is_benar' => (int) ($u === $s['kunci'])]);
            }
        }
    }
    // ID pilihan per urutan
    $ids = $sim !== null ? $sim->opsiSoal((int) $info['id']) : [];
    if (!$ids) {   // soal bank (sudah ada di database) atau mode --execute
        $st = $pdo->prepare('SELECT id FROM opsi_jawaban WHERE soal_id = ? ORDER BY urutan');
        $st->execute([$info['id']]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    }
    if ($s['tipe'] === 'jodoh') {
        $info['baris'] = array_map('intval', $ids);        // baris ke-p = pasangan kiri ke-p
    } else {
        $info['opsi'] = array_map('intval', $ids);         // indeks pilihan → id opsi
    }
    $soalBaruPerHash["{$kelasId}|{$hash}"] = $info;
    return $info;
}

/** Buat baris jawaban_peserta untuk satu soal. $j = jawaban lama (indeks pilihan / array indeks untuk jodoh). */
function simpanJawabanSoal(int $percobaanId, array $info, int $urutan, $j, bool $dinilai, string $konteks): void
{
    if ($info['tipe'] === 'jodoh') {
        foreach ($info['baris'] as $p => $barisKiri) {
            $pilih = is_array($j) ? ($j[$p] ?? null) : null;
            $opsiId = null;
            if ($pilih !== null) {
                // pilihan kanan ke-c ada di baris pasangan yang kuncinya c
                $r = array_search((int) $pilih, $info['kunci'], true);
                $opsiId = $r === false ? null : ($info['baris'][$r] ?? null);
            }
            ins('jawaban_peserta', ['percobaan_id' => $percobaanId, 'soal_id' => $info['id'], 'urutan' => $urutan,
                'opsi_kiri_id' => $barisKiri, 'opsi_id' => $opsiId, 'is_benar' => $dinilai ? (int) ($opsiId === $barisKiri) : null]);
        }
        return;
    }
    $opsiId = null;
    if ($j !== null && !is_array($j)) {
        $opsiId = $info['opsi'][(int) $j] ?? null;
        if ($opsiId === null) {
            peringatan('Jawaban di luar pilihan', "{$konteks}: soal {$urutan} jawaban {$j} diabaikan");
        }
    }
    ins('jawaban_peserta', ['percobaan_id' => $percobaanId, 'soal_id' => $info['id'], 'urutan' => $urutan, 'opsi_id' => $opsiId,
        'is_benar' => $dinilai ? (int) ($j !== null && !is_array($j) && (int) $j === $info['kunci']) : null]);
}

// =====================================================================
// PROSES (satu transaksi)
// =====================================================================
$sekarang = date('Y-m-d H:i:s');
$pdo->beginTransaction();
try {
    // ---- deteksi duplikat (dilaporkan; constraint unik juga akan menolak) ----
    $dupe = function (array $list, callable $kunci, string $label) {
        $lihat = [];
        foreach ($list as $x) {
            $k = $kunci($x);
            if ($k === '' || $k === null) {
                continue;
            }
            $lihat[$k][] = $x['id'] ?? '?';
        }
        foreach ($lihat as $k => $ids) {
            if (count($ids) > 1) {
                peringatan('Data duplikat', "{$label} \"{$k}\" dipakai ID " . implode(', ', $ids));
            }
        }
    };
    $dupe($K['peserta'], fn ($p) => mb_strtolower(trim((string) ($p['email'] ?? ''))), 'Email peserta');
    $dupe($K['peserta'], fn ($p) => (string) ($p['nis'] ?? ''), 'NIS peserta');
    $dupe($K['pengajar'], fn ($p) => mb_strtolower(trim((string) ($p['email'] ?? ''))), 'Email pengajar');
    $dupe($K['pengajar'], fn ($p) => str_replace(' ', '', (string) ($p['nip'] ?? '')), 'NIP pengajar');
    $dupe($K['kelas'], fn ($k) => mb_strtolower(trim((string) ($k['nama'] ?? ''))), 'Nama kelas');
    $dupe($K['hasil'], fn ($h) => "{$h['pesertaId']}|{$h['jenis']}|{$h['itemId']}", 'Hasil (peserta|jenis|item)');

    // ---- 1. pengajar ----
    $pengajarAda = [];
    foreach ($K['pengajar'] as $p) {
        $mid = $mapelId[$p['mapel'] ?? ''] ?? null;
        if ($mid === null) {
            galat("Pengajar #{$p['id']}: mata pelajaran \"" . ($p['mapel'] ?? '') . '" tidak dikenal');
            continue;
        }
        ins('pengajar', ['id' => (int) $p['id'], 'kode' => $p['kode'] ?? sprintf('PGJ-%03d', $p['id']), 'nama' => teks($p['nama']),
            'gelar' => kosongNull($p['gelar'] ?? null), 'nip' => kosongNull($p['nip'] ?? null), 'email' => mb_strtolower(trim((string) $p['email'])),
            'mata_pelajaran_id' => $mid, 'status' => $p['status'] ?? 'Aktif', 'sumber' => tandai('pengajar', 'pengajar', $p['id'])]);
        $pengajarAda[(int) $p['id']] = teks($p['nama']);
        berhasil('pengajar');
    }

    // ---- 2. kelas ----
    $kelasAda = [];
    foreach ($K['kelas'] as $k) {
        $mid = $mapelId[$k['mapel'] ?? ''] ?? null;
        $tingkat = preg_match('/\d+/', (string) ($k['tingkat'] ?? ''), $m) ? (int) $m[0] : 0;
        $pid = $k['pengajarId'] ?? null;
        if ($pid === null && !empty($k['pengajar'])) {   // data lama: nama pengajar
            $pid = array_search(teks($k['pengajar']), $pengajarAda, true) ?: null;
        }
        if ($pid !== null && !isset($pengajarAda[(int) $pid])) {
            peringatan('Relasi hilang', "Kelas #{$k['id']}: pengajar #{$pid} tidak ada → Belum ditentukan");
            $pid = null;
        }
        if ($mid === null || $tingkat < 7 || $tingkat > 9) {
            galat("Kelas #{$k['id']}: mapel/tingkat tidak valid (" . ($k['mapel'] ?? '') . ' / ' . ($k['tingkat'] ?? '') . ')');
            continue;
        }
        ins('kelas', ['id' => (int) $k['id'], 'kode' => $k['kode'] ?? '', 'nama' => trim((string) $k['nama']), 'mata_pelajaran_id' => $mid,
            'tingkat' => $tingkat, 'keterangan' => kosongNull($k['keterangan'] ?? null), 'pengajar_id' => $pid !== null ? (int) $pid : null,
            'kapasitas' => (int) $k['kapasitas'], 'status' => $k['status'] ?? 'Aktif', 'sumber' => tandai('kelas', 'kelas', $k['id'])]);
        $kelasAda[(int) $k['id']] = true;
        berhasil('kelas');
    }

    // ---- 3. peserta & keanggotaan kelas ----
    $pesertaAda = [];
    $kelasPeserta = [];
    foreach ($K['peserta'] as $p) {
        ins('peserta', ['id' => (int) $p['id'], 'nis' => (string) $p['nis'], 'nama' => teks($p['nama']), 'email' => mb_strtolower(trim((string) $p['email'])),
            'sekolah' => kosongNull($p['sekolah'] ?? null), 'gender' => in_array($p['gender'] ?? '', ['Laki-laki', 'Perempuan'], true) ? $p['gender'] : null,
            'status' => $p['status'] ?? 'Aktif', 'sumber' => tandai('peserta', 'peserta', $p['id'])]);
        $pesertaAda[(int) $p['id']] = true;
        berhasil('peserta');
        $kid = $p['kelasId'] ?? null;
        if ($kid !== null) {
            if (isset($kelasAda[(int) $kid])) {
                ins('kelas_peserta', ['kelas_id' => (int) $kid, 'peserta_id' => (int) $p['id'], 'status' => 'Aktif', 'bergabung_pada' => $sekarang]);
                $kelasPeserta[(int) $p['id']] = (int) $kid;
            } else {
                peringatan('Relasi hilang', "Peserta #{$p['id']}: kelas #{$kid} tidak ada → tanpa kelas");
            }
        }
    }
    foreach (array_count_values($kelasPeserta) as $kid => $n) {
        $kap = (int) (array_values(array_filter($K['kelas'], fn ($k) => (int) $k['id'] === $kid))[0]['kapasitas'] ?? 0);
        if ($kap && $n > $kap) {
            peringatan('Kapasitas terlampaui', "Kelas #{$kid}: {$n} peserta > kapasitas {$kap}");
        }
    }

    // ---- 4. pertemuan ----
    $pertemuanAda = [];
    $komponenSah = ['pretest', 'modul', 'aktivitas', 'latihan', 'kuis'];
    foreach ($K['pertemuan'] as $p) {
        if (!isset($kelasAda[(int) $p['kelasId']])) {
            peringatan('Data yatim (dilewati)', "Pertemuan #{$p['id']}: kelas #{$p['kelasId']} tidak ada");
            continue;
        }
        $tgl = waktu($p['tanggal'] ?? null);
        if ($tgl === null) {
            galat("Pertemuan #{$p['id']}: tanggal tidak valid");
            continue;
        }
        ins('pertemuan', ['id' => (int) $p['id'], 'kelas_id' => (int) $p['kelasId'], 'nomor' => (int) $p['nomor'], 'judul' => teks($p['judul']),
            'tanggal' => substr($tgl, 0, 10), 'status' => $p['status'] ?? 'Belum Dimulai', 'mode_akses' => ($p['modeAkses'] ?? '') === 'manual' ? 'manual' : 'otomatis',
            'komponen_siap' => implode(',', array_values(array_intersect($komponenSah, (array) ($p['komponen'] ?? [])))),
            'sumber' => tandai('pertemuan', 'pertemuan', $p['id'])]);
        $pertemuanAda[(int) $p['id']] = (int) $p['kelasId'];
        berhasil('pertemuan');
    }
    $pertemuanUntuk = function ($pid, int $kelasId, string $konteks) use ($pertemuanAda): ?int {
        if ($pid === null || $pid === '') {
            return null;
        }
        if (($pertemuanAda[(int) $pid] ?? null) !== $kelasId) {
            peringatan('Relasi hilang', "{$konteks}: pertemuan #{$pid} tidak ada / beda kelas → dilepas dari pertemuan");
            return null;
        }
        return (int) $pid;
    };

    // ---- 5. modul + file ----
    $modulAda = [];
    foreach ($K['modul'] as $m) {
        if (!isset($kelasAda[(int) $m['kelasId']])) {
            peringatan('Data yatim (dilewati)', "Modul #{$m['id']}: kelas #{$m['kelasId']} tidak ada");
            continue;
        }
        $id = ins('modul', ['id' => (int) $m['id'], 'kelas_id' => (int) $m['kelasId'], 'pertemuan_id' => $pertemuanUntuk($m['pertemuanId'] ?? null, (int) $m['kelasId'], "Modul #{$m['id']}"),
            'judul' => teks($m['judul']), 'deskripsi' => trim((string) ($m['deskripsi'] ?? '')), 'format' => $m['format'] ?? 'Tulis Materi',
            'isi' => kosongNull($m['isi'] ?? null), 'contoh' => kosongNull($m['contoh'] ?? null), 'rangkuman' => kosongNull($m['rangkuman'] ?? null),
            'status' => $m['status'] ?? 'Draft', 'sumber' => tandai('modul', 'modul', $m['id'])]);
        $modulAda[$id] = true;
        berhasil('modul');
        if (($m['format'] ?? '') === 'Upload PDF' && ($b = simpanBerkas($m['file'] ?? null, "Modul #{$id} (PDF)"))) {
            ins('modul_file', ['modul_id' => $id, 'berkas_id' => $b, 'peran' => 'pdf']);
        }
        if (($m['format'] ?? '') !== 'Upload PDF' && ($b = simpanBerkas($m['gambar'] ?? null, "Modul #{$id} (gambar)"))) {
            ins('modul_file', ['modul_id' => $id, 'berkas_id' => $b, 'peran' => 'gambar', 'keterangan' => kosongNull(mb_substr((string) ($m['gambar']['keterangan'] ?? ''), 0, 150))]);
        }
    }

    // ---- 6. evaluasi: Pretest / Aktivitas / Latihan (ID dipertahankan) ----
    $evaluasiAda = [];      // id → ['kelas' => , 'tipe' => , 'item' => [...], 'kategori' => [...], 'bagian' => [...], 'soal' => [...]]
    foreach ($K['evaluasi'] as $e) {
        $kid = (int) $e['kelasId'];
        $konteks = "Evaluasi #{$e['id']} ({$e['jenis']})";
        if (!isset($kelasAda[$kid])) {
            peringatan('Data yatim (dilewati)', "{$konteks}: kelas #{$kid} tidak ada");
            continue;
        }
        $jenis = $e['jenis'];
        $tipe = $jenis === 'aktivitas' ? ($e['tipe'] ?? 'challenge') : null;
        $konten = (array) ($e['konten'] ?? []);
        $sumberEv = tandai('evaluasi', 'evaluasi', $e['id']);
        $id = ins('evaluasi', ['id' => (int) $e['id'], 'kelas_id' => $kid, 'pertemuan_id' => $pertemuanUntuk($e['pertemuanId'] ?? null, $kid, $konteks),
            'jenis' => $jenis, 'judul' => teks($e['judul']), 'instruksi' => kosongNull($e['instruksi'] ?? null), 'status' => $e['status'] ?? 'Draft',
            'durasi_menit' => $jenis === 'aktivitas' ? 0 : (int) ($e['durasi'] ?? 0), 'target_soal' => $jenis === 'latihan' ? (int) ($e['target'] ?? 10) : ($jenis === 'pretest' ? 5 : null),
            'urutan' => (int) ($e['urutan'] ?? 0), 'aktivitas_tipe' => $tipe,
            'aktivitas_pertanyaan' => $tipe === 'image_selection' ? mb_substr(teks($konten['pertanyaan'] ?? ''), 0, 255) : null,
            'durasi_detik' => $tipe === 'challenge' ? max(30, min(300, (int) ($konten['durasiDetik'] ?? 60))) : null, 'sumber' => $sumberEv]);
        $info = ['kelas' => $kid, 'tipe' => $tipe, 'item' => [], 'kategori' => [], 'bagian' => [], 'soal' => []];
        berhasil('evaluasi');

        // Konten aktivitas bertipe → kategori / butir / opsi
        $butir = function (int $u, array $kolom) use ($id): int {
            return ins('aktivitas_item', ['evaluasi_id' => $id, 'urutan' => $u] + $kolom);
        };
        switch ($tipe) {
            case 'matching':
                foreach (($konten['pasangan'] ?? []) as $i => $p) {
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($p['kiri']), 'teks_pasangan' => teks($p['kanan'])]);
                }
                break;
            case 'drag_drop':
                foreach (($konten['kategori'] ?? []) as $i => $nama) {
                    $info['kategori'][$i] = ins('aktivitas_kategori', ['evaluasi_id' => $id, 'urutan' => $i + 1, 'nama' => teks($nama)]);
                }
                foreach (($konten['item'] ?? []) as $i => $it) {
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($it['teks']), 'kategori_id' => $info['kategori'][(int) $it['kategori']] ?? null]);
                }
                break;
            case 'ordering':
                foreach (($konten['urutan'] ?? []) as $i => $langkah) {
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($langkah)]);
                }
                break;
            case 'true_false':
                foreach (($konten['pernyataan'] ?? []) as $i => $p) {
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($p['teks']), 'kunci_benar' => (int) ($p['benar'] === true || $p['benar'] === 'true'), 'penjelasan' => kosongNull($p['penjelasan'] ?? null)]);
                }
                break;
            case 'image_selection':
                foreach (($konten['pilihan'] ?? []) as $i => $p) {
                    $gambar = (string) ($p['gambar'] ?? '');
                    $berkas = null;
                    if (str_starts_with($gambar, 'data:') || mb_strlen($gambar) > 255) {
                        $berkas = simpanBerkas(['nama' => "aktivitas-{$id}-pilihan-" . ($i + 1) . '.img', 'data' => $gambar], "{$konteks} gambar pilihan " . ($i + 1));
                        $gambar = '';
                    }
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($p['label']), 'gambar' => kosongNull($gambar), 'gambar_berkas_id' => $berkas,
                        'kunci_benar' => (int) ($p['benar'] === true || $p['benar'] === 'true')]);
                }
                break;
            case 'sentence_builder':
                foreach (($konten['kalimat'] ?? []) as $i => $k) {
                    $info['item'][$i] = $butir($i + 1, ['teks' => teks($k['teks'])]);
                    foreach (($k['pengecoh'] ?? []) as $u => $kata) {
                        ins('aktivitas_opsi', ['item_id' => $info['item'][$i], 'jenis' => 'kata_pengecoh', 'urutan' => $u + 1, 'teks' => teks($kata)]);
                    }
                }
                break;
            case 'find_error':
                foreach (($konten['butir'] ?? []) as $i => $b) {
                    $bagian = array_map('teks', (array) ($b['bagian'] ?? []));
                    $info['item'][$i] = $butir($i + 1, ['teks' => mb_substr(implode(' ', $bagian), 0, 255), 'teks_pasangan' => teks($b['koreksi'] ?? ''), 'penjelasan' => kosongNull($b['penjelasan'] ?? null)]);
                    foreach ($bagian as $u => $t) {
                        $info['bagian'][$i][$u] = ins('aktivitas_opsi', ['item_id' => $info['item'][$i], 'jenis' => 'bagian', 'urutan' => $u + 1, 'teks' => $t, 'is_kunci' => (int) ($u === (int) ($b['salah'] ?? -1))]);
                    }
                    foreach (($b['pilihanKoreksi'] ?? []) as $u => $t) {
                        ins('aktivitas_opsi', ['item_id' => $info['item'][$i], 'jenis' => 'koreksi_pengecoh', 'urutan' => $u + 1, 'teks' => teks($t)]);
                    }
                }
                break;
        }
        // Soal (pretest, latihan, Mini Challenge)
        foreach (($tipe === null || $tipe === 'challenge' ? (array) ($e['soal'] ?? []) : []) as $u => $s) {
            $si = soalUntuk($s, $kid, "{$konteks} soal " . ($u + 1), $sumberEv);
            if ($si) {
                ins('evaluasi_soal', ['evaluasi_id' => $id, 'soal_id' => $si['id'], 'urutan' => $u + 1]);
                $info['soal'][$u] = $si;
            }
        }
        $evaluasiAda[$id] = $info;
    }

    // ---- 7. kuis & TO → evaluasi (ID baru, dicatat di migrasi_peta_id) ----
    $petaKuis = [];
    foreach ($K['kuis'] as $k) {
        $kid = (int) $k['kelasId'];
        if (!isset($kelasAda[$kid])) {
            peringatan('Data yatim (dilewati)', "Kuis #{$k['id']}: kelas #{$kid} tidak ada");
            continue;
        }
        $sumberKuis = tandai('kuis', 'evaluasi', $k['id']);
        $id = ins('evaluasi', ['kelas_id' => $kid, 'pertemuan_id' => $pertemuanUntuk($k['pertemuanId'] ?? null, $kid, "Kuis #{$k['id']}"), 'jenis' => 'kuis',
            'judul' => teks($k['judul']), 'deskripsi' => kosongNull($k['deskripsi'] ?? null), 'status' => $k['status'] ?? 'Draft',
            'durasi_menit' => (int) ($k['durasi'] ?? 0), 'target_soal' => (int) ($k['jumlahSoal'] ?? 0) ?: null, 'sumber' => $sumberKuis]);
        ins('migrasi_peta_id', ['koleksi_lama' => 'dellearn.kuis.v2', 'id_lama' => (string) $k['id'], 'tabel_baru' => 'evaluasi', 'id_baru' => $id]);
        $petaKuis[(int) $k['id']] = $id;
        berhasil('kuis');
        $info = ['kelas' => $kid, 'tipe' => null, 'soal' => []];
        foreach ((array) ($k['soal'] ?? []) as $u => $s) {
            if ($si = soalUntuk($s, $kid, "Kuis #{$k['id']} soal " . ($u + 1), $sumberKuis)) {
                ins('evaluasi_soal', ['evaluasi_id' => $id, 'soal_id' => $si['id'], 'urutan' => $u + 1]);
                $info['soal'][$u] = $si;
            }
        }
        $evaluasiAda[$id] = $info;
    }
    $petaTO = [];
    $cakupan = ['PTS' => [1, 6], 'PAS' => [7, 12]];
    foreach ($K['to'] as $t) {
        $kid = (int) $t['kelasId'];
        if (!isset($kelasAda[$kid]) || !isset($cakupan[$t['jenis'] ?? ''])) {
            peringatan('Data yatim (dilewati)', "TO #{$t['id']}: kelas #{$kid} tidak ada atau jenis tidak dikenal");
            continue;
        }
        $sumberTO = tandai('to', 'evaluasi', $t['id']);
        $id = ins('evaluasi', ['kelas_id' => $kid, 'jenis' => 'tryout', 'judul' => teks($t['judul']), 'status' => $t['status'] ?? 'Draft',
            'durasi_menit' => (int) ($t['durasi'] ?? 0), 'target_soal' => (int) ($t['jumlahSoal'] ?? 0) ?: null, 'sumber' => $sumberTO]);
        ins('tryout', ['evaluasi_id' => $id, 'kelas_id' => $kid, 'jenis' => $t['jenis'], 'tanggal' => substr((string) waktu($t['tanggal'] ?? null), 0, 10) ?: substr($sekarang, 0, 10),
            'waktu' => preg_match('/^\d{2}:\d{2}$/', (string) ($t['waktu'] ?? '')) ? $t['waktu'] . ':00' : '00:00:00',
            'dari_pertemuan' => $cakupan[$t['jenis']][0], 'sampai_pertemuan' => $cakupan[$t['jenis']][1]]);
        $otomatis = !is_array($t['soal'] ?? null);
        ins('migrasi_peta_id', ['koleksi_lama' => 'dellearn.to.v1', 'id_lama' => (string) $t['id'], 'tabel_baru' => 'evaluasi', 'id_baru' => $id,
            'catatan' => $otomatis ? 'Soal belum disusun: soal otomatis dari bank dimaterialisasi' : null]);
        $petaTO[(int) $t['id']] = $id;
        berhasil('to');
        $info = ['kelas' => $kid, 'tipe' => null, 'soal' => []];
        foreach ((array) ($otomatis ? ($t['soalOtomatis'] ?? []) : $t['soal']) as $u => $s) {
            if ($si = soalUntuk($s, $kid, "TO #{$t['id']} soal " . ($u + 1), $sumberTO)) {
                ins('evaluasi_soal', ['evaluasi_id' => $id, 'soal_id' => $si['id'], 'urutan' => $u + 1]);
                $info['soal'][$u] = $si;
            }
        }
        $evaluasiAda[$id] = $info;
    }

    // ---- 8. tugas ----
    $tugasAda = [];
    foreach ($K['tugas'] as $t) {
        $kid = (int) $t['kelasId'];
        if (!isset($kelasAda[$kid])) {
            peringatan('Data yatim (dilewati)', "Tugas #{$t['id']}: kelas #{$kid} tidak ada");
            continue;
        }
        $deadline = waktu($t['deadline'] ?? null);
        if ($deadline === null) {
            galat("Tugas #{$t['id']}: deadline tidak valid");
            continue;
        }
        ins('tugas', ['id' => (int) $t['id'], 'kelas_id' => $kid, 'pertemuan_id' => $pertemuanUntuk($t['pertemuanId'] ?? null, $kid, "Tugas #{$t['id']}"),
            'judul' => teks($t['judul']), 'deskripsi' => kosongNull($t['deskripsi'] ?? null), 'soal' => kosongNull($t['soal'] ?? null),
            'file_soal_id' => simpanBerkas($t['fileSoal'] ?? null, "Tugas #{$t['id']} (dokumentasi soal)"),
            'metode' => in_array($t['metode'] ?? '', ['ketik', 'upload', 'keduanya'], true) ? $t['metode'] : 'keduanya',
            'deadline' => $deadline, 'status' => $t['status'] ?? 'Draft', 'sumber' => tandai('tugas', 'tugas', $t['id'])]);
        $tugasAda[(int) $t['id']] = $kid;
        berhasil('tugas');
    }

    // ---- 9. nilai dasar ----
    $riwayatKelas = [];   // [pesertaId][kelasId] = waktu paling awal
    $catatKelas = function (int $pid, int $kid, ?string $saat) use (&$riwayatKelas) {
        $lama = $riwayatKelas[$pid][$kid] ?? null;
        $riwayatKelas[$pid][$kid] = ($lama === null || ($saat !== null && $saat < $lama)) ? ($saat ?? $lama) : $lama;
    };
    foreach ($K['nilai'] as $n) {
        $pid = (int) $n['pesertaId'];
        $kid = (int) $n['kelasId'];
        if (!isset($pesertaAda[$pid]) || !isset($kelasAda[$kid])) {
            peringatan('Data yatim (dilewati)', "Nilai #{$n['id']}: peserta #{$pid} / kelas #{$kid} tidak ada");
            continue;
        }
        $sumberNilai = sumberData('nilai', $n['id'], false);
        ins('nilai', ['id' => (int) $n['id'], 'peserta_id' => $pid, 'kelas_id' => $kid, 'nilai_tugas' => $n['tugas'] ?? null, 'nilai_kuis' => $n['kuis'] ?? null,
            'nilai_pts' => $n['pts'] ?? null, 'nilai_pas' => $n['pas'] ?? null, 'sumber' => $sumberNilai]);
        catatSumber('nilai', $sumberNilai);
        $catatKelas($pid, $kid, null);
        berhasil('nilai');
    }

    // ---- 10. hasil → percobaan / jawaban / pengumpulan tugas ----
    $statJawaban = ['percobaan_dengan_rincian' => 0, 'percobaan_ringkasan_saja' => 0, 'aktivitas_rincian_tidak_cocok' => 0];
    foreach ($K['hasil'] as $h) {
        $hid = (int) $h['id'];
        $pid = (int) $h['pesertaId'];
        $kid = (int) $h['kelasId'];
        $jenis = (string) $h['jenis'];
        $konteks = "Hasil #{$hid} ({$jenis})";
        if (!isset($pesertaAda[$pid]) || !isset($kelasAda[$kid])) {
            peringatan('Data yatim (dilewati)', "{$konteks}: peserta #{$pid} / kelas #{$kid} tidak ada");
            continue;
        }
        $sumber = sumberData('hasil', $h['id'], !empty($h['awal']));

        if ($jenis === 'tugas') {
            if (!isset($tugasAda[(int) $h['itemId']])) {
                peringatan('Data yatim (dilewati)', "{$konteks}: tugas #{$h['itemId']} tidak ada");
                continue;
            }
            $teksJawab = (string) ($h['teks'] ?? '');
            $metode = in_array($h['metode'] ?? '', ['ketik', 'upload'], true) ? $h['metode'] : (trim($teksJawab) !== '' ? 'ketik' : 'upload');
            $berkas = simpanBerkas($h['lampiran'] ?? null, "{$konteks} file jawaban");
            if ($metode === 'upload' && $berkas === null) {
                galat("{$konteks}: metode upload tanpa file jawaban");
                continue;
            }
            $dikumpulkan = waktu($h['dikumpulkan'] ?? null) ?? $sekarang;
            ins('pengumpulan_tugas', ['id' => $hid, 'tugas_id' => (int) $h['itemId'], 'peserta_id' => $pid, 'kelas_id' => $kid, 'metode' => $metode,
                'teks' => $metode === 'ketik' || $teksJawab !== '' ? $teksJawab : null, 'berkas_id' => $berkas, 'dikumpulkan_pada' => $dikumpulkan,
                'terlambat' => (int) !empty($h['terlambat']), 'status' => ($h['status'] ?? '') === 'Dinilai' ? 'Dinilai' : 'Dikumpulkan', 'sumber' => $sumber]);
            if (($h['status'] ?? '') === 'Dinilai' && $h['nilai'] !== null) {
                ins('penilaian_tugas', ['pengumpulan_id' => $hid, 'nilai' => (int) $h['nilai'], 'catatan' => kosongNull($h['catatan'] ?? null),
                    'dinilai_oleh_nama' => kosongNull($h['dinilaiOleh'] ?? null), 'dinilai_pada' => waktu($h['dinilaiPada'] ?? null) ?? $dikumpulkan]);
            }
            $catatKelas($pid, $kid, $dikumpulkan);
            catatSumber('pengumpulan_tugas', $sumber);
            berhasil('hasil');
            continue;
        }

        $evalId = match ($jenis) {
            'pretest', 'latihan', 'aktivitas' => isset($evaluasiAda[(int) $h['itemId']]) ? (int) $h['itemId'] : null,
            'kuis' => $petaKuis[(int) $h['itemId']] ?? null,
            'to' => $petaTO[(int) $h['itemId']] ?? null,
            default => null,
        };
        if ($evalId === null) {
            peringatan('Data yatim (dilewati)', "{$konteks}: item #{$h['itemId']} tidak ada");
            continue;
        }
        $ev = $evaluasiAda[$evalId];
        $selesai = ($h['status'] ?? '') === 'Selesai';
        $mulai = waktu($h['mulai'] ?? null) ?? waktu($h['selesai'] ?? null);
        if ($mulai === null) {
            peringatan('Waktu tidak tercatat', "{$konteks}: waktu mulai kosong → memakai waktu migrasi");
            $mulai = $sekarang;
        }
        $waktuSelesai = $selesai ? (waktu($h['selesai'] ?? null) ?? $mulai) : null;
        if ($waktuSelesai !== null && $waktuSelesai < $mulai) {
            // Data lama tidak konsisten (waktu sintetis data awal): waktu mulai dipertahankan, HANYA selesai = mulai.
            // Skor, jawaban, status, nomor percobaan, dan relasi tidak disentuh. Disetujui pemilik untuk
            // NORMALISASI_WAKTU_DISETUJUI saja — di luar itu impor ditolak gerbang eksekusi.
            peringatan('Waktu selesai < waktu mulai (selesai disamakan dengan mulai)', "{$konteks}: mulai {$mulai}, selesai {$waktuSelesai}" . (!empty($h['awal']) ? ' [data awal]' : ''));
            $normalisasiWaktu[] = ['tabel' => 'percobaan', 'id' => $hid, 'jenis' => $jenis, 'peserta_id' => $pid, 'kelas_id' => $kid,
                'item_lama' => (int) $h['itemId'], 'evaluasi_id' => $evalId, 'mulai' => $mulai, 'selesai_asli' => $waktuSelesai, 'selesai_baru' => $mulai,
                'skor' => $h['skor'] ?? null, 'data_awal' => !empty($h['awal'])];
            $waktuSelesai = $mulai;
        }
        $skor = $jenis === 'aktivitas' ? ($h['skorTerakhir'] ?? $h['skor'] ?? null) : ($h['skor'] ?? null);
        $terbaik = $h['skorTerbaik'] ?? null;
        $percobaanId = ins('percobaan', ['id' => $hid, 'evaluasi_id' => $evalId, 'peserta_id' => $pid, 'kelas_id' => $kid,
            'percobaan_ke' => max(1, (int) ($h['percobaan'] ?? 1)), 'status' => $selesai ? 'Selesai' : 'Sedang dikerjakan',
            'mulai' => $mulai, 'selesai' => $waktuSelesai, 'batas_menit' => (int) ($h['durasi'] ?? 0),
            'durasi_detik' => isset($h['durasiTerakhir']) && $h['durasiTerakhir'] !== null ? (int) $h['durasiTerakhir'] : null,
            'benar' => $h['benar'] ?? null, 'salah' => $h['salah'] ?? null, 'kosong' => $h['kosong'] ?? null, 'total' => $h['total'] ?? null,
            'skor' => $skor !== null ? (int) $skor : null,
            'skor_terbaik_warisan' => $terbaik !== null && $skor !== null && (int) $terbaik > (int) $skor ? (int) $terbaik : null,
            'sumber' => $sumber]);
        $catatKelas($pid, $kid, $mulai);
        catatSumber('percobaan', $sumber);
        berhasil('hasil');

        $jawaban = is_array($h['jawaban'] ?? null) ? $h['jawaban'] : null;
        if ($jawaban === null) {
            $statJawaban['percobaan_ringkasan_saja']++;
            continue;
        }
        if (is_array($h['soal'] ?? null)) {
            // Salinan soal saat dikerjakan (pretest/latihan/kuis/TO) → soal versi itu + jawabannya
            foreach ($h['soal'] as $u => $s) {
                if ($si = soalUntuk($s, $kid, "{$konteks} soal " . ($u + 1), $sumber)) {   // versi soal saat dikerjakan: asal = asal percobaannya
                    simpanJawabanSoal($percobaanId, $si, $u + 1, $jawaban[$u] ?? null, $selesai, $konteks);
                }
            }
            $statJawaban['percobaan_dengan_rincian']++;
            continue;
        }
        // Aktivitas: jawaban dipetakan ke konten aktivitas SAAT INI (data lama tidak menyimpan salinan konten)
        $tipe = $ev['tipe'];
        $nButir = $tipe === 'challenge' ? count($ev['soal']) : count($ev['item']);
        $jumlahJawaban = $tipe === 'image_selection' ? $nButir : count($jawaban);
        if ($nButir === 0 || $jumlahJawaban !== $nButir) {
            $statJawaban['aktivitas_rincian_tidak_cocok']++;
            peringatan('Rincian jawaban aktivitas tidak dimigrasi', "{$konteks}: jumlah jawaban ({$jumlahJawaban}) ≠ butir aktivitas saat ini ({$nButir}); skor tetap dimigrasi");
            continue;
        }
        if ($tipe === 'challenge') {
            foreach ($ev['soal'] as $u => $si) {
                simpanJawabanSoal($percobaanId, $si, $u + 1, $jawaban[$u] ?? null, $selesai, $konteks);
            }
            $statJawaban['percobaan_dengan_rincian']++;
            continue;
        }
        $kontenLama = null;
        foreach ($K['evaluasi'] as $e) {
            if ((int) $e['id'] === $evalId) {
                $kontenLama = (array) ($e['konten'] ?? []);
                break;
            }
        }
        $rapi = fn ($x) => mb_strtolower(teks($x));
        foreach ($ev['item'] as $i => $itemId) {
            $baris = ['percobaan_id' => $percobaanId, 'item_id' => $itemId];
            $j = $jawaban[$i] ?? null;
            switch ($tipe) {
                case 'matching':
                    $baris['jawaban_item_id'] = $j !== null ? ($ev['item'][(int) $j] ?? null) : null;
                    $baris['is_benar'] = (int) ($j !== null && (int) $j === $i);
                    break;
                case 'drag_drop':
                    $baris['jawaban_kategori_id'] = $j !== null ? ($ev['kategori'][(int) $j] ?? null) : null;
                    $baris['is_benar'] = (int) ($j !== null && (int) $j === (int) ($kontenLama['item'][$i]['kategori'] ?? -1));
                    break;
                case 'ordering':
                    // jawaban[posisi] = indeks asli → posisi tempat butir i diletakkan
                    $pos = array_search($i, array_map('intval', $jawaban), true);
                    $baris['jawaban_posisi'] = $pos === false ? null : $pos + 1;
                    $baris['is_benar'] = (int) ($pos === $i);
                    break;
                case 'true_false':
                    $baris['jawaban_bool'] = $j === null ? null : (int) ($j === true);
                    $benar = ($kontenLama['pernyataan'][$i]['benar'] ?? null);
                    $baris['is_benar'] = (int) ($j !== null && $j === ($benar === true || $benar === 'true'));
                    break;
                case 'image_selection':
                    $dipilih = in_array($i, array_map('intval', $jawaban), true);
                    $benar = ($kontenLama['pilihan'][$i]['benar'] ?? null);
                    $baris['jawaban_bool'] = (int) $dipilih;
                    $baris['is_benar'] = (int) ($dipilih === ($benar === true || $benar === 'true'));
                    break;
                case 'sentence_builder':
                    $susun = is_array($j) ? implode(' ', array_map('strval', $j)) : null;
                    $baris['jawaban_teks'] = $susun !== null ? mb_substr($susun, 0, 500) : null;
                    $baris['is_benar'] = (int) ($susun !== null && $susun === teks($kontenLama['kalimat'][$i]['teks'] ?? ''));
                    break;
                case 'find_error':
                    $bag = is_array($j) && isset($j['bagian']) ? (int) $j['bagian'] : null;
                    $baris['jawaban_opsi_id'] = $bag !== null ? ($ev['bagian'][$i][$bag] ?? null) : null;
                    $baris['jawaban_teks'] = is_array($j) && isset($j['koreksi']) ? mb_substr((string) $j['koreksi'], 0, 500) : null;
                    $b = $kontenLama['butir'][$i] ?? [];
                    $baris['is_benar'] = (int) ($bag !== null && $bag === (int) ($b['salah'] ?? -1) && $rapi($baris['jawaban_teks']) === $rapi($b['koreksi'] ?? ''));
                    break;
            }
            ins('jawaban_aktivitas', $baris);
        }
        $statJawaban['percobaan_dengan_rincian']++;
    }

    // ---- 11. progres modul ----
    foreach ($K['progresmodul'] as $p) {
        $pid = (int) $p['pesertaId'];
        if (!isset($pesertaAda[$pid]) || !isset($modulAda[(int) $p['modulId']])) {
            peringatan('Data yatim (dilewati)', "Progres modul #{$p['id']}: peserta #{$pid} / modul #{$p['modulId']} tidak ada");
            continue;
        }
        $dibuka = waktu($p['dibuka'] ?? null) ?? $sekarang;
        $status = ($p['status'] ?? '') === 'Selesai' ? 'Selesai' : 'Sedang dipelajari';
        $selesaiModul = $status === 'Selesai' ? (waktu($p['selesai'] ?? null) ?? $dibuka) : null;
        if ($selesaiModul !== null && $selesaiModul < $dibuka) {
            peringatan('Waktu selesai < waktu mulai (selesai disamakan dengan mulai)', "Progres modul #{$p['id']}");
            $normalisasiWaktu[] = ['tabel' => 'progres_modul', 'id' => (int) $p['id'], 'mulai' => $dibuka, 'selesai_asli' => $selesaiModul, 'selesai_baru' => $dibuka];
            $selesaiModul = $dibuka;
        }
        ins('progres_modul', ['id' => (int) $p['id'], 'peserta_id' => $pid, 'modul_id' => (int) $p['modulId'], 'status' => $status,
            'dibuka_pada' => $dibuka, 'selesai_pada' => $selesaiModul, 'sumber' => tandai('progresmodul', 'progres_modul', $p['id'])]);
        berhasil('progresmodul');
        if (isset($p['kelasId'], $kelasAda[(int) $p['kelasId']])) {
            $catatKelas($pid, (int) $p['kelasId'], $dibuka);
        }
    }

    // ---- 12. riwayat kelas lama (peserta yang pindah kelas tetap punya nilai/hasil di kelas lamanya) ----
    foreach ($riwayatKelas as $pid => $daftar) {
        foreach ($daftar as $kid => $saat) {
            if (($kelasPeserta[$pid] ?? null) !== $kid) {
                ins('kelas_peserta', ['kelas_id' => $kid, 'peserta_id' => $pid, 'status' => 'Keluar', 'bergabung_pada' => $saat ?? $sekarang, 'keluar_pada' => null]);
                peringatan('Riwayat kelas disimpulkan', "Peserta #{$pid}: ada data di kelas #{$kid} (bukan kelas aktif) → dicatat sebagai riwayat 'Keluar'");
            }
        }
    }
} catch (Throwable $e) {
    galat('Kesalahan tak terduga: ' . $e->getMessage());
}

// ---------------------------------------------------------------- selesai: commit / rollback
if ($sim !== null) {
    foreach ($sim->masalah as $m) {
        galat("[simulasi] {$m}");
    }
}
// ---------------------------------------------------------------- gerbang eksekusi (M8 Tahap 6d)
// Hal yang di dry-run dulu hanya "peringatan" tetapi berarti data berubah/hilang diam-diam. Berlaku di dry-run
// maupun --execute: dry-run hanya LULUS bila --execute juga akan lulus.
$gerbang = [];
$normPercobaan = array_column(array_filter($normalisasiWaktu, fn ($n) => $n['tabel'] === 'percobaan'), 'id');
sort($normPercobaan);
$normDisetujui = NORMALISASI_WAKTU_DISETUJUI;
sort($normDisetujui);
if ($normPercobaan !== $normDisetujui) {
    $lebih = array_diff($normPercobaan, $normDisetujui);
    $kurang = array_diff($normDisetujui, $normPercobaan);
    $gerbang[] = sprintf('Normalisasi waktu: %d catatan bermasalah, disetujui %d%s%s', count($normPercobaan), count($normDisetujui),
        $lebih ? '; di luar persetujuan: #' . implode(', #', $lebih) : '', $kurang ? '; disetujui tetapi tidak ditemukan: #' . implode(', #', $kurang) : '');
}
$normLain = array_filter($normalisasiWaktu, fn ($n) => $n['tabel'] !== 'percobaan');
if ($normLain) {
    $gerbang[] = 'Normalisasi waktu di luar persetujuan: ' . implode(', ', array_map(fn ($n) => "{$n['tabel']} #{$n['id']}", $normLain));
}
$normCocok = !$gerbang;   // sampai titik ini gerbang hanya berisi temuan normalisasi waktu
foreach ($koleksiStat as $n => $s) {
    if ($s['dimigrasi'] !== $s['ditemukan']) {
        $gerbang[] = "Koleksi {$n}: " . ($s['ditemukan'] - $s['dimigrasi']) . " dari {$s['ditemukan']} record tidak dapat dimigrasi (dilewati)";
    }
}
$kategoriGerbang = [
    'Relasi hilang'                              => 'relasi tidak ditemukan (rujukan dilepas)',
    'Data yatim (dilewati)'                      => 'data yatim dilewati',
    'File IndexedDB tidak ada di ekspor'         => 'file yang dirujuk tidak tersedia',
    'File tanpa isi (hanya nama tercatat)'       => 'file yang dirujuk tidak tersedia',
    'Waktu tidak tercatat'                       => 'waktu kosong diganti waktu migrasi',
    'Jawaban di luar pilihan'                    => 'jawaban peserta tidak dapat dipetakan',
    'Rincian jawaban aktivitas tidak dimigrasi'  => 'rincian jawaban aktivitas hilang',
];
foreach ($kategoriGerbang as $kat => $arti) {
    if (!empty($peringatan[$kat])) {
        $gerbang[] = "{$kat} (" . count($peringatan[$kat]) . "): {$arti}";
    }
}

$berhasil = !$galat && !$gerbang;
if ($execute && $berhasil) {
    $pdo->commit();
} else {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($fileDitulis as $f) {   // batalkan file yang sempat ditulis
        @unlink($f);
    }
}

// ---------------------------------------------------------------- laporan
echo "=====================================================================\n";
echo ' IMPOR DATA LAMA DelLearn — ' . ($execute ? 'MODE EXECUTE' : 'DRY-RUN (simulasi, tidak ada yang ditulis)') . "\n";
echo "=====================================================================\n";
printf("Sumber   : %s (diekspor %s, asal %s)\n", $data['sumber']['file'] ?? '(data bawaan)', $data['sumber']['diekspor'] ?? '-', $data['sumber']['asal'] ?? '-');
printf("File     : %s\nSHA-256  : %s (%s)\n", basename((string) $fileMasuk), $sha256Masuk,
    $eksporDisetujui ? 'file Profile 1 yang sudah diaudit' : 'BUKAN file yang disetujui → --execute akan ditolak');
printf("Skema app: v%s → v%s\n", $data['skema']['sebelum'] ?? '?', $data['skema']['sesudah'] ?? '?');
echo "Koleksi  : ";
echo implode(', ', array_map(fn ($n) => "{$n}=" . count($K[$n]) . (!empty($tersimpan[$n]) ? '' : '*'), array_keys($K))) . "\n";
echo "           (* = tidak tersimpan di browser; aplikasi memakai data bawaan)\n";
if (!empty($data['kunciDiabaikan'])) {
    echo 'Diabaikan: ' . implode(', ', $data['kunciDiabaikan']) . " (koleksi lama yang sudah dipindah aplikasi)\n";
}
echo "\nBaris yang " . ($execute && $berhasil ? 'DISIMPAN' : 'akan disimpan') . ":\n";
ksort($jumlah);
foreach ($jumlah as $t => $n) {
    printf("  %-20s %6d\n", $t, $n);
}
printf("\nSoal: %d dipakai ulang dari bank, %d dipakai ulang (identik dalam kelas), %d soal baru\n", $statSoal['pakai_bank'], $statSoal['pakai_ulang'], $statSoal['baru']);
printf("Hasil: %d percobaan dengan rincian jawaban, %d hanya ringkasan skor (data awal), %d aktivitas rincian tidak cocok\n",
    $statJawaban['percobaan_dengan_rincian'] ?? 0, $statJawaban['percobaan_ringkasan_saja'] ?? 0, $statJawaban['aktivitas_rincian_tidak_cocok'] ?? 0);
echo "Akun login: TIDAK dimigrasi (akun demo ada di kode, bukan di localStorage) — buat lewat database/seeds/buat_akun.php\n";
echo "\nPENANDA SUMBER (" . ($identikBawaan !== null ? 'data_awal = identik dengan data bawaan aplikasi' : 'file ekspor lama: tanpa identikBawaan') . "):\n";
ksort($statSumber);
foreach ($statSumber as $t => $s) {
    printf("  %-20s data_awal %5d, migrasi %5d\n", $t, $s['data_awal'] ?? 0, $s['migrasi'] ?? 0);
}
printf("  %-20s data_awal %5d (bank soal seed, sudah ada di database; dipakai ulang, tidak di-INSERT)\n", 'soal bank', $bankDataAwal);
echo "  Tabel turunan (tryout, aktivitas_*, opsi_jawaban, evaluasi_soal, modul_file, kelas_peserta, penilaian_tugas, jawaban_*) mengikuti induknya.\n";
$totalSumber = ['data_awal' => 0, 'migrasi' => 0];
foreach ($statSumber as $s) {
    $totalSumber['data_awal'] += $s['data_awal'] ?? 0;
    $totalSumber['migrasi'] += $s['migrasi'] ?? 0;
}
printf("  %-20s data_awal %5d, migrasi %5d (baris bertanda, tanpa bank soal)\n", 'TOTAL', $totalSumber['data_awal'], $totalSumber['migrasi']);
ksort($statBerkas['per_sumber']);
printf("\nFILE: %d baris berkas, %d file akan disalin ke storage (%s byte) — %s\n", $statBerkas['baris'], $statBerkas['file_disalin'],
    number_format($statBerkas['byte'], 0, ',', '.'), implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($statBerkas['per_sumber']), $statBerkas['per_sumber'])));
printf("      folder storage migrasi/ saat ini: %d file\n", $sisaFileMigrasi);
printf("\nNORMALISASI WAKTU (selesai < mulai → selesai = mulai; nilai/jawaban/status/percobaan_ke tidak diubah): %d catatan\n", count($normalisasiWaktu));
foreach ($normalisasiWaktu as $n) {
    printf("  %-13s #%-5d %s peserta #%-3s kelas #%s  mulai %s  selesai %s → %s%s\n", $n['tabel'], $n['id'], $n['jenis'] ?? '', $n['peserta_id'] ?? '-', $n['kelas_id'] ?? '-',
        $n['mulai'], $n['selesai_asli'], $n['selesai_baru'], !empty($n['data_awal']) ? ' [data awal]' : '');
}
printf("  Disetujui pemilik: %d ID — %s\n", count(NORMALISASI_WAKTU_DISETUJUI),
    $normCocok ? 'COCOK tepat' : 'TIDAK COCOK (lihat gerbang eksekusi)');

$ringkasan = null;
if ($sim !== null) {
    // ---- ringkasan dry-run per koleksi ----
    echo "\nKOLEKSI (ditemukan → dapat dimigrasi / dilewati):\n";
    foreach ($koleksiStat as $n => $s) {
        printf("  %-13s %6d → %6d / %d\n", $n, $s['ditemukan'], $s['dimigrasi'], $s['ditemukan'] - $s['dimigrasi']);
    }
    $fkOk = array_sum($sim->stat['fkOk']);
    $fkGagal = array_sum($sim->stat['fkGagal']);
    printf("\nRELASI (FOREIGN KEY) : %d terpetakan, %d gagal, dari %d jenis relasi\n", $fkOk, $fkGagal, count($sim->stat['fkOk'] + $sim->stat['fkGagal']));
    foreach ($sim->stat['fkOk'] + array_fill_keys(array_keys($sim->stat['fkGagal']), 0) as $nama => $n) {
        printf("  %-38s %6d ok%s\n", $nama, $sim->stat['fkOk'][$nama] ?? 0, isset($sim->stat['fkGagal'][$nama]) ? ", {$sim->stat['fkGagal'][$nama]} GAGAL" : '');
    }
    $labelStat = ['unikGagal' => 'Duplikat UNIQUE/PK (termasuk konflik ID)', 'cekGagal' => 'CHECK constraint gagal', 'kolomGagal' => 'Kolom/tipe tidak cocok', 'triggerGagal' => 'Ditolak trigger'];
    foreach ($labelStat as $k => $label) {
        printf("%-42s : %d%s\n", $label, array_sum($sim->stat[$k]), $sim->stat[$k] ? ' (' . implode(', ', array_map(fn ($a, $b) => "{$a}={$b}", array_keys($sim->stat[$k]), $sim->stat[$k])) . ')' : '');
    }
    echo "\nID BARU (AUTO_INCREMENT saat ini; ID lama lain dipertahankan):\n";
    foreach ($autoIncAwal as $t => $v) {
        printf("  %-15s mulai %d\n", $t, $v);
    }
    $idbYatim = array_values(array_diff(array_keys($filesIdb), array_keys($fileIdbDirujuk)));
    echo "\nPERLU KEPUTUSAN PEMILIK:\n";
    $hasilAwal = count(array_filter($K['hasil'], fn ($h) => !empty($h['awal'])));
    printf("  - Hasil data awal (contoh bawaan aplikasi, awal=true): %d dari %d hasil\n", $hasilAwal, count($K['hasil']));
    printf("  - Koleksi tersimpan di browser: %d dari %d\n", count(array_filter($tersimpan)), count($tersimpan));
    if ($idbYatim) {
        printf("  - File IndexedDB tanpa rujukan data (tidak ikut migrasi): %d (%s)\n", count($idbYatim), implode(', ', $idbYatim));
    }
    // Koleksi lama: kuis.v1/tugas.v1 tercantum di kunciDiabaikan; banksoal.v1 termasuk kunci aplikasi (dikecualikan
    // lengkapi-ekspor.js dari koleksi) sehingga hanya terlihat di kunciDariBrowser.
    $kunciLama = array_values(array_unique(array_merge((array) ($data['kunciDiabaikan'] ?? []),
        array_intersect((array) ($data['kunciDariBrowser'] ?? []), ['dellearn.kuis.v1', 'dellearn.tugas.v1', 'dellearn.banksoal.v1']))));
    if ($kunciLama) {
        echo '  - Koleksi lama tidak dimigrasi (tetap di arsip backup): ' . implode(', ', $kunciLama) . "\n";
    }
    $ringkasan = ['koleksi' => $koleksiStat, 'baris' => $jumlah, 'statSim' => $sim->stat, 'autoIncAwal' => $autoIncAwal, 'idbTanpaRujukan' => $idbYatim,
        'hasilDataAwal' => $hasilAwal, 'statSumber' => $statSumber, 'totalSumber' => $totalSumber, 'statSoal' => $statSoal, 'statJawaban' => $statJawaban,
        'statBerkas' => $statBerkas, 'normalisasiWaktu' => $normalisasiWaktu, 'gerbang' => $gerbang, 'kunciLamaTidakDimigrasi' => $kunciLama,
        'sha256Ekspor' => $sha256Masuk, 'eksporDisetujui' => $eksporDisetujui, 'sisaFileMigrasi' => $sisaFileMigrasi, 'sqlMode' => $sim->sqlMode];
}
if ($peringatan) {
    echo "\nPERINGATAN:\n";
    foreach ($peringatan as $kategori => $daftar) {
        printf("  - %s (%d)\n", $kategori, count($daftar));
        foreach (array_slice($daftar, 0, 5) as $p) {
            echo "      · {$p}\n";
        }
        if (count($daftar) > 5) {
            echo '      · … ' . (count($daftar) - 5) . " lainnya\n";
        }
    }
}
if ($sim !== null) {
    // Bukti: penghitung perintah sesi MariaDB untuk koneksi ini (harus 0 semua)
    $com = [];
    foreach ($pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert','Com_insert_select','Com_update','Com_update_multi','Com_delete',
            'Com_delete_multi','Com_replace','Com_replace_select','Com_truncate','Com_load','Com_create_table','Com_alter_table','Com_drop_table',
            'Com_create_trigger','Com_drop_trigger','Com_create_view','Com_drop_view')")->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
        $com[$k] = (int) $v;
    }
    $totalTulis = array_sum($com);
    printf("\nBUKTI TANPA PENULISAN: sesi READ ONLY; perintah tulis yang dijalankan sesi ini = %d (%s)\n", $totalTulis,
        implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($com), $com)));
    $ringkasan['perintahTulisSesi'] = $com;
    $ringkasan['galat'] = $galat;
    $ringkasan['peringatan'] = array_map('count', $peringatan);
    $ringkasan['contohPeringatan'] = array_map(fn ($d) => array_slice($d, 0, 20), $peringatan);
    if ($fileLaporan !== null) {
        file_put_contents($fileLaporan, json_encode($ringkasan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        echo "Laporan JSON: {$fileLaporan}\n";
    }
}
echo "\nGERBANG EKSEKUSI: " . ($gerbang ? 'DITOLAK (' . count($gerbang) . ')' : 'LULUS (tidak ada data dilewati, relasi hilang, file hilang, atau normalisasi di luar persetujuan)') . "\n";
foreach ($gerbang as $g) {
    echo "  ✗ {$g}\n";
}
if ($galat || $gerbang) {
    if ($galat) {
        echo $execute ? "\nGALAT (impor dibatalkan, tidak ada yang disimpan):\n" : "\nMASALAH DITEMUKAN DRY-RUN (" . count($galat) . "):\n";
        foreach (array_slice($galat, 0, 40) as $g) {
            echo "  ✗ {$g}\n";
        }
        if (count($galat) > 40) {
            echo '  … ' . (count($galat) - 40) . " lainnya (lihat --laporan)\n";
        }
    }
    if ($execute) {
        echo "\nIMPOR DIBATALKAN: seluruh transaksi di-rollback, file yang sempat ditulis dihapus.\n";
    }
    exit(1);
}
echo $execute ? "\nSELESAI: data tersimpan.\n" : "\nDRY-RUN LULUS: semua data dapat dimigrasi tanpa masalah. Migrasi sungguhan tetap dikunci (EKSEKUSI_DIIZINKAN = false).\n";
exit(0);
