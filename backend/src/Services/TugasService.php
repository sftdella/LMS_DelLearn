<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use DelLearn\Core\HttpException;
use DelLearn\Core\Masukan;
use DelLearn\Core\Request;
use DelLearn\Repositories\AksesRepository;
use DelLearn\Repositories\BerkasRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PengumpulanRepository;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Repositories\TugasRepository;
use PDO;
use PDOException;

/**
 * Tugas, pengumpulan tugas, dan penilaian tugas (Milestone 6). Aturan & pesan mengikuti validateTugas(),
 * normalisasiTugas(), deleteTugas(), kumpulkanTugas(), nilaiTugas(), statusPengumpulan(), getPengumpulanTugas(),
 * getPemantauan('tugas'), statusItemPeserta('tugas'), validateFileTugas() dan halaman Tugas Saya di assets/js/script.js.
 *
 *  - Admin: semua tugas; Pengajar: tugas di kelas yang diampu (kelola, lihat pengumpulan, menilai).
 *  - Peserta: tugas Aktif/Ditutup di kelas aktifnya. Mengirim hanya saat tugas Aktif & pertemuan Berjalan;
 *    lewat deadline tetap diterima (ditandai terlambat); boleh dikirim ulang selama belum dinilai.
 *  - Tugas tidak termasuk kunci alur berurutan (sama dengan frontend).
 *  - Nilai 0–100 (bilangan bulat) + feedback ≤ 500, boleh diubah lagi oleh Admin/pengampu. Nilai hanya dari staf.
 *  - Hapus = hapus lunak (keputusan pemilik M3); pengumpulan & nilainya tetap tersimpan.
 */
final class TugasService
{
    use Transaksi;

    public const STATUS = ['Draft', 'Aktif', 'Ditutup'];
    public const METODE = ['ketik' => 'Ketik Langsung', 'upload' => 'Upload File', 'keduanya' => 'Keduanya (Ketik atau Upload)'];
    public const STATUS_PENGUMPULAN = ['Belum mengumpulkan', 'Tidak mengumpulkan', 'Perlu dinilai', 'Dinilai'];
    public const STATUS_PEMANTAUAN = ['Belum Mengumpulkan', 'Tidak Mengumpulkan', 'Sudah Mengumpulkan', 'Sudah Dinilai'];
    public const MIME_JAWABAN = ['application/pdf', 'image/jpeg', 'image/png', BerkasService::MIME_DOCX];
    public const MIME_SOAL = ['application/pdf', 'image/jpeg', 'image/png'];

    private const PESAN_TIDAK_BOLEH = 'Anda tidak memiliki akses ke tugas ini.';
    private const PESAN_DINILAI = 'Tugas sudah dinilai pengajar dan tidak dapat dikirim ulang.';
    private const PESAN_DITUTUP = 'Pengumpulan tugas ini sudah ditutup oleh pengajar.';
    private const PESAN_NILAI_TIDAK_BOLEH = 'Pengumpulan tugas tidak ditemukan atau Anda tidak memiliki akses untuk menilainya.';

    /**
     * @param \Closure(array, Request): array $simpanBerkas  simpan file jawaban peserta (BerkasService::simpanUnggahan, tujuan tugas_jawaban)
     */
    public function __construct(
        private readonly PDO $db,
        private readonly TugasRepository $tugas,
        private readonly PengumpulanRepository $pengumpulan,
        private readonly BerkasRepository $berkas,
        private readonly KelasRepository $kelas,
        private readonly PertemuanRepository $pertemuan,
        private readonly PesertaRepository $peserta,
        private readonly AksesRepository $aksesRepo,
        private readonly AksesService $akses,
        private readonly \Closure $simpanBerkas
    ) {
    }

    protected function pdo(): PDO
    {
        return $this->db;
    }

    // ================================================================== baca

