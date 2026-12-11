<?php

declare(strict_types=1);

namespace DelLearn\Services;

/**
 * Aturan soal (Pilihan Ganda / Benar-Salah / Menjodohkan) — sama dengan normalisasiSoal(), validateSoal(),
 * validateSoalList(), jawabanBenar() dan nilaiJawaban() di assets/js/script.js, serta hashSoal() di
 * database/migrations/import_localstorage.php (hash harus sama agar soal bank/migrasi dapat dikenali).
 *
 * Bentuk soal (sama dengan objek soal frontend):
 *   pg/bs : { tipe, teks, opsi: [teks…], kunci: indeks, pembahasan }
 *   jodoh : { tipe, teks, kiri: [teks…], opsi: [teks kanan, urut abjad], kunci: [indeks opsi per kiri], pembahasan }
 */
final class SoalAturan
{
    public const TIPE = ['pg' => 'Pilihan Ganda', 'bs' => 'Benar/Salah', 'jodoh' => 'Menjodohkan'];
    public const BATAS_SOAL = 100;
    public const JODOH_MIN = 2;
    public const JODOH_MAKS = 6;

    /** Teks: trim saja (soal tidak dirapikan spasinya, sama dengan normalisasiSoal). */
    private static function teks(mixed $v): string
    {
        return is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : '';
    }

