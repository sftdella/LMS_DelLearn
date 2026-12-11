<?php

declare(strict_types=1);

namespace DelLearn\Core;

use PDOException;

/** Mengenali kesalahan database yang wajar terjadi saat beberapa pengguna mengubah data bersamaan. */
final class DbGalat
{
    /** Nama index UNIQUE yang dilanggar (mis. "uq_kelas_nama"), atau null bila bukan pelanggaran unik. */
    public static function kunciDuplikat(PDOException $e): ?string
    {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            return null;
        }
        return preg_match("/for key '(?:[^'.]+\\.)?([^']+)'/", $e->getMessage(), $m) ? $m[1] : '';
    }

    /** Deadlock (1213) atau batas tunggu kunci (1205): transaksi dibatalkan database, aman untuk dicoba lagi. */
    public static function bentrok(PDOException $e): bool
    {
        return in_array($e->errorInfo[1] ?? null, [1205, 1213], true);
    }
}