    /** GET /tugas[?kelasId=&pertemuanId=&status=] — Admin semua; Pengajar kelas yang diampu; Peserta tugas kelasnya (bukan Draft). */
    public function daftar(array $user, Request $r): array
    {
        $filter = [];
        foreach (['kelasId' => 'kelas', 'pertemuanId' => 'pertemuan'] as $q => $f) {
            $v = $r->query($q);
            if ($v !== null && $v !== '') {
                if (!preg_match('/^\d{1,10}$/', $v)) {
                    throw HttpException::validasi([$q => 'Filter tidak valid.']);
                }
                $filter[$f] = (int) $v;
            }
        }
        $status = $r->query('status');
        if ($status !== null && $status !== '') {
            if (!in_array($status, self::STATUS, true)) {
                throw HttpException::validasi(['status' => 'Filter status tidak valid.']);
            }
            $filter['status'] = $status;
        }
        if ($user['role'] === 'peserta') {
            $pid = (int) $user['peserta_id'];
            $kelasId = $this->kelasAktif($pid);
            if ($kelasId === null || (isset($filter['kelas']) && $filter['kelas'] !== $kelasId)) {
                return [];
            }
            $list = $this->tugas->daftar(['kelas' => $kelasId, 'tanpaDraft' => true] + array_intersect_key($filter, ['pertemuan' => 1, 'status' => 1]));
            $pertemuan = $this->pertemuan->daftarKelas($kelasId);
            $nomor = [];
            foreach ($pertemuan as $p) {
                $nomor[(int) $p['id']] = (int) $p['nomor'];
            }
            // Urut nomor pertemuan lalu id (itemPesertaPerJenis); tugas tanpa pertemuan di akhir
            usort($list, fn ($a, $b) => [$nomor[(int) $a['pertemuan_id']] ?? 99, (int) $a['id']] <=> [$nomor[(int) $b['pertemuan_id']] ?? 99, (int) $b['id']]);
            $milik = $this->pengumpulan->milikPeserta($pid, array_map(fn ($t) => (int) $t['id'], $list));
            return array_map(fn ($t) => $this->formatPeserta($t, PertemuanService::aksesPeserta(self::idAtauNull($t['pertemuan_id']), $pertemuan),
                $milik[(int) $t['id']] ?? null), $list);
        }
        if ($user['role'] === 'pengajar') {
            if (isset($filter['kelas'])) {
                $this->akses->pastikanKelas($user, $filter['kelas']);
            }
            $filter['pengajar'] = (int) $user['pengajar_id'];
        }
        $list = $this->tugas->daftar($filter);
        $hitung = $this->pengumpulan->hitungPerTugas(array_map(fn ($t) => (int) $t['id'], $list));
        return array_map(fn ($t) => self::format($t, $hitung[(int) $t['id']] ?? null), $list);
    }

    /** GET /tugas/{id} — staf: data lengkap; peserta: + akses, status & pengumpulan miliknya. */
    public function detail(array $user, int $id): array
    {
        if ($user['role'] === 'peserta') {
            [$t, $akses] = $this->tugasPeserta($user, $id);
            return $this->formatPeserta($t, $akses, $this->pengumpulan->milik($id, (int) $user['peserta_id']));
        }
        $t = $this->tugasKelola($user, $id);
        return self::format($t, $this->pengumpulan->hitungPerTugas([$id])[$id] ?? null);
    }

    // ================================================================== kelola (Admin & pengampu)

    public function tambah(array $user, array $data): array
    {
        $id = $this->simpan($user, null, $data);
        return $this->detail($user, $id);
    }

    public function ubah(array $user, int $id, array $data): array
    {
        $this->simpan($user, $id, $data);
        return $this->detail($user, $id);
    }

    /** Hapus lunak. Pengumpulan, nilai & berkas tidak dihapus (riwayat tetap ada); peserta tidak lagi melihat tugasnya. */
    public function hapus(array $user, int $id): array
    {
        $t = $this->tugasKelola($user, $id);
        $this->transaksi(function () use ($id) {
            $this->tugas->kunci($id) ?? throw HttpException::notFound('Data tugas tidak ditemukan. Mungkin sudah dihapus.');
            $this->tugas->hapusLunak($id);
        });
        return ['id' => $id, 'judul' => $t['judul']];
    }