    /** Kunci jawaban pg/bs: null bila kosong / bukan bilangan bulat (kunci kosong TIDAK dianggap 0 = A). */
    private static function kunciIndeks(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v) {
            return (int) $v;
        }
        if (is_string($v) && preg_match('/^\s*-?\d{1,3}\s*$/', $v)) {
            return (int) trim($v);
        }
        return null;
    }

    /** Normalisasi satu soal kiriman pengguna. Tipe tidak dikenal dikembalikan apa adanya (ditolak validasi). */
    public static function normalisasi(array $s): array
    {
        $tipe = is_string($s['tipe'] ?? null) ? $s['tipe'] : '';
        $hasil = ['tipe' => $tipe, 'teks' => self::teks($s['teks'] ?? ''), 'pembahasan' => self::teks($s['pembahasan'] ?? '')];
        if ($tipe === 'jodoh') {
            $pasangan = is_array($s['pasangan'] ?? null) ? $s['pasangan'] : [];
            if (!$pasangan && is_array($s['kiri'] ?? null)) {
                foreach ($s['kiri'] as $i => $kiri) {
                    $pasangan[] = ['kiri' => $kiri, 'kanan' => $s['opsi'][$s['kunci'][$i] ?? -1] ?? ''];
                }
            }
            $rapi = array_map(fn ($p) => ['kiri' => self::teks(is_array($p) ? ($p['kiri'] ?? '') : ''),
                'kanan' => self::teks(is_array($p) ? ($p['kanan'] ?? '') : '')], array_values($pasangan));
            $opsi = array_values(array_unique(array_column($rapi, 'kanan')));
            usort($opsi, fn ($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)) ?: strcmp($a, $b));
            $hasil['kiri'] = array_column($rapi, 'kiri');
            $hasil['opsi'] = $opsi;
            $hasil['kunci'] = array_map(fn ($p) => (int) array_search($p['kanan'], $opsi, true), $rapi);
            return $hasil;
        }
        $hasil['opsi'] = $tipe === 'bs' ? ['Benar', 'Salah']
            : array_map(fn ($o) => self::teks($o), is_array($s['opsi'] ?? null) ? array_values($s['opsi']) : []);
        $hasil['kunci'] = self::kunciIndeks($s['kunci'] ?? null);
        return $hasil;
    }

    /**
     * Validasi satu soal (sudah dinormalisasi). Hasil: [field => pesan], kosong bila valid.
     * $opsiWajib: jumlah pilihan PG yang wajib (null = 2–4).
     */
    public static function validasi(array $s, bool $bolehJodoh = false, ?int $opsiWajib = null): array
    {
        $e = [];
        if (!isset(self::TIPE[$s['tipe']])) {
            return ['tipe' => 'Pilih tipe soal.'];
        }
        if ($s['tipe'] === 'jodoh' && !$bolehJodoh) {
            return ['tipe' => 'Soal menjodohkan hanya tersedia untuk Aktivitas Interaktif.'];
        }
        $panjang = mb_strlen($s['teks']);
        if ($panjang < 5) {
            $e['teks'] = $s['teks'] !== '' ? 'Pertanyaan minimal 5 karakter.' : 'Pertanyaan wajib diisi.';
        } elseif ($panjang > 1000) {
            $e['teks'] = 'Pertanyaan maksimal 1000 karakter.';
        }
        if (mb_strlen($s['pembahasan']) > 1000) {
            $e['pembahasan'] = 'Pembahasan maksimal 1000 karakter.';
        }
        if ($s['tipe'] === 'jodoh') {
            $n = count($s['kiri']);
            $kanan = array_map(fn ($k) => $s['opsi'][$k] ?? '', $s['kunci']);
            if ($n < self::JODOH_MIN || $n > self::JODOH_MAKS) {
                $e['pasangan'] = 'Isi ' . self::JODOH_MIN . '–' . self::JODOH_MAKS . ' pasangan.';
            } elseif (in_array('', $s['kiri'], true) || in_array('', $kanan, true)) {
                $e['pasangan'] = 'Setiap pasangan wajib diisi di kedua sisi.';
            } elseif (count(array_unique(array_map('mb_strtolower', $s['kiri']))) !== $n) {
                $e['pasangan'] = 'Pernyataan di sisi kiri tidak boleh kembar.';
            } elseif (count(array_unique(array_map('mb_strtolower', $kanan))) !== $n) {
                $e['pasangan'] = 'Pasangan di sisi kanan tidak boleh kembar.';
            } elseif (max(array_map('mb_strlen', [...$s['kiri'], ...$kanan])) > 200) {
                $e['pasangan'] = 'Setiap isian pasangan maksimal 200 karakter.';
            }
            return $e;
        }
        if ($s['tipe'] === 'pg') {
            $jumlah = count($s['opsi']);
            if ($opsiWajib !== null && $jumlah !== $opsiWajib) {
                $e['opsi'] = "Isi {$opsiWajib} pilihan jawaban.";
            } elseif ($jumlah < 2 || $jumlah > 4) {
                $e['opsi'] = 'Pilihan jawaban harus 2–4.';
            } elseif (in_array('', $s['opsi'], true)) {
                $e['opsi'] = 'Semua pilihan jawaban wajib diisi.';
            } elseif (count(array_unique(array_map('mb_strtolower', $s['opsi']))) !== $jumlah) {
                $e['opsi'] = 'Pilihan jawaban tidak boleh kembar.';
            } elseif (max(array_map('mb_strlen', $s['opsi'])) > 300) {
                $e['opsi'] = 'Setiap pilihan jawaban maksimal 300 karakter.';
            }
        }
        if ($s['kunci'] === null || $s['kunci'] < 0 || $s['kunci'] >= count($s['opsi'])) {
            $e['kunci'] = 'Pilih jawaban yang benar.';
        }
        return $e;
    }

    /**
     * Validasi daftar soal: '' bila valid, atau pesan pertama "Soal n: …" (sama dengan validateSoalList).
     * Daftar kosong → 'Tambahkan minimal 1 soal.'
     */
    public static function validasiDaftar(array $list, bool $bolehJodoh = false): string
    {
        if (!$list) {
            return 'Tambahkan minimal 1 soal.';
        }
        if (count($list) > self::BATAS_SOAL) {
            return 'Maksimal ' . self::BATAS_SOAL . ' soal.';
        }
        foreach (array_values($list) as $i => $s) {
            $e = self::validasi($s, $bolehJodoh);
            foreach (['tipe', 'teks', 'opsi', 'pasangan', 'kunci', 'pembahasan'] as $f) {
                if (isset($e[$f])) {
                    return 'Soal ' . ($i + 1) . ': ' . mb_strtolower(mb_substr($e[$f], 0, 1)) . mb_substr($e[$f], 1);
                }
            }
        }
        return '';
    }

    /** SHA-256 isi soal — SAMA dengan hashSoal() (migrasi) & generate-bank-soal.js. */
    public static function hash(array $s): string
    {
        $d = $s['tipe'] === 'jodoh'
            ? [$s['tipe'], $s['teks'], $s['kiri'], $s['opsi'], $s['kunci'], $s['pembahasan']]
            : [$s['tipe'], $s['teks'], $s['opsi'], $s['kunci'], $s['pembahasan']];
        return hash('sha256', json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS));
    }

    /**
     * Soal dari baris database (soal + opsi_jawaban urut) → bentuk soal frontend (+ id, ref).
     *
     * @param list<array> $opsi baris opsi_jawaban urut `urutan`
     */
    public static function dariBaris(array $soal, array $opsi): array
    {
        $hasil = ['id' => (int) $soal['id'], 'tipe' => $soal['tipe'], 'teks' => $soal['teks'], 'pembahasan' => (string) ($soal['pembahasan'] ?? '')];
        if ($soal['tipe'] === 'jodoh') {
            $kanan = array_values(array_unique(array_column($opsi, 'teks')));
            usort($kanan, fn ($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)) ?: strcmp($a, $b));
            $hasil['kiri'] = array_map(fn ($o) => (string) $o['teks_kiri'], $opsi);
            $hasil['opsi'] = $kanan;
            $hasil['kunci'] = array_map(fn ($o) => (int) array_search($o['teks'], $kanan, true), $opsi);
        } else {
            $hasil['opsi'] = array_map(fn ($o) => $o['teks'], $opsi);
            $kunci = null;
            foreach ($opsi as $i => $o) {
                if ((int) $o['is_benar'] === 1) {
                    $kunci = $i;
                }
            }
            $hasil['kunci'] = $kunci;
        }
        if (!empty($soal['ref_bank'])) {
            $hasil['ref'] = $soal['ref_bank'];
        }
        return $hasil;
    }

    /** Skor 0–100 bulat (Math.round(benar / total × 100)). */
    public static function skor(int $benar, int $total): int
    {
        return $total > 0 ? (int) floor($benar / $total * 100 + 0.5) : 0;
    }
}
