<?php
/**
 * DelLearn — siapkan file dump database lokal agar dapat di-import ke MySQL/MariaDB ONLINE (terkelola).
 *
 * Hanya membaca file dump masukan dan menulis file keluaran baru. Tidak terhubung ke database mana pun,
 * tidak mengubah data, tidak menghapus apa pun.
 *
 * Yang diubah pada SALINAN:
 *  1. Klausa DEFINER=`root`@`localhost` dibuang dari trigger & view. Layanan database online tidak memberi
 *     hak SUPER, sehingga "DEFINER=root" ditolak; tanpa klausa itu pemiliknya = user yang meng-import.
 *  2. Baris "SQL SECURITY DEFINER" pada view dipertahankan (aman: hak view = pemilik view).
 *  4. Nilai generated column (kolom "GENERATED ALWAYS AS ... STORED") di INSERT diganti DEFAULT:
 *     MariaDB menulis nilainya ke dump, MySQL 8 menolak (ERROR 3105). Nilainya dihitung ulang oleh database.
 *  3. Data sementara tidak ikut: isi tabel login_percobaan (penghitung login gagal) dan sesi_php (session).
 *
 * Pemakaian (PowerShell, dari folder proyek; file .sql di luar folder proyek atau di folder yang di-.gitignore):
 *   C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers --default-character-set=utf8mb4 dellearn_db --result-file="$HOME\Desktop\dellearn_lokal.sql"
 *   C:\xampp\php\php.exe deploy\siapkan-dump-online.php "$HOME\Desktop\dellearn_lokal.sql" "$HOME\Desktop\dellearn_online.sql"
 * File dump berisi data pengguna (termasuk hash password): JANGAN di-commit/dibagikan; hapus setelah import.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$posisi = array_values(array_filter(array_slice($argv, 1), fn ($a) => !str_starts_with($a, '--')));
if (count($posisi) < 2) {
    fwrite(STDERR, "Pemakaian: php deploy/siapkan-dump-online.php <dump-lokal.sql> <hasil-online.sql> [--mysql8]\n");
    exit(2);
}
[$masuk, $keluar] = $posisi;
$hitung = [];
if (!is_file($masuk)) {
    fwrite(STDERR, "File masukan tidak ditemukan.\n");
    exit(2);
}
if (realpath($masuk) === realpath(dirname($keluar)) . DIRECTORY_SEPARATOR . basename($keluar)) {
    fwrite(STDERR, "File keluaran harus berbeda dari file masukan.\n");
    exit(2);
}

// --mysql8: tujuan MySQL 8 (bukan MariaDB). MySQL 8 menolak 4 kombinasi yang diterima MariaDB (diuji pada
// MySQL 8.4.13): CHECK yang memakai kolom FK beraksi CASCADE/SET NULL (ERROR 3823) dan FK beraksi CASCADE pada
// kolom dasar generated column (ERROR 1215). Aksi FK berikut dijadikan RESTRICT (bawaan). Aplikasi tidak pernah
// menghapus permanen pertemuan/berkas/peserta/opsi maupun mengubah kolom id, jadi perilaku aplikasi sama.
$mysql8 = in_array('--mysql8', $argv, true);
$fkMysql8 = ['fk_evaluasi_pertemuan', 'fk_pt_berkas', 'fk_jp_kiri', 'fk_kp_peserta'];
$hitung['fk_mysql8'] = 0;

$in = fopen($masuk, 'rb');
$out = @fopen($keluar, 'xb');   // 'x': tidak pernah menimpa file yang sudah ada
if ($out === false) {
    fwrite(STDERR, "File keluaran sudah ada atau tidak dapat dibuat.\n");
    exit(2);
}
$hitung += ['definer' => 0, 'insert_dilewati' => 0, 'baris' => 0, 'nilai_generated' => 0];
$tabel = null;       // tabel yang sedang didefinisikan (CREATE TABLE)
$kolom = [];         // urutan kolom tabel itu
$generated = [];     // nama tabel => [indeks kolom GENERATED]
while (($baris = fgets($in)) !== false) {
    $hitung['baris']++;
    // Data sementara tidak dipindahkan
    if (preg_match('/^INSERT INTO `(login_percobaan|sesi_php)`/', $baris)) {
        $hitung['insert_dilewati']++;
        continue;
    }
    // Catat posisi kolom GENERATED (MariaDB menulis nilainya di INSERT; MySQL 8 menolak → diganti DEFAULT)
    if (preg_match('/^CREATE TABLE `([^`]+)`/', $baris, $m)) {
        $tabel = $m[1];
        $kolom = [];
    } elseif ($tabel !== null && preg_match('/^\s+`([^`]+)`\s/', $baris, $m)) {
        if (str_contains($baris, ' GENERATED ALWAYS AS ')) {
            $generated[$tabel][] = count($kolom);
        }
        $kolom[] = $m[1];
    } elseif ($tabel !== null && preg_match('/^\)/', $baris)) {
        $tabel = null;
    }
    if ($mysql8 && preg_match('/^\s+CONSTRAINT `(\w+)` FOREIGN KEY/', $baris, $m) && in_array($m[1], $fkMysql8, true)) {
        $baris = preg_replace('/ ON (UPDATE|DELETE) (CASCADE|SET NULL)/', '', $baris);
        $hitung['fk_mysql8']++;
    }
    if (preg_match('/^INSERT INTO `([^`]+)` VALUES /', $baris, $m) && !empty($generated[$m[1]])) {
        $baris = gantiNilaiGenerated($baris, $generated[$m[1]], $hitung['nilai_generated']);
    }
    $baru = preg_replace('#/\*!50017 DEFINER=`[^`]*`@`[^`]*`\s*\*/\s*#', '', $baris, -1, $n1);
    $baru = preg_replace('#\s*DEFINER=`[^`]*`@`[^`]*`#', '', $baru, -1, $n2);
    $hitung['definer'] += $n1 + $n2;
    fwrite($out, $baru);
}
fclose($in);
fclose($out);
echo "Selesai: {$hitung['baris']} baris, {$hitung['definer']} klausa DEFINER dibuang, {$hitung['insert_dilewati']} blok INSERT data sementara dilewati, "
    . "{$hitung['nilai_generated']} nilai generated column diganti DEFAULT"
    . ($mysql8 ? ", {$hitung['fk_mysql8']} dari 4 foreign key disesuaikan untuk MySQL 8" : '') . ".\n";