    /** Validasi validateTugas() + normalisasiTugas(), lalu simpan dalam transaksi. */
    private function simpan(array $user, ?int $id, array $data): int
    {
        $lama = $id !== null ? $this->tugasKelola($user, $id) : null;   // boleh mengelola kelas ASAL tugas
        $kelasId = Masukan::bulat($data, 'kelasId');
        $kelas = $kelasId !== null ? $this->kelas->cari($kelasId) : null;
        $errors = [];
        if (!$kelas) {
            $errors['kelasId'] = 'Pilih kelas.';
        } else {
            $this->akses->pastikanKelolaKelas($user, $kelasId);   // 403 bila bukan kelas yang diampu
        }
        $judul = Masukan::teksRapi($data, 'judul');
        if ($judul === '') {
            $errors['judul'] = 'Judul tugas wajib diisi.';
        } elseif (Masukan::panjang($judul) < 3) {
            $errors['judul'] = 'Judul tugas minimal 3 karakter.';
        } elseif (Masukan::panjang($judul) > 100) {
            $errors['judul'] = 'Judul tugas maksimal 100 karakter.';
        } elseif ($kelas && $this->tugas->judulDipakai($kelasId, $judul, $id)) {
            $errors['judul'] = 'Judul tugas sudah digunakan di kelas ini.';
        }
        $pertemuanId = Masukan::bulat($data, 'pertemuanId');
        $pertemuan = $pertemuanId !== null ? $this->pertemuan->cari($pertemuanId) : null;
        if (!$pertemuan) {
            $errors['pertemuanId'] = 'Pilih pertemuan.';
        } elseif ($kelas && (int) $pertemuan['kelas_id'] !== $kelasId) {
            $errors['pertemuanId'] = 'Pertemuan tidak termasuk kelas yang dipilih.';
        }
        $deskripsi = Masukan::teks($data, 'deskripsi');
        if ($deskripsi === '') {
            $errors['deskripsi'] = 'Deskripsi tugas wajib diisi.';
        } elseif (Masukan::panjang($deskripsi) < 10) {
            $errors['deskripsi'] = 'Deskripsi minimal 10 karakter.';
        } elseif (Masukan::panjang($deskripsi) > 500) {
            $errors['deskripsi'] = 'Deskripsi maksimal 500 karakter.';
        }
        $deadline = Masukan::teks($data, 'deadline');
        if ($deadline === '') {
            $errors['deadline'] = 'Deadline wajib diisi.';
        } elseif (!self::deadlineValid($deadline)) {
            $errors['deadline'] = 'Deadline tidak valid (isi tanggal dan jam).';
        } elseif ($pertemuan && PertemuanService::tanggalValid((string) $pertemuan['tanggal']) && substr($deadline, 0, 10) < $pertemuan['tanggal']) {
            // Tugas diberikan saat pertemuan → tenggat tidak boleh sebelum tanggal pertemuan
            $errors['deadline'] = 'Deadline tidak boleh sebelum tanggal pertemuan (' . PertemuanService::formatTanggal($pertemuan['tanggal']) . ').';
        }
        $status = Masukan::teks($data, 'status');
        if (!in_array($status, self::STATUS, true)) {
            $errors['status'] = 'Pilih status tugas.';
        }
        $metode = Masukan::teks($data, 'metode');
        if (!isset(self::METODE[$metode])) {
            $errors['metode'] = 'Pilih metode pengumpulan jawaban.';
        }
        $soal = Masukan::teks($data, 'soal');
        if (Masukan::panjang($soal) > 3000) {
            $errors['soal'] = 'Soal maksimal 3000 karakter.';
        }
        // Dokumentasi soal: isian tidak dikirim → yang lama tetap; null → dilepas; ID → berkas unggahan (POST /berkas, tujuan tugas_soal)
        $fileSoalId = array_key_exists('fileSoalId', $data)
            ? ($data['fileSoalId'] === null || $data['fileSoalId'] === '' ? null : Masukan::bulat($data, 'fileSoalId') ?? -1)
            : ($lama ? self::idAtauNull($lama['file_soal_id']) : null);
        $fileLama = $lama ? self::idAtauNull($lama['file_soal_id']) : null;
        if ($fileSoalId !== null && $fileSoalId !== $fileLama && !$this->berkasSoalBoleh($user, $fileSoalId, $id)) {
            $errors['fileSoal'] = 'Dokumentasi soal tidak ditemukan. Unggah ulang file (PDF/JPG/JPEG/PNG, maks. 10 MB).';
        }
        if ($soal === '' && $fileSoalId === null && !isset($errors['soal'])) {
            $errors['soal'] = 'Isi soal tugas (teks) atau unggah dokumentasi soal (PDF/gambar).';
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }

        $simpan = ['kelasId' => $kelasId, 'pertemuanId' => $pertemuanId, 'judul' => $judul, 'deskripsi' => $deskripsi, 'soal' => $soal,
            'fileSoalId' => $fileSoalId, 'metode' => $metode, 'deadline' => $deadline, 'status' => $status];
        try {
            return $this->transaksi(function () use ($user, $id, $simpan) {
                if ($id === null) {
                    return $this->tugas->tambah($simpan, (int) $user['id']);
                }
                $this->tugas->kunci($id) ?? throw HttpException::notFound('Data tugas tidak ditemukan. Mungkin sudah dihapus.');
                $this->tugas->ubah($id, $simpan);
                return $id;
            });
        } catch (PDOException $e) {
            if (DbGalat::kunciDuplikat($e) === 'uq_tugas_judul') {
                throw HttpException::validasi(['judul' => 'Judul tugas sudah digunakan di kelas ini.']);
            }
            throw $e;
        }
    }

