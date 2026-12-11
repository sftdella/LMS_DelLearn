<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\DbGalat;
use PDO;
use PDOException;
use Throwable;

/**
 * Menjalankan pekerjaan dalam satu transaksi: commit bila sukses, rollback bila ada kesalahan apa pun.
 * Deadlock/batas tunggu kunci (terjadi wajar saat beberapa admin mengubah data bersamaan) → seluruh transaksi
 * sudah dibatalkan database, lalu diulang otomatis (maks. 3 kali) sebelum menyerah dengan 409.
 */
trait Transaksi
{
    abstract protected function pdo(): PDO;

    /**
     * @template T
     * @param callable(): T $kerja harus aman diulang (semua efeknya di dalam transaksi)
     * @return T
     */
    protected function transaksi(callable $kerja): mixed
    {
        $pdo = $this->pdo();
        for ($coba = 1; ; $coba++) {
            $pdo->beginTransaction();
            try {
                $hasil = $kerja();
                $pdo->commit();
                return $hasil;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($e instanceof PDOException && DbGalat::bentrok($e) && $coba < 3) {
                    usleep(random_int(20_000, 80_000));   // jeda acak singkat agar transaksi yang bentrok tidak bertabrakan lagi
                    continue;
                }
                throw $e;
            }
        }
    }
}
