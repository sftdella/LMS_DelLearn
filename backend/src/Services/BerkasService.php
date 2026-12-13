<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\HttpException;
use DelLearn\Core\PenyimpananBlob;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Repositories\BerkasRepository;
use finfo;
use RuntimeException;
use Throwable;

/**
 * Upload & unduh berkas. Aturan mengikuti validateModul() frontend (PDF ≤ 10 MB dan benar-benar PDF;
 * gambar JPG/JPEG/PNG/GIF/WEBP ≤ 500 KB).
 *
 * Keamanan:
 *  - jenis file ditentukan dari ISI (tanda %PDF-, getimagesize, finfo), bukan dari nama/tipe kiriman pengunggah;
 *  - disimpan di backend/storage/uploads dengan nama acak + ekstensi dari server (tidak pernah .php, .svg, .html);
 *  - folder storage ditolak Apache (.htaccess) — isi hanya keluar lewat GET /berkas/{id} yang memeriksa hak akses.
 */
final class BerkasService
{
    /** Tujuan yang boleh dikirim ke POST /berkas (Admin & Pengajar). 'tugas_jawaban' hanya lewat POST /tugas/{id}/berkas (peserta). */
    public const TUJUAN = ['modul_pdf', 'modul_gambar', 'aktivitas_gambar', 'tugas_soal'];
    public const BATAS_PDF = 10 * 1024 * 1024;
    public const BATAS_GAMBAR = 500 * 1024;
    /** Gambar kartu aktivitas Pilih Gambar (frontend: JPG/PNG/GIF/WEBP ≤ 200 KB). */
    public const BATAS_GAMBAR_AKTIVITAS = 200 * 1024;
    public const PESAN_GAMBAR_AKTIVITAS = 'Gambar kartu harus JPG/PNG/GIF/WEBP dan maksimal 200 KB.';
    public const EKSTENSI_GAMBAR = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    /** File tugas (validateFileTugas): dokumentasi soal PDF/JPG/JPEG/PNG; jawaban + DOCX; keduanya maks. 10 MB. */
    public const BATAS_FILE_TUGAS = 10 * 1024 * 1024;
    public const EKSTENSI_SOAL_TUGAS = ['pdf', 'jpg', 'jpeg', 'png'];
    public const EKSTENSI_JAWABAN_TUGAS = ['pdf', 'jpg', 'jpeg', 'png', 'docx'];
    public const MIME_DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    /** MIME yang boleh disajikan → ekstensi simpan */
    public const MIME_SAH = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        self::MIME_DOCX => 'docx'];

    /**
     * @param \Closure(array, int): bool $bolehAktivitas  apakah pengguna boleh melihat aktivitas (evaluasi) itu —
     *        dipakai untuk gambar kartu Pilih Gambar (staf: kelola kelas; peserta: aktivitas tampil & jadwal terbuka).
     * @param (\Closure(array, int): bool)|null $bolehTugas  apakah pengguna boleh membuka berkas ini lewat tugas
     *        (dokumentasi soal atau file jawaban) — aturan TugasService (Milestone 6).
     */
    public function __construct(
        private readonly BerkasRepository $berkas,
        private readonly ModulService $modul,
        private readonly \Closure $bolehAktivitas,
        private readonly ?\Closure $bolehTugas = null
    ) {
    }

    /** POST /berkas (multipart: file, tujuan) — Admin & Pengajar. */
    public function unggah(array $user, Request $r): array
    {
        $tujuan = (string) $r->form('tujuan');
        if (!in_array($tujuan, self::TUJUAN, true)) {
            throw HttpException::validasi(['tujuan' => 'Pilih tujuan berkas (modul_pdf, modul_gambar, aktivitas_gambar, atau tugas_soal).']);
        }
        return $this->simpanUnggahan($user, $r, $tujuan);
    }

    /**
     * Periksa isi file kiriman (isian "file") sesuai tujuannya, lalu simpan dengan nama acak di folder storage.
     * Dipakai POST /berkas dan POST /tugas/{id}/berkas (file jawaban peserta).
     */
    public function simpanUnggahan(array $user, Request $r, string $tujuan): array
    {
        $pdf = $tujuan === 'modul_pdf';
        $kartu = $tujuan === 'aktivitas_gambar';
        $tugas = in_array($tujuan, ['tugas_soal', 'tugas_jawaban'], true);
        $f = $r->berkas('file');
        if ($f === null) {
            throw HttpException::validasi(['file' => $tugas ? ($tujuan === 'tugas_jawaban' ? 'Pilih file jawaban terlebih dahulu.' : 'Pilih file dokumentasi soal.')
                : ($pdf ? 'Pilih file PDF.' : 'Pilih file gambar.')]);
        }
        if (in_array($f['galat'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw HttpException::validasi(['file' => $pdf || $tugas ? 'Ukuran file maksimal 10 MB.' : ($kartu ? self::PESAN_GAMBAR_AKTIVITAS : 'Ukuran gambar maksimal 500 KB.')]);
        }
        if ($f['galat'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) {
            throw HttpException::validasi(['file' => 'File gagal diunggah. Coba lagi.']);
        }
        $nama = self::namaAman($f['nama']);
        $ext = strtolower(pathinfo($nama, PATHINFO_EXTENSION));
        $ukuran = (int) filesize($f['tmp']);
        if ($ukuran <= 0) {
            throw HttpException::validasi(['file' => 'File kosong. Pilih file lain.']);
        }
        $mime = $tugas ? $this->periksaFileTugas($f['tmp'], $ext, $ukuran, $tujuan === 'tugas_jawaban')
            : ($pdf ? $this->periksaPdf($f['tmp'], $ext, $ukuran) : $this->periksaGambar($f['tmp'], $ext, $ukuran, $kartu));

        // Simpan: storage/uploads/YYYY/MM/<acak>.<ekstensi dari server>
        $relatif = date('Y') . '/' . date('m') . '/' . bin2hex(random_bytes(16)) . '.' . self::MIME_SAH[$mime];
        if (self::pakaiBlob()) {
            // Vercel Blob privat: isi diunggah dari file sementara yang SUDAH lolos pemeriksaan di atas
            $blob = PenyimpananBlob::dariKonfigurasi();
            $sha = hash_file('sha256', $f['tmp']);
            $blob->simpan($relatif, $f['tmp'], $mime);
            try {
                $id = $this->berkas->tambah($nama, $relatif, $mime, $ukuran, $sha, (int) $user['id']);
            } catch (Throwable $e) {
                try {
                    $blob->hapus($relatif);   // metadata gagal disimpan → isi berkas tidak ditinggalkan
                } catch (Throwable) {
                }
                throw $e;
            }
            return self::format($this->berkas->cari($id));
        }
        $tujuanPath = self::folder() . '/' . $relatif;
        if (!is_dir(dirname($tujuanPath)) && !mkdir(dirname($tujuanPath), 0750, true) && !is_dir(dirname($tujuanPath))) {
            throw new RuntimeException('Folder penyimpanan berkas tidak dapat dibuat.');
        }
        if (!move_uploaded_file($f['tmp'], $tujuanPath)) {
            throw new RuntimeException('Berkas tidak dapat disimpan.');
        }
        try {
            $id = $this->berkas->tambah($nama, $relatif, $mime, $ukuran, hash_file('sha256', $tujuanPath), (int) $user['id']);
        } catch (Throwable $e) {
            @unlink($tujuanPath);   // metadata gagal disimpan → isi file tidak ditinggalkan
            throw $e;
        }
        return self::format($this->berkas->cari($id));
    }

    /** GET /berkas/{id}[?unduh=1] — hanya bila pengguna boleh melihat pemakai berkas itu. */
    public function unduh(array $user, int $id, bool $unduh): Response
    {
        $b = $this->berkas->cari($id);
        if (!$b || !$this->boleh($user, $b)) {
            throw $b === null && $user['role'] === 'admin' ? HttpException::notFound('Berkas tidak ditemukan.')
                : HttpException::forbidden('Anda tidak memiliki akses ke berkas ini.');
        }
        if ($b['path_simpan'] === null || !isset(self::MIME_SAH[$b['mime']])) {
            throw HttpException::notFound('Isi berkas tidak tersedia.');
        }
        // DOCX tidak dapat ditampilkan browser → selalu diunduh
        $sebagaiUnduhan = $unduh || $b['mime'] === self::MIME_DOCX;
        if (self::pakaiBlob()) {
            // Hak akses SUDAH diperiksa di atas; isi Blob privat dialirkan lewat server (URL Blob tidak dibuka ke browser)
            $isi = PenyimpananBlob::dariKonfigurasi()->buka((string) $b['path_simpan']);
            if ($isi === null) {
                throw HttpException::notFound('Isi berkas tidak tersedia.');
            }
            return Response::berkasAliran($isi[0], $isi[1], $b['mime'], $b['nama_asli'], $sebagaiUnduhan);
        }
        $path = self::folder() . '/' . $b['path_simpan'];
        if (!is_file($path)) {
            throw HttpException::notFound('Isi berkas tidak tersedia.');
        }
        return Response::berkas($path, $b['mime'], $b['nama_asli'], $sebagaiUnduhan);
    }

    /**
     * Admin; pengunggahnya; siapa pun yang boleh membaca modul pemakainya (aturan ModulService); atau siapa pun yang
     * boleh melihat aktivitas Pilih Gambar pemakainya (kartu gambar).
     */
    private function boleh(array $user, array $b): bool
    {
        if ($user['role'] === 'admin' || (int) $b['diunggah_oleh'] === (int) $user['id']) {
            return true;
        }
        foreach ($this->berkas->modulPemakai((int) $b['id']) as $m) {
            if ($this->modul->bolehBaca($user, (int) $m['id'])) {
                return true;
            }
        }
        foreach ($this->berkas->aktivitasPemakai((int) $b['id']) as $evaluasiId) {
            if (($this->bolehAktivitas)($user, $evaluasiId)) {
                return true;
            }
        }
        return $this->bolehTugas !== null && ($this->bolehTugas)($user, (int) $b['id']);
    }

    /**
     * File tugas (validateFileTugas frontend): ekstensi sesuai daftar, maks. 10 MB, dan ISI file harus cocok:
     * PDF (tanda %PDF-), gambar JPG/PNG (getimagesize + finfo), DOCX (arsip ZIP berisi dokumen Word, tanpa makro).
     */
    private function periksaFileTugas(string $tmp, string $ext, int $ukuran, bool $jawaban): string
    {
        $izin = $jawaban ? self::EKSTENSI_JAWABAN_TUGAS : self::EKSTENSI_SOAL_TUGAS;
        if (!in_array($ext, $izin, true)) {
            throw HttpException::validasi(['file' => 'Format .' . ($ext !== '' ? $ext : '?') . ' tidak didukung. Gunakan '
                . ($jawaban ? 'PDF, JPG, JPEG, PNG, atau DOCX.' : 'PDF, JPG, JPEG, atau PNG.')]);
        }
        if ($ukuran > self::BATAS_FILE_TUGAS) {
            throw HttpException::validasi(['file' => 'Ukuran file maksimal 10 MB.']);
        }
        if ($ext === 'pdf') {
            return $this->periksaPdf($tmp, $ext, $ukuran);
        }
        if ($ext === 'docx') {
            return $this->periksaDocx($tmp);
        }
        $info = @getimagesize($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png'], true) || $mime !== $info['mime']) {
            throw HttpException::validasi(['file' => 'File ini bukan gambar JPG/PNG yang valid.']);
        }
        return $mime;
    }

    /** DOCX = arsip ZIP berisi [Content_Types].xml + word/document.xml; dokumen bermakro (vbaProject.bin) ditolak. */
    private function periksaDocx(string $tmp): string
    {
        $awal = (string) file_get_contents($tmp, false, null, 0, 4);
        $zip = new \ZipArchive();
        $sah = $awal === "PK\x03\x04" && $zip->open($tmp, \ZipArchive::RDONLY) === true;
        if ($sah) {
            $sah = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false
                && $zip->locateName('word/vbaProject.bin') === false;
            $zip->close();
        }
        if (!$sah) {
            throw HttpException::validasi(['file' => 'File ini bukan dokumen Word (.docx) yang valid.']);
        }
        return self::MIME_DOCX;
    }

    private function periksaPdf(string $tmp, string $ext, int $ukuran): string
    {
        if ($ext !== 'pdf') {
            throw HttpException::validasi(['file' => 'File harus berformat PDF (.pdf).']);
        }
        if ($ukuran > self::BATAS_PDF) {
            throw HttpException::validasi(['file' => 'Ukuran file maksimal 10 MB.']);
        }
        $awal = (string) file_get_contents($tmp, false, null, 0, 5);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($awal !== '%PDF-' || $mime !== 'application/pdf') {
            throw HttpException::validasi(['file' => 'File ini bukan PDF yang valid (isi file rusak atau bukan dokumen PDF).']);
        }
        return 'application/pdf';
    }

    private function periksaGambar(string $tmp, string $ext, int $ukuran, bool $kartu = false): string
    {
        if (!in_array($ext, self::EKSTENSI_GAMBAR, true)) {
            throw HttpException::validasi(['file' => $kartu ? self::PESAN_GAMBAR_AKTIVITAS : 'Gambar harus berformat JPG, JPEG, PNG, GIF, WEBP.']);
        }
        if ($ukuran > ($kartu ? self::BATAS_GAMBAR_AKTIVITAS : self::BATAS_GAMBAR)) {
            throw HttpException::validasi(['file' => $kartu ? self::PESAN_GAMBAR_AKTIVITAS : 'Ukuran gambar maksimal 500 KB.']);
        }
        $info = @getimagesize($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $sah = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        if (!$info || !in_array($info['mime'] ?? '', $sah, true) || $mime !== $info['mime']) {
            throw HttpException::validasi(['file' => 'File ini bukan gambar yang valid.']);
        }
        return $mime;
    }

    /** Nama asli tanpa folder/karakter kendali, maks. 255 karakter. Hanya untuk ditampilkan, tidak dipakai di disk. */
    public static function namaAman(string $nama): string
    {
        $nama = str_replace('\\', '/', $nama);
        $nama = basename($nama);
        $nama = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $nama);
        $nama = trim($nama, " .");
        return mb_substr($nama !== '' ? $nama : 'berkas', 0, 255);
    }

    /**
     * lokal (bawaan, XAMPP: folder STORAGE_PATH) atau blob (Vercel Blob privat). Pada DEPLOY_SERVERLESS=1 disk
     * container tidak permanen → penyimpanan lokal ditolak tegas agar berkas tidak hilang diam-diam.
     */
    public static function pakaiBlob(): bool
    {
        $c = dellearn_config();
        if ($c['STORAGE_DRIVER'] === 'blob') {
            return true;
        }
        if ($c['DEPLOY_SERVERLESS'] === '1') {
            throw new RuntimeException('DEPLOY_SERVERLESS=1 mewajibkan STORAGE_DRIVER=blob.');
        }
        return false;
    }

    /** Folder isi berkas: STORAGE_PATH relatif terhadap backend/ atau absolut. */
    public static function folder(): string
    {
        $c = (string) dellearn_config()['STORAGE_PATH'];
        return rtrim(preg_match('#^([A-Za-z]:)?[\\\\/]#', $c) ? $c : dirname(__DIR__, 2) . '/' . trim($c, '/\\'), '/\\');
    }

    /** Bentuk JSON berkas (tanpa path di disk). */
    public static function format(array $b): array
    {
        return ['id' => (int) $b['id'], 'nama' => $b['nama_asli'], 'ukuran' => (int) $b['ukuran'], 'tipe' => (string) $b['mime'], 'url' => '/berkas/' . (int) $b['id']];
    }
}