    /**
     * Dokumentasi soal boleh dipasang: isi ada, PDF/JPG/PNG, diunggah pengguna ini, tidak dipakai di tempat lain
     * (satu berkas = satu pemilik; mencegah "meminjam" file orang lain). Berkas yang sudah terpasang di tugas ini selalu boleh.
     */
    private function berkasSoalBoleh(array $user, int $berkasId, ?int $tugasId): bool
    {
        $b = $berkasId > 0 ? $this->berkas->cari($berkasId) : null;
        return $b !== null && $b['path_simpan'] !== null && in_array($b['mime'], self::MIME_SOAL, true)
            && (int) $b['diunggah_oleh'] === (int) $user['id'] && !$this->berkas->dipakaiSelainTugas($berkasId, $tugasId, null);
    }

    // ================================================================== pengumpulan (peserta)

    /**
     * POST /tugas/{id}/berkas (Peserta, multipart "file") — unggah file jawaban (PDF/JPG/JPEG/PNG/DOCX, maks. 10 MB).
     * Hanya bila peserta saat ini boleh mengirim jawaban tugas itu dengan metode Upload File.
     */
    public function unggahJawaban(array $user, int $id, Request $r): array
    {
        [$t, $akses] = $this->tugasPeserta($user, $id);
        $this->pastikanBolehKirim($t, $akses, $this->pengumpulan->milik($id, (int) $user['peserta_id']));
        if (!in_array('upload', self::metodeJawaban($t['metode']), true)) {
            throw HttpException::validasi(['metode' => 'Tugas ini hanya menerima jawaban dengan metode ' . self::METODE[$t['metode']] . '.']);
        }
        return ($this->simpanBerkas)($user, $r);
    }

