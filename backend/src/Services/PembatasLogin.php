<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\HttpException;
use PDO;
use Throwable;

/**
 * Pembatas percobaan login gagal (T-1). Dipakai POST /auth/login dan POST /auth/ganti-password.
 *
 * Dua penghitung untuk setiap percobaan gagal:
 *   - akun      : ID akun bila identitas terdaftar, sehingga email dan ID Pengguna akun yang sama
 *                 berbagi satu penghitung; identitas tidak terdaftar memakai jenis "identitas"
 *                 (sudah huruf kecil + trim), jadi variasi huruf besar/kecil tidak membuat penghitung baru.
 *                 Batas & pesan SAMA untuk keduanya, sehingga terdaftar/tidaknya email tidak bocor.
 *   - ip        : REMOTE_ADDR. Batas jauh lebih longgar (satu sekolah dapat memakai satu IP).
 * Batas tercapai → terkunci selama LOGIN_KUNCI_MENIT: semua percobaan dijawab 429 + Retry-After
 * SEBELUM password diperiksa (password benar pun ditolak sampai waktu tunggu habis).
 * Login berhasil menghapus penghitung akun; penghitung IP tidak dihapus (agar penyerang yang memiliki
 * satu akun sah tidak dapat mengosongkannya), tetapi kedaluwarsa sendiri setelah jendela waktu.
 * Tidak ada email, username, IP, atau password yang disimpan: kunci = SHA-256.
 */
final class PembatasLogin
{
    public const PESAN = 'Terlalu banyak percobaan masuk yang gagal. Coba lagi dalam %d menit.';

    private int $batasAkun;
    private int $batasIp;
    private int $jendela;   // detik
    private int $kunci;     // detik

    public function __construct(private readonly PDO $pdo, ?array $config = null)
    {
        $c = $config ?? dellearn_config();
        $angka = static fn ($v, int $bawaan, int $min, int $maks) => max($min, min($maks, (int) ($v ?? $bawaan) ?: $bawaan));
        $this->batasAkun = $angka($c['LOGIN_BATAS_AKUN'] ?? null, 5, 1, 10_000);
        $this->batasIp = $angka($c['LOGIN_BATAS_IP'] ?? null, 50, 1, 100_000);
        $this->jendela = $angka($c['LOGIN_JENDELA_MENIT'] ?? null, 15, 1, 1440) * 60;
        $this->kunci = $angka($c['LOGIN_KUNCI_MENIT'] ?? null, 15, 1, 1440) * 60;
    }

    /**
     * Kunci penghitung untuk satu percobaan.
     *
     * @return list<array{0: string, 1: string}> pasangan [jenis, sha256]
     */
    public static function kunci(?int $akunId, string $identitas, string $ip): array
    {
        $pertama = $akunId !== null
            ? ['akun', hash('sha256', 'akun:' . $akunId)]
            : ['identitas', hash('sha256', 'identitas:' . strtolower(trim($identitas)))];
        return [$pertama, ['ip', hash('sha256', 'ip:' . strtolower($ip))]];
    }

    /** Tolak (429) bila salah satu kunci sedang terkunci. */
    public function pastikanTidakTerkunci(array $kunci): void
    {
        $syarat = [];
        $nilai = [];
        foreach ($kunci as [$jenis, $hash]) {
            $syarat[] = '(jenis = ? AND kunci = ?)';
            array_push($nilai, $jenis, $hash);
        }
        $st = $this->pdo->prepare('SELECT MAX(TIMESTAMPDIFF(SECOND, NOW(), terkunci_sampai)) FROM login_percobaan
            WHERE terkunci_sampai > NOW() AND (' . implode(' OR ', $syarat) . ')');
        $st->execute($nilai);
        $sisa = (int) $st->fetchColumn();
        if ($sisa > 0) {
            throw new HttpException(429, sprintf(self::PESAN, (int) ceil($sisa / 60)), [], ['Retry-After' => (string) $sisa]);
        }
    }

    /** Catat satu percobaan gagal di setiap kunci (atomik per kunci: baris dikunci FOR UPDATE). */
    public function catatGagal(array $kunci): void
    {
        foreach ($kunci as [$jenis, $hash]) {
            $batas = $jenis === 'ip' ? $this->batasIp : $this->batasAkun;
            $milikSendiri = !$this->pdo->inTransaction();
            if ($milikSendiri) {
                $this->pdo->beginTransaction();
            }
            try {
                $this->pdo->prepare('INSERT IGNORE INTO login_percobaan (jenis, kunci, gagal, mulai_pada) VALUES (?, ?, 0, NOW())')
                    ->execute([$jenis, $hash]);
                $st = $this->pdo->prepare('SELECT gagal,
                        (mulai_pada <= NOW() - INTERVAL :jendela SECOND) AS jendela_habis,
                        (terkunci_sampai IS NOT NULL AND terkunci_sampai <= NOW()) AS kunci_usai
                    FROM login_percobaan WHERE jenis = :jenis AND kunci = :hash FOR UPDATE');
                $st->bindValue('jendela', $this->jendela, PDO::PARAM_INT);
                $st->bindValue('jenis', $jenis);
                $st->bindValue('hash', $hash);
                $st->execute();
                $b = $st->fetch();
                $mulaiBaru = (int) $b['jendela_habis'] === 1 || (int) $b['kunci_usai'] === 1;
                $gagal = $mulaiBaru ? 1 : min(65_535, (int) $b['gagal'] + 1);
                // Keputusan dihitung di PHP (parameter terikat dibandingkan MariaDB sebagai teks: '2' >= '1000')
                $kunciSekarang = $gagal >= $batas;
                $st = $this->pdo->prepare('UPDATE login_percobaan SET gagal = :gagal,
                        mulai_pada = CASE WHEN :mulai_baru = 1 THEN NOW() ELSE mulai_pada END,
                        terkunci_sampai = CASE WHEN :kunci = 1 THEN NOW() + INTERVAL :detik SECOND
                            WHEN :hapus = 1 THEN NULL ELSE terkunci_sampai END
                    WHERE jenis = :jenis AND kunci = :hash');
                $st->bindValue('gagal', $gagal, PDO::PARAM_INT);
                $st->bindValue('mulai_baru', (int) $mulaiBaru, PDO::PARAM_INT);
                $st->bindValue('kunci', (int) $kunciSekarang, PDO::PARAM_INT);
                $st->bindValue('detik', $this->kunci, PDO::PARAM_INT);
                $st->bindValue('hapus', (int) $mulaiBaru, PDO::PARAM_INT);
                $st->bindValue('jenis', $jenis);
                $st->bindValue('hash', $hash);
                $st->execute();
                if ($milikSendiri) {
                    $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($milikSendiri && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
        // Pembersihan sesekali: baris yang sudah lama tidak dipakai dan tidak sedang terkunci
        if (random_int(1, 50) === 1) {
            $this->pdo->exec('DELETE FROM login_percobaan WHERE updated_at < NOW() - INTERVAL 1 DAY
                AND (terkunci_sampai IS NULL OR terkunci_sampai < NOW())');
        }
    }

    /** Login berhasil: hapus penghitung akun (IP tetap, kedaluwarsa sendiri). */
    public function berhasil(array $kunci): void
    {
        foreach ($kunci as [$jenis, $hash]) {
            if ($jenis !== 'ip') {
                $this->pdo->prepare('DELETE FROM login_percobaan WHERE jenis = ? AND kunci = ?')->execute([$jenis, $hash]);
            }
        }
    }
}
