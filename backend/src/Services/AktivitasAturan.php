<?php

declare(strict_types=1);

namespace DelLearn\Services;

/**
 * Konten Aktivitas Interaktif (8 tipe) — sama dengan normalisasiKontenAktivitas(), validateKontenAktivitas(),
 * kataKalimat() dan nilaiAktivitas() di assets/js/script.js. Batas panjang yang tidak diatur frontend mengikuti
 * kolom database (keputusan B), mis. kalimat Susun Kata ≤ 255 karakter.
 *
 * Bentuk konten (sama dengan objek konten frontend; image_selection memakai gambarId untuk gambar unggahan):
 *   matching         { pasangan: [{kiri, kanan}] }
 *   drag_drop        { kategori: [nama], item: [{teks, kategori: indeks}] }
 *   ordering         { urutan: [langkah, urut benar] }
 *   true_false       { pernyataan: [{teks, benar, penjelasan}] }
 *   image_selection  { pertanyaan, pilihan: [{gambar (emoji), gambarId, label, benar}] }
 *   sentence_builder { kalimat: [{teks, pengecoh: [kata]}] }
 *   find_error       { butir: [{bagian: [teks], salah: indeks, koreksi, pilihanKoreksi: [teks], penjelasan}] }
 *   challenge        { durasiDetik } + soal (pilihan ganda) di evaluasi_soal
 */
final class AktivitasAturan
{
    public const TIPE = [
        'matching'         => 'Menjodohkan',
        'drag_drop'        => 'Kelompokkan (Drag & Drop)',
        'ordering'         => 'Susun Urutan',
        'true_false'       => 'Benar atau Salah',
        'image_selection'  => 'Pilih Gambar',
        'sentence_builder' => 'Susun Kata',
        'find_error'       => 'Cari Kesalahan',
        'challenge'        => 'Mini Challenge',
    ];
    public const MAKS_PER_PERTEMUAN = 5;

    /** teksRapi(): trim + spasi beruntun jadi satu. */
    public static function rapi(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? trim((string) preg_replace('/\s+/u', ' ', (string) $v)) : '';
    }

    private static function daftar(mixed $v): array
    {
        return array_map([self::class, 'rapi'], is_array($v) ? array_values($v) : []);
    }

    private static function bool(mixed $v): bool
    {
        return $v === true || $v === 'true';
    }