    /**
     * POST /tugas/{id}/kumpul (Peserta) — { metode: ketik|upload, teks } atau { metode: "upload", berkasId }.
     * Hasil { pengumpulan, baru } (201 baru, 200 kirim ulang). Waktu & keterlambatan dihitung server.
     */
    public function kumpul(array $user, int $id, array $data): array
    {
        [$t, $akses] = $this->tugasPeserta($user, $id);
        $pid = (int) $user['peserta_id'];
        $this->pastikanBolehKirim($t, $akses, $this->pengumpulan->milik($id, $pid));

        $izin = self::metodeJawaban($t['metode']);
        $teks = Masukan::teks($data, 'teks');
        $berkasId = Masukan::terisi($data, 'berkasId') ? (Masukan::bulat($data, 'berkasId') ?? -1) : null;
        // Metode tidak dikirim → ditebak seperti kumpulkanTugas(): ada teks → ketik, ada file → upload
        $metode = Masukan::terisi($data, 'metode') ? Masukan::teks($data, 'metode') : ($teks !== '' ? 'ketik' : ($berkasId !== null ? 'upload' : $izin[0]));
        if (!in_array($metode, $izin, true)) {
            throw HttpException::validasi(['metode' => 'Tugas ini hanya menerima jawaban dengan metode ' . self::METODE[$t['metode']] . '.']);
        }
        if ($metode === 'ketik') {
            if (Masukan::panjang($teks) < 10) {
                throw HttpException::validasi(['teks' => 'Jawaban tugas minimal 10 karakter.']);
            }
            if (Masukan::panjang($teks) > 3000) {
                throw HttpException::validasi(['teks' => 'Jawaban tugas maksimal 3000 karakter.']);
            }
            $berkasId = null;
        } elseif ($berkasId === null) {
            throw HttpException::validasi(['file' => 'Pilih file jawaban terlebih dahulu.']);
        }

        try {
            [$pcId, $baru] = $this->transaksi(function () use ($id, $pid, $metode, $teks, $berkasId, $user) {
                // Satu peserta diproses satu per satu (klik ganda / dua tab) + status tugas terbaru
                $this->peserta->kunci($pid) ?? throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
                $t = $this->tugas->kunciBaca($id);
                $kelasId = $this->peserta->kelasAktifTerkunci($pid);
                if (!$t || $t['status'] === 'Draft' || $kelasId === null || $kelasId !== (int) $t['kelas_id']) {
                    throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
                }
                if ($t['status'] !== 'Aktif') {
                    throw HttpException::konflik(self::PESAN_DITUTUP);
                }
                if (!in_array($metode, self::metodeJawaban($t['metode']), true)) {
                    throw HttpException::validasi(['metode' => 'Tugas ini hanya menerima jawaban dengan metode ' . self::METODE[$t['metode']] . '.']);
                }
                $lama = $this->pengumpulan->milik($id, $pid, true);
                if ($lama && $lama['status'] === 'Dinilai') {
                    throw HttpException::konflik(self::PESAN_DINILAI);
                }
                if ($metode === 'upload' && !$this->berkasJawabanBoleh($user, $berkasId, $lama ? (int) $lama['id'] : null)) {
                    throw HttpException::validasi(['file' => 'File jawaban tidak ditemukan. Unggah ulang file (PDF/JPG/JPEG/PNG/DOCX, maks. 10 MB).']);
                }
                $isi = $metode === 'ketik' ? $teks : null;
                if ($lama) {
                    $this->pengumpulan->ubah((int) $lama['id'], $kelasId, $metode, $isi, $berkasId);
                    return [(int) $lama['id'], false];
                }
                return [$this->pengumpulan->tambah($id, $pid, $kelasId, $metode, $isi, $berkasId), true];
            });
        } catch (PDOException $e) {
            if (DbGalat::kunciDuplikat($e) === 'uq_pengumpulan') {
                // Tidak terjadi karena baris peserta dikunci; tetap ditangani agar tidak menjadi 500
                throw HttpException::konflik('Jawaban sedang dikirim dari tab lain. Muat ulang halaman, lalu coba lagi.');
            }
            throw $e;
        }
        return ['pengumpulan' => self::formatPengumpulan($this->pengumpulan->cari($pcId)), 'baru' => $baru];
    }

    /** File jawaban: milik pengunggah ini, jenisnya sah, dan tidak dipakai di tempat lain (selain pengumpulan ini sendiri). */
    private function berkasJawabanBoleh(array $user, int $berkasId, ?int $pengumpulanId): bool
    {
        $b = $berkasId > 0 ? $this->berkas->cari($berkasId) : null;
        return $b !== null && $b['path_simpan'] !== null && in_array($b['mime'], self::MIME_JAWABAN, true)
            && (int) $b['diunggah_oleh'] === (int) $user['id'] && !$this->berkas->dipakaiSelainTugas($berkasId, null, $pengumpulanId);
    }

    /** Aturan kirim (bolehKirim di renderTugasSaya): belum dinilai, tugas Aktif, pertemuan Berjalan. */
    private function pastikanBolehKirim(array $t, array $akses, ?array $milik): void
    {
        if ($milik && $milik['status'] === 'Dinilai') {
            throw HttpException::konflik(self::PESAN_DINILAI);
        }
        if ($t['status'] !== 'Aktif') {
            throw HttpException::konflik(self::PESAN_DITUTUP);
        }
        if (!$akses['bolehCatat']) {
            throw HttpException::forbidden($akses['alasan']);
        }
    }

    // ================================================================== pengumpulan & penilaian (Admin & pengampu)