if ($mysql8 && $hitung['fk_mysql8'] !== count($fkMysql8)) {
    fwrite(STDERR, "PERINGATAN: tidak semua foreign key MySQL 8 ditemukan — periksa struktur dump.\n");
    exit(1);
}

/**
 * INSERT INTO `t` VALUES (..),(..); — ganti nilai pada indeks kolom generated dengan DEFAULT.
 * Pemindai memahami string '...' (dengan escape \), sehingga koma/kurung di dalam teks tidak dianggap pemisah.
 */
function gantiNilaiGenerated(string $baris, array $indeks, int &$jumlah): string
{
    $awal = strpos($baris, ' VALUES ') + strlen(' VALUES ');
    $hasil = substr($baris, 0, $awal);
    $n = strlen($baris);
    $kedalaman = 0;
    $field = 0;
    $isi = '';
    $dalamString = false;
    for ($i = $awal; $i < $n; $i++) {
        $ch = $baris[$i];
        if ($dalamString) {
            $isi .= $ch;
            if ($ch === '\\' && $i + 1 < $n) {
                $isi .= $baris[++$i];
            } elseif ($ch === "'") {
                $dalamString = false;
            }
            continue;
        }
        if ($ch === "'") {
            $dalamString = true;
            $isi .= $ch;
        } elseif ($ch === '(' && $kedalaman === 0) {
            $kedalaman = 1;
            $field = 0;
            $isi = '';
            $hasil .= '(';
        } elseif ($ch === '(') {
            $kedalaman++;
            $isi .= $ch;
        } elseif ($ch === ')' && $kedalaman > 1) {
            $kedalaman--;
            $isi .= $ch;
        } elseif (($ch === ',' || $ch === ')') && $kedalaman === 1) {
            if (in_array($field, $indeks, true)) {
                $isi = 'DEFAULT';
                $jumlah++;
            }
            $hasil .= $isi . $ch;
            $isi = '';
            $field++;
            if ($ch === ')') {
                $kedalaman = 0;
            }
        } elseif ($kedalaman === 0) {
            $hasil .= $ch;   // pemisah antar baris "," dan akhir ";\n"
        } else {
            $isi .= $ch;
        }
    }
    return $hasil;
}