    private static function bulat(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v) {
            return (int) $v;
        }
        return is_string($v) && preg_match('/^\s*-?\d{1,4}\s*$/', $v) ? (int) trim($v) : null;
    }

    private static function obj(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    /** Kata-kata kalimat target (tanda baca menempel pada kata). */
    public static function kata(string $teks): array
    {
        $t = self::rapi($teks);
        return $t === '' ? [] : explode(' ', $t);
    }

    public static function normalisasi(string $tipe, mixed $k): array
    {
        $k = self::obj($k);
        return match ($tipe) {
            'matching' => ['pasangan' => array_map(fn ($p) => ['kiri' => self::rapi(self::obj($p)['kiri'] ?? ''), 'kanan' => self::rapi(self::obj($p)['kanan'] ?? '')],
                array_values(self::obj($k['pasangan'] ?? null)))],
            'drag_drop' => ['kategori' => self::daftar($k['kategori'] ?? null),
                'item' => array_map(fn ($it) => ['teks' => self::rapi(self::obj($it)['teks'] ?? ''), 'kategori' => self::bulat(self::obj($it)['kategori'] ?? null)],
                    array_values(self::obj($k['item'] ?? null)))],
            'ordering' => ['urutan' => self::daftar($k['urutan'] ?? null)],
            'true_false' => ['pernyataan' => array_map(fn ($p) => ['teks' => self::rapi(self::obj($p)['teks'] ?? ''), 'benar' => self::bool(self::obj($p)['benar'] ?? false),
                'penjelasan' => self::rapi(self::obj($p)['penjelasan'] ?? '')], array_values(self::obj($k['pernyataan'] ?? null)))],
            'image_selection' => ['pertanyaan' => self::rapi($k['pertanyaan'] ?? ''),
                'pilihan' => array_map(function ($p) {
                    $p = self::obj($p);
                    $gambarId = self::bulat($p['gambarId'] ?? null);
                    return ['gambar' => $gambarId !== null ? '' : (is_string($p['gambar'] ?? null) ? trim($p['gambar']) : ''), 'gambarId' => $gambarId,
                        'label' => self::rapi($p['label'] ?? ''), 'benar' => self::bool($p['benar'] ?? false)];
                }, array_values(self::obj($k['pilihan'] ?? null)))],
            'sentence_builder' => ['kalimat' => array_map(fn ($s) => ['teks' => self::rapi(self::obj($s)['teks'] ?? ''),
                'pengecoh' => array_values(array_filter(self::daftar(self::obj($s)['pengecoh'] ?? null), fn ($w) => $w !== ''))],
                array_values(self::obj($k['kalimat'] ?? null)))],
            'find_error' => ['butir' => array_map(function ($b) {
                $b = self::obj($b);
                return ['bagian' => self::daftar($b['bagian'] ?? null), 'salah' => self::bulat($b['salah'] ?? null), 'koreksi' => self::rapi($b['koreksi'] ?? ''),
                    'pilihanKoreksi' => array_values(array_filter(self::daftar($b['pilihanKoreksi'] ?? null), fn ($w) => $w !== '')),
                    'penjelasan' => self::rapi($b['penjelasan'] ?? '')];
            }, array_values(self::obj($k['butir'] ?? null)))],
            default => ['durasiDetik' => self::bulat($k['durasiDetik'] ?? null) ?? 60],
        };
    }

    private static function unik(array $list): bool
    {
        return count(array_unique(array_map('mb_strtolower', $list))) === count($list);
    }

    private static function lebih(array $list, int $maks): bool
    {
        foreach ($list as $x) {
            if (mb_strlen((string) $x) > $maks) {
                return true;
            }
        }
        return false;
    }

    private static function kosongPertama(array $list): ?int
    {
        foreach ($list as $i => $x) {
            if ($x === '' || $x === null) {
                return $i;
            }
        }
        return null;
    }

    /**
     * '' bila valid, atau pesan pertama yang jelas. $k sudah dinormalisasi; $soal = soal challenge (ternormalisasi).
     * Pemeriksaan kepemilikan gambar unggahan (gambarId) dilakukan EvaluasiService.
     */
    public static function validasi(string $tipe, array $k, array $soal = []): string
    {
        if (!isset(self::TIPE[$tipe])) {
            return 'Pilih tipe aktivitas.';
        }
        switch ($tipe) {
            case 'matching':
                $p = $k['pasangan'];
                if (count($p) < 3 || count($p) > 8) {
                    return 'Isi 3–8 pasangan.';
                }
                foreach ($p as $i => $x) {
                    if ($x['kiri'] === '' || $x['kanan'] === '') {
                        return 'Pasangan ' . ($i + 1) . ': sisi kiri dan kanan wajib diisi.';
                    }
                }
                if (!self::unik(array_column($p, 'kiri'))) {
                    return 'Isian sisi kiri tidak boleh kembar.';
                }
                if (!self::unik(array_column($p, 'kanan'))) {
                    return 'Isian sisi kanan tidak boleh kembar.';
                }
                return self::lebih([...array_column($p, 'kiri'), ...array_column($p, 'kanan')], 150) ? 'Setiap isian maksimal 150 karakter.' : '';
            case 'drag_drop':
                $kat = $k['kategori'];
                if (count($kat) < 2 || count($kat) > 4) {
                    return 'Isi 2–4 kelompok.';
                }
                if (self::kosongPertama($kat) !== null) {
                    return 'Nama setiap kelompok wajib diisi.';
                }
                if (!self::unik($kat)) {
                    return 'Nama kelompok tidak boleh kembar.';
                }
                $item = $k['item'];
                if (count($item) < 4 || count($item) > 12) {
                    return 'Isi 4–12 kartu.';
                }
                if (($i = self::kosongPertama(array_column($item, 'teks'))) !== null) {
                    return 'Kartu ' . ($i + 1) . ': teks wajib diisi.';
                }
                foreach ($item as $i => $x) {
                    if ($x['kategori'] === null || $x['kategori'] < 0 || $x['kategori'] >= count($kat)) {
                        return 'Kartu ' . ($i + 1) . ': pilih kelompok yang benar.';
                    }
                }
                if (!self::unik(array_column($item, 'teks'))) {
                    return 'Teks kartu tidak boleh kembar.';
                }
                foreach ($kat as $i => $nama) {
                    if (!in_array($i, array_column($item, 'kategori'), true)) {
                        return "Kelompok \"{$nama}\" belum memiliki kartu.";
                    }
                }
                return self::lebih([...$kat, ...array_column($item, 'teks')], 120) ? 'Setiap isian maksimal 120 karakter.' : '';
            case 'ordering':
                $u = $k['urutan'];
                if (count($u) < 3 || count($u) > 8) {
                    return 'Isi 3–8 langkah.';
                }
                if (($i = self::kosongPertama($u)) !== null) {
                    return 'Langkah ' . ($i + 1) . ' wajib diisi.';
                }
                if (!self::unik($u)) {
                    return 'Langkah tidak boleh kembar.';
                }
                return self::lebih($u, 150) ? 'Setiap langkah maksimal 150 karakter.' : '';
            case 'true_false':
                $p = $k['pernyataan'];
                if (count($p) < 3 || count($p) > 8) {
                    return 'Isi 3–8 pernyataan.';
                }
                foreach ($p as $i => $x) {
                    if (mb_strlen($x['teks']) < 5) {
                        return 'Pernyataan ' . ($i + 1) . ': minimal 5 karakter.';
                    }
                }
                return self::lebih([...array_column($p, 'teks'), ...array_column($p, 'penjelasan')], 250) ? 'Pernyataan dan penjelasan maksimal 250 karakter.' : '';
            case 'image_selection':
                if (mb_strlen($k['pertanyaan']) < 5) {
                    return 'Pertanyaan wajib diisi (minimal 5 karakter).';
                }
                if (mb_strlen($k['pertanyaan']) > 255) {
                    return 'Pertanyaan maksimal 255 karakter.';
                }
                $p = $k['pilihan'];
                if (count($p) < 3 || count($p) > 8) {
                    return 'Isi 3–8 kartu pilihan.';
                }
                foreach ($p as $i => $x) {
                    if (($x['gambar'] === '' && $x['gambarId'] === null) || $x['label'] === '') {
                        return 'Kartu ' . ($i + 1) . ': gambar (emoji atau unggahan) dan keterangan wajib diisi.';
                    }
                }
                if (!in_array(true, array_column($p, 'benar'), true)) {
                    return 'Tandai minimal 1 kartu yang benar.';
                }
                if (!in_array(false, array_column($p, 'benar'), true)) {
                    return 'Harus ada minimal 1 kartu yang salah.';
                }
                if (self::lebih(array_column($p, 'label'), 120)) {
                    return 'Keterangan kartu maksimal 120 karakter.';
                }
                return self::lebih(array_column($p, 'gambar'), 255) ? 'Gambar (emoji) maksimal 255 karakter.' : '';
            case 'sentence_builder':
                $kal = $k['kalimat'];
                if (count($kal) < 1 || count($kal) > 5) {
                    return 'Isi 1–5 kalimat.';
                }
                foreach ($kal as $i => $s) {
                    $no = 'Kalimat ' . ($i + 1);
                    $kata = self::kata($s['teks']);
                    if (count($kata) < 3 || count($kata) > 12) {
                        return "{$no}: harus terdiri dari 3–12 kata.";
                    }
                    if (count($s['pengecoh']) > 3) {
                        return "{$no}: maksimal 3 kata pengecoh.";
                    }
                    $kecil = array_map('mb_strtolower', $kata);
                    foreach ($s['pengecoh'] as $w) {
                        if (in_array(mb_strtolower($w), $kecil, true)) {
                            return "{$no}: kata pengecoh tidak boleh sama dengan kata di kalimat.";
                        }
                    }
                    if (mb_strlen($s['teks']) > 255 || self::lebih($s['pengecoh'], 255)) {
                        return "{$no}: kalimat dan kata pengecoh maksimal 255 karakter.";
                    }
                }
                return '';
            case 'find_error':
                $butir = $k['butir'];
                if (count($butir) < 1 || count($butir) > 5) {
                    return 'Isi 1–5 pernyataan.';
                }
                foreach ($butir as $i => $b) {
                    $no = 'Pernyataan ' . ($i + 1);
                    if (count($b['bagian']) < 2 || count($b['bagian']) > 6) {
                        return "{$no}: bagi teks menjadi 2–6 bagian.";
                    }
                    if (self::kosongPertama($b['bagian']) !== null) {
                        return "{$no}: setiap bagian wajib diisi.";
                    }
                    if ($b['salah'] === null || $b['salah'] < 0 || $b['salah'] >= count($b['bagian'])) {
                        return "{$no}: pilih bagian yang salah.";
                    }
                    if ($b['koreksi'] === '') {
                        return "{$no}: koreksi wajib diisi.";
                    }
                    if (mb_strtolower($b['koreksi']) === mb_strtolower($b['bagian'][$b['salah']])) {
                        return "{$no}: koreksi harus berbeda dari bagian yang salah.";
                    }
                    if (count($b['pilihanKoreksi']) > 3) {
                        return "{$no}: maksimal 3 pilihan koreksi pengecoh.";
                    }
                    foreach ($b['pilihanKoreksi'] as $x) {
                        if (mb_strtolower($x) === mb_strtolower($b['koreksi'])) {
                            return "{$no}: pilihan pengecoh tidak boleh sama dengan koreksi.";
                        }
                    }
                    if (self::lebih([...$b['bagian'], $b['koreksi'], ...$b['pilihanKoreksi'], $b['penjelasan']], 255)) {
                        return "{$no}: setiap bagian, koreksi, dan penjelasan maksimal 255 karakter.";
                    }
                }
                return '';
            default:
                $d = $k['durasiDetik'];
                if ($d < 30 || $d > 300) {
                    return 'Waktu tantangan harus antara 30–300 detik.';
                }
                if (count($soal) < 3 || count($soal) > 10) {
                    return 'Isi 3–10 soal tantangan.';
                }
                return SoalAturan::validasiDaftar($soal);
        }
    }

    /**
     * Konten (bentuk frontend, DENGAN kunci) dari baris database — untuk Admin/Pengajar dan pembanding perubahan.
     *
     * @param array $baris hasil AktivitasRepository::baris()
     */
    public static function dariBaris(string $tipe, array $e, array $baris): array
    {
        $item = $baris['item'];
        $opsi = fn (array $it, string $jenis) => array_values(array_filter($baris['opsi'][(int) $it['id']] ?? [], fn ($o) => $o['jenis'] === $jenis));
        switch ($tipe) {
            case 'matching':
                return ['pasangan' => array_map(fn ($it) => ['kiri' => (string) $it['teks'], 'kanan' => (string) $it['teks_pasangan']], $item)];
            case 'drag_drop':
                $posisi = [];
                foreach ($baris['kategori'] as $i => $k) {
                    $posisi[(int) $k['id']] = $i;
                }
                return ['kategori' => array_map(fn ($k) => $k['nama'], $baris['kategori']),
                    'item' => array_map(fn ($it) => ['teks' => (string) $it['teks'], 'kategori' => $posisi[(int) $it['kategori_id']] ?? null], $item)];
            case 'ordering':
                return ['urutan' => array_map(fn ($it) => (string) $it['teks'], $item)];
            case 'true_false':
                return ['pernyataan' => array_map(fn ($it) => ['teks' => (string) $it['teks'], 'benar' => (int) $it['kunci_benar'] === 1,
                    'penjelasan' => (string) ($it['penjelasan'] ?? '')], $item)];
            case 'image_selection':
                return ['pertanyaan' => (string) ($e['aktivitas_pertanyaan'] ?? ''), 'pilihan' => array_map(fn ($it) => [
                    'gambar' => $it['gambar_berkas_id'] !== null ? '' : (string) $it['gambar'],
                    'gambarId' => $it['gambar_berkas_id'] !== null ? (int) $it['gambar_berkas_id'] : null,
                    'label' => (string) $it['teks'], 'benar' => (int) $it['kunci_benar'] === 1], $item)];
            case 'sentence_builder':
                return ['kalimat' => array_map(fn ($it) => ['teks' => (string) $it['teks'], 'pengecoh' => array_map(fn ($o) => $o['teks'], $opsi($it, 'kata_pengecoh'))], $item)];
            case 'find_error':
                return ['butir' => array_map(function ($it) use ($opsi) {
                    $bagian = $opsi($it, 'bagian');
                    $salah = null;
                    foreach ($bagian as $i => $o) {
                        if ((int) $o['is_kunci'] === 1) {
                            $salah = $i;
                        }
                    }
                    return ['bagian' => array_map(fn ($o) => $o['teks'], $bagian), 'salah' => $salah, 'koreksi' => (string) $it['teks_pasangan'],
                        'pilihanKoreksi' => array_map(fn ($o) => $o['teks'], $opsi($it, 'koreksi_pengecoh')), 'penjelasan' => (string) ($it['penjelasan'] ?? '')];
                }, $item)];
            default:
                return ['durasiDetik' => (int) ($e['durasi_detik'] ?? 60)];
        }
    }

    /** Banyaknya butir yang dinilai (jumlahButirAktivitas). */
    public static function jumlahButir(string $tipe, array $k, int $jumlahSoal = 0): int
    {
        return match ($tipe) {
            'matching' => count($k['pasangan'] ?? []), 'drag_drop' => count($k['item'] ?? []), 'ordering' => count($k['urutan'] ?? []),
            'true_false' => count($k['pernyataan'] ?? []), 'image_selection' => count($k['pilihan'] ?? []),
            'sentence_builder' => count($k['kalimat'] ?? []), 'find_error' => count($k['butir'] ?? []),
            default => $jumlahSoal,
        };
    }
}