    /**
     * GET /tugas/{id}/pengumpulan — getPengumpulanTugas() + getPemantauan('tugas'): semua peserta aktif kelas
     * (yang belum mengumpulkan juga tampil) + peserta yang sudah pindah kelas tetapi punya pengumpulan.
     */
    public function daftarPengumpulan(array $user, int $id): array
    {
        $t = $this->tugasKelola($user, $id);
        $kelasId = (int) $t['kelas_id'];
        $rekam = $this->pengumpulan->daftarTugas($id);
        $dariKelas = $this->peserta->daftar(['kelas' => $kelasId]);
        $ada = array_map(fn ($p) => (int) $p['id'], $dariKelas);
        $pindah = [];
        foreach (array_keys($rekam) as $pid) {
            if (!in_array($pid, $ada, true) && ($p = $this->peserta->cari($pid))) {
                $pindah[] = $p;
            }
        }
        $ditutup = $t['status'] === 'Ditutup';
        $baris = array_map(function ($p) use ($rekam, $kelasId, $ditutup) {
            $h = $rekam[(int) $p['id']] ?? null;
            $dinilai = $h && $h['status'] === 'Dinilai';
            return [
                'peserta'          => ['id' => (int) $p['id'], 'nis' => $p['nis'], 'nama' => $p['nama']],
                'kelasId'          => self::idAtauNull($p['kelas_id']),
                'status'           => !$h ? ($ditutup ? 'Tidak mengumpulkan' : 'Belum mengumpulkan') : ($dinilai ? 'Dinilai' : 'Perlu dinilai'),
                'statusPemantauan' => !$h ? ($ditutup ? 'Tidak Mengumpulkan' : 'Belum Mengumpulkan') : ($dinilai ? 'Sudah Dinilai' : 'Sudah Mengumpulkan'),
                'nilai'            => $dinilai ? (int) $h['nilai'] : null,
                'pengumpulan'      => $h ? self::formatPengumpulan($h) : null,
                'pindahKelas'      => $p['kelas_id'] === null || (int) $p['kelas_id'] !== $kelasId,
            ];
        }, [...$dariKelas, ...$pindah]);
        $dinilai = array_values(array_filter($baris, fn ($b) => $b['status'] === 'Dinilai'));
        $hitung = fn (string $s) => count(array_filter($baris, fn ($b) => $b['status'] === $s));
        $sudah = count(array_filter($baris, fn ($b) => $b['pengumpulan'] !== null));
        return [
            'tugas'             => self::format($t, $this->pengumpulan->hitungPerTugas([$id])[$id] ?? null),
            'statusList'        => self::STATUS_PENGUMPULAN,
            'statusPemantauan'  => self::STATUS_PEMANTAUAN,
            'baris'             => $baris,
            'ringkasan'         => [
                'peserta'      => count($dariKelas),
                'mengumpulkan' => $sudah,
                'perluDinilai' => $hitung('Perlu dinilai'),
                'dinilai'      => count($dinilai),
                'terlambat'    => count(array_filter($baris, fn ($b) => $b['pengumpulan'] !== null && $b['pengumpulan']['terlambat'])),
                'rataRata'     => $dinilai ? round(array_sum(array_column($dinilai, 'nilai')) / count($dinilai), 1) : null,
                // Bentuk ringkasan pemantauan (getPemantauan): sedang selalu 0 untuk tugas
                'terdaftar'    => count($dariKelas),
                'sudah'        => $sudah,
                'sedang'       => 0,
                'belum'        => count($baris) - $sudah,
                'bernilai'     => count($dinilai),
            ],
        ];
    }

    /**
     * PUT /pengumpulan/{id}/nilai (Admin & pengampu kelas tugasnya) — { nilai: 0–100 bulat, catatan ≤ 500 }.
     * Boleh diubah lagi (nilaiTugas). Penilai & waktu dicatat server.
     */
    public function nilai(array $user, int $id, array $data): array
    {
        $pc = $this->pengumpulan->cari($id);
        $t = $pc ? $this->tugas->cari((int) $pc['tugas_id']) : null;
        if (!$pc || !$t) {
            throw $user['role'] === 'admin' ? HttpException::notFound('Pengumpulan tugas tidak ditemukan.') : HttpException::forbidden(self::PESAN_NILAI_TIDAK_BOLEH);
        }
        try {
            $this->akses->pastikanKelolaKelas($user, (int) $t['kelas_id']);
        } catch (HttpException $e) {
            throw $e->getCode() === 404 ? $e : HttpException::forbidden(self::PESAN_NILAI_TIDAK_BOLEH);
        }
        $errors = [];
        $err = EvaluasiService::cekBulat($data, 'nilai', 'Nilai', 0, 100);
        if ($err !== '') {
            $errors['nilai'] = $err;
        }
        $catatan = Masukan::teks($data, 'catatan');
        if (Masukan::panjang($catatan) > 500) {
            $errors['catatan'] = 'Feedback maksimal 500 karakter.';
        }
        if ($errors) {
            throw HttpException::validasi($errors);
        }
        $nilai = (int) Masukan::bulat($data, 'nilai');
        $this->transaksi(function () use ($id, $nilai, $catatan, $user) {
            $this->pengumpulan->kunci($id) ?? throw HttpException::notFound('Pengumpulan tugas tidak ditemukan.');
            $this->pengumpulan->nilai($id, $nilai, $catatan !== '' ? $catatan : null, (int) $user['id'], (string) $user['nama']);
        });
        return ['pengumpulan' => self::formatPengumpulan($this->pengumpulan->cari($id))];
    }

