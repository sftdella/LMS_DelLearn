<?php

declare(strict_types=1);

namespace DelLearn\Core;

/**
 * Pembaca nilai dari body JSON dengan aturan yang sama seperti normalisasi*() di assets/js/script.js:
 * teks di-trim, spasi ganda dirapikan (bila diminta), angka diterima sebagai number JSON atau teks angka.
 */
final class Masukan
{
    /** Teks (trim). Nilai bukan teks/angka → ''. */
    public static function teks(array $data, string $kunci): string
    {
        $v = $data[$kunci] ?? '';
        return is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : '';
    }

    /** Teks dengan spasi beruntun dijadikan satu (seperti .replace(/\s+/g, ' ')). */
    public static function teksRapi(array $data, string $kunci): string
    {
        return (string) preg_replace('/\s+/u', ' ', self::teks($data, $kunci));
    }

    /** Ada isian (kunci ada dan bukan teks kosong)? */
    public static function terisi(array $data, string $kunci): bool
    {
        return self::teks($data, $kunci) !== '';
    }

    /**
     * Bilangan bulat seperti Number.isInteger(Number(teks)): 12, "12", " 12 ", 12.0 → 12.
     * Kosong / bukan bulat → null.
     */
    public static function bulat(array $data, string $kunci): ?int
    {
        $v = $data[$kunci] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) === $v && abs($v) < PHP_INT_MAX) {
            return (int) $v;
        }
        if (is_string($v) && preg_match('/^\s*-?\d{1,18}\s*$/', $v)) {
            return (int) trim($v);
        }
        return null;
    }

    public static function panjang(string $teks): int
    {
        return mb_strlen($teks);
    }

    /**
     * Nama orang (peserta, pengajar, akun): diawali huruf, lalu hanya huruf (termasuk huruf beraksen), spasi,
     * titik, apostrof (' atau ’), dan tanda hubung. Contoh sah: "Della Putri A.", "A'isyah", "Siti Nur-Aini".
     * Sama dengan POLA_NAMA_ORANG di assets/js/script.js.
     */
    public const POLA_NAMA_ORANG = "/^\\p{L}[\\p{L}\\p{M} .'\u{2019}\\-]*$/u";
    public const PESAN_NAMA_ORANG = "Nama hanya boleh berisi huruf, spasi, titik (.), apostrof ('), dan tanda hubung (-).";

    public static function namaOrangSah(string $nama): bool
    {
        return preg_match(self::POLA_NAMA_ORANG, $nama) === 1;
    }
}
