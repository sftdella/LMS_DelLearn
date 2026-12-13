<?php
/**
 * DelLearn — salin isi berkas upload LOKAL (backend/storage/uploads) ke Vercel Blob privat.
 *
 * Aman diulang:
 *  - Hanya MEMBACA database (SELECT berkas.path_simpan) dan file lokal. Tidak ada data database yang diubah,
 *    tidak ada file lokal yang dihapus atau dipindah.
 *  - Pathname di Blob = BLOB_PREFIX/<path_simpan> — sama dengan yang dipakai aplikasi, sehingga metadata
 *    di MySQL online (hasil import) langsung cocok tanpa UPDATE.
 *  - Berkas yang sudah ada di Blob dilewati (tidak ditimpa).
 *  - Tanpa --jalankan hanya menampilkan rencana (dry run).
 *
 * Pemakaian (PowerShell, dari folder proyek; token TIDAK ditulis ke file):
 *   $env:BLOB_READ_WRITE_TOKEN = Read-Host "Token Blob"      # tempel token dari Vercel → Storage → Blob
 *   C:\xampp\php\php.exe deploy\unggah-berkas-ke-blob.php              # dry run
 *   C:\xampp\php\php.exe deploy\unggah-berkas-ke-blob.php --jalankan   # unggah sungguhan
 *   Remove-Item Env:BLOB_READ_WRITE_TOKEN
 * Database yang dibaca = konfigurasi backend/.env (database lokal XAMPP).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../backend/src/bootstrap.php';

use DelLearn\Core\PenyimpananBlob;
use DelLearn\Services\BerkasService;

$jalankan = in_array('--jalankan', $argv, true);
$c = dellearn_config();
if ($c['BLOB_READ_WRITE_TOKEN'] === '') {
    fwrite(STDERR, "Environment BLOB_READ_WRITE_TOKEN belum diisi.\n");
    exit(2);
}
$blob = PenyimpananBlob::dariKonfigurasi();
$folder = BerkasService::folder();

$daftar = db()->query('SELECT id, path_simpan, mime FROM berkas WHERE path_simpan IS NOT NULL ORDER BY id')->fetchAll();
$hitung = ['diunggah' => 0, 'sudah_ada' => 0, 'tidak_ada_di_lokal' => 0, 'mime_ditolak' => 0, 'gagal' => 0, 'rencana' => 0];
$total = 0;

foreach ($daftar as $b) {
    $rel = (string) $b['path_simpan'];
    $file = $folder . '/' . $rel;
    if (!isset(BerkasService::MIME_SAH[$b['mime']])) {
        $hitung['mime_ditolak']++;   // mis. SVG lama: memang tidak pernah disajikan aplikasi
        continue;
    }
    if (!is_file($file)) {
        $hitung['tidak_ada_di_lokal']++;
        echo "  [tidak ada] berkas #{$b['id']}\n";
        continue;
    }
    if (!$jalankan) {
        $hitung['rencana']++;
        $total += (int) filesize($file);
        continue;
    }
    try {
        if ($blob->ada($rel)) {
            $hitung['sudah_ada']++;
            continue;
        }
        $blob->simpan($rel, $file, (string) $b['mime']);
        $hitung['diunggah']++;
        $total += (int) filesize($file);
        echo "  [ok] berkas #{$b['id']}\n";
    } catch (Throwable $e) {
        $hitung['gagal']++;
        echo "  [gagal] berkas #{$b['id']}: {$e->getMessage()}\n";
    }
}

echo ($jalankan ? "SELESAI" : "DRY RUN (tambahkan --jalankan untuk mengunggah)") . "\n";
foreach ($hitung as $k => $v) {
    echo str_pad($k, 20) . ": {$v}\n";
}
echo 'ukuran              : ' . round($total / 1048576, 2) . " MB\n";
exit($hitung['gagal'] > 0 ? 1 : 0);