    // ================================================================== berkas tugas (dipakai BerkasService)

    /**
     * Boleh membuka berkas ini lewat tugas?
     *  - dokumentasi soal: staf yang boleh melihat kelas tugasnya; peserta yang boleh membaca tugasnya (bukan Draft, kelasnya, jadwal terbuka);
     *  - file jawaban: peserta pemiliknya; Admin & pengampu kelas tugasnya.
     */
    public function bolehBerkas(array $user, int $berkasId): bool
    {
        foreach ($this->berkas->tugasPemakai($berkasId) as $tugasId) {
            try {
                if ($user['role'] === 'peserta') {
                    [, $akses] = $this->tugasPeserta($user, $tugasId);
                    if ($akses['bolehBaca']) {
                        return true;
                    }
                } else {
                    $this->tugasKelola($user, $tugasId, false);
                    return true;
                }
            } catch (HttpException) {
                // coba pemakai berikutnya
            }
        }
        foreach ($this->berkas->pengumpulanPemakai($berkasId) as $pc) {
            if ($user['role'] === 'peserta') {
                if ((int) $pc['peserta_id'] === (int) $user['peserta_id']) {
                    return true;
                }
                continue;
            }
            try {
                $this->tugasKelola($user, (int) $pc['tugas_id']);
                return true;
            } catch (HttpException) {
                // coba pemakai berikutnya
            }
        }
        return false;
    }

    // ================================================================== bantu

    /** Tugas yang boleh dikelola (Admin: 404 bila tidak ada; pengajar lain: 403). $kelola = false: cukup boleh melihat kelas. */
    private function tugasKelola(array $user, int $id, bool $kelola = true): array
    {
        $t = $this->tugas->cari($id);
        if (!$t || $user['role'] === 'peserta') {
            throw $t === null && $user['role'] === 'admin' ? HttpException::notFound('Data tugas tidak ditemukan. Mungkin sudah dihapus.')
                : HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        }
        $kelola ? $this->akses->pastikanKelolaKelas($user, (int) $t['kelas_id']) : $this->akses->pastikanKelas($user, (int) $t['kelas_id']);
        return $t;
    }

    /**
     * Tugas untuk PESERTA: bukan Draft, di kelas aktifnya. Selain itu 403 (keberadaan tugas lain tidak dibocorkan).
     *
     * @return array{0: array, 1: array} [tugas, akses jadwal pertemuan]
     */
    private function tugasPeserta(array $user, int $id): array
    {
        $t = $this->tugas->cari($id);
        if (!$t || $t['status'] === 'Draft' || $user['role'] !== 'peserta'
            || !$this->aksesRepo->pesertaTerdaftar((int) $user['peserta_id'], (int) $t['kelas_id'])) {
            throw HttpException::forbidden(self::PESAN_TIDAK_BOLEH);
        }
        return [$t, PertemuanService::aksesPeserta(self::idAtauNull($t['pertemuan_id']), $this->pertemuan->daftarKelas((int) $t['kelas_id']))];
    }

    private function kelasAktif(int $pesertaId): ?int
    {
        $id = $this->kelas->daftar(['peserta' => $pesertaId])[0]['id'] ?? null;
        return $id === null ? null : (int) $id;
    }

    /** Metode yang boleh dipakai peserta (metodeJawabanTugas). @return list<string> */
    private static function metodeJawaban(string $metode): array
    {
        return $metode === 'ketik' ? ['ketik'] : ($metode === 'upload' ? ['upload'] : ['ketik', 'upload']);
    }

    /** "2026-09-11T23:59" valid? (tanggal ada, jam 00–23, menit 00–59) — deadlineValid(). */
    public static function deadlineValid(string $teks): bool
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})$/', $teks, $m) === 1
            && PertemuanService::tanggalValid($m[1]) && (int) $m[2] < 24 && (int) $m[3] < 60;
    }

    private static function idAtauNull(mixed $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    private static function berkasJson(mixed $id, mixed $nama, mixed $ukuran, mixed $mime): ?array
    {
        return $id === null ? null : ['id' => (int) $id, 'nama' => (string) $nama, 'ukuran' => (int) $ukuran, 'tipe' => (string) $mime, 'url' => '/berkas/' . (int) $id];
    }

    /** Bentuk JSON = objek tugas frontend (deadline "YYYY-MM-DDTHH:MM"); fileSoal = metadata + URL unduh berizin. */
    public static function format(array $t, ?array $hitung = null): array
    {
        return [
            'id'          => (int) $t['id'],
            'kelasId'     => (int) $t['kelas_id'],
            'pertemuanId' => self::idAtauNull($t['pertemuan_id']),
            'judul'       => $t['judul'],
            'deskripsi'   => (string) ($t['deskripsi'] ?? ''),
            'soal'        => (string) ($t['soal'] ?? ''),
            'fileSoal'    => self::berkasJson($t['file_soal_id'], $t['file_nama'], $t['file_ukuran'], $t['file_mime']),
            'metode'      => $t['metode'],
            'deadline'    => $t['deadline'],
            'status'      => $t['status'],
            'pengumpulan' => ['total' => $hitung['total'] ?? 0, 'perluDinilai' => $hitung['perlu'] ?? 0],
        ];
    }

    /**
     * Untuk peserta: tanpa ringkasan pengumpulan kelas; + akses, status (statusItemPeserta) & pengumpulan miliknya.
     * Pertemuan Belum Dimulai → soal & dokumentasi soal belum ditampilkan.
     */
    private function formatPeserta(array $t, array $akses, ?array $milik): array
    {
        $hasil = self::format($t);
        unset($hasil['pengumpulan']);
        if (!$akses['bolehBaca']) {
            $hasil['soal'] = '';
            $hasil['fileSoal'] = null;
        }
        $dinilai = $milik && $milik['status'] === 'Dinilai';
        $alasan = $dinilai ? 'Tugas sudah dinilai pengajar. Jawaban tidak dapat diubah lagi.'
            : ($t['status'] !== 'Aktif' ? self::PESAN_DITUTUP : (!$akses['bolehCatat'] ? $akses['alasan'] : ''));
        $hasil['akses'] = ['jadwal' => $akses['status'], 'bolehBaca' => $akses['bolehBaca'], 'bolehKirim' => $alasan === '', 'alasan' => $alasan];
        $hasil['statusPeserta'] = !$milik ? ($t['status'] === 'Ditutup' ? 'Ditutup' : 'Belum dikumpulkan') : $milik['status'];
        $hasil['nilai'] = $dinilai ? (int) $milik['nilai'] : null;
        $hasil['pengumpulanSaya'] = $milik ? self::formatPengumpulan($milik) : null;
        return $hasil;
    }

    /** Bentuk JSON pengumpulan (pemetaan field hasil jenis 'tugas' di frontend). */
    public static function formatPengumpulan(array $p): array
    {
        $dinilai = $p['status'] === 'Dinilai';
        return [
            'id'          => (int) $p['id'],
            'tugasId'     => (int) $p['tugas_id'],
            'pesertaId'   => (int) $p['peserta_id'],
            'kelasId'     => (int) $p['kelas_id'],
            'metode'      => $p['metode'],
            'teks'        => (string) ($p['teks'] ?? ''),
            'file'        => self::berkasJson($p['berkas_id'], $p['file_nama'], $p['file_ukuran'], $p['file_mime']),
            'dikumpulkan' => $p['dikumpulkan'],
            'terlambat'   => (bool) (int) $p['terlambat'],
            'status'      => $p['status'],
            'nilai'       => $dinilai && $p['nilai'] !== null ? (int) $p['nilai'] : null,
            'catatan'     => $dinilai ? (string) ($p['catatan'] ?? '') : '',
            'dinilaiOleh' => $dinilai ? $p['dinilai_oleh_nama'] : null,
            'dinilaiPada' => $dinilai ? $p['dinilai_pada'] : null,
        ];
    }
}
