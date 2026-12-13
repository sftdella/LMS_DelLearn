<?php

declare(strict_types=1);

namespace DelLearn\Core;

use PDO;
use RuntimeException;

/**
 * Penyimpanan session PHP di tabel MySQL `sesi_php` (SESSION_DRIVER=database) — untuk deployment container
 * (Vercel) yang filesystem-nya tidak permanen dan dapat berpindah instance. Login tetap berlaku walau container
 * dimulai ulang. Cookie, strict mode, batas idle, regenerasi ID, dan CSRF tetap diatur Session.php seperti biasa.
 *
 *  - ID session TIDAK disimpan apa adanya: kolom id = SHA-256(ID). Bocornya isi tabel tidak dapat dipakai untuk
 *    membajak session.
 *  - Penguncian per session memakai GET_LOCK MySQL (meniru kunci file session PHP) agar request bersamaan dari
 *    satu pengguna tidak saling menimpa isi session. Kunci dilepas saat session ditutup.
 *  - validateId(): strict mode — ID kiriman browser yang tidak ada di database ditolak (PHP membuat ID baru).
 */
final class SesiDatabase implements \SessionHandlerInterface, \SessionIdInterface, \SessionUpdateTimestampHandlerInterface
{
    /** ID session baru: 288 bit acak (CSPRNG), 48 karakter [A-Za-z0-9,-] — sama kuatnya dengan pengaturan file session. */
    public function create_sid(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(36)), '+/', ',-'), '=');
    }

    /** @var array<string, true> nama kunci GET_LOCK yang sedang dipegang */
    private array $kunci = [];

    public function __construct(private readonly PDO $pdo, private readonly int $umurDetik)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        foreach (array_keys($this->kunci) as $nama) {
            $st = $this->pdo->prepare('SELECT RELEASE_LOCK(:n)');
            $st->execute(['n' => $nama]);
            $st->closeCursor();
        }
        $this->kunci = [];
        return true;
    }

    public function read(string $id): string|false
    {
        $this->kunci($id);
        $st = $this->pdo->prepare('SELECT data FROM sesi_php WHERE id = :id AND kedaluwarsa > :t');
        $st->execute(['id' => self::kunciId($id), 't' => time()]);
        $data = $st->fetchColumn();
        $st->closeCursor();
        return $data === false ? '' : (string) $data;
    }

    public function write(string $id, string $data): bool
    {
        $st = $this->pdo->prepare('INSERT INTO sesi_php (id, data, kedaluwarsa) VALUES (:id, :d, :k)
            ON DUPLICATE KEY UPDATE data = :d2, kedaluwarsa = :k2');
        $k = time() + $this->umurDetik;
        return $st->execute(['id' => self::kunciId($id), 'd' => $data, 'k' => $k, 'd2' => $data, 'k2' => $k]);
    }

    public function destroy(string $id): bool
    {
        $this->pdo->prepare('DELETE FROM sesi_php WHERE id = :id')->execute(['id' => self::kunciId($id)]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $st = $this->pdo->prepare('DELETE FROM sesi_php WHERE kedaluwarsa < :t');
        $st->execute(['t' => time()]);
        return $st->rowCount();
    }

    public function validateId(string $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM sesi_php WHERE id = :id AND kedaluwarsa > :t');
        $st->execute(['id' => self::kunciId($id), 't' => time()]);
        $ada = $st->fetchColumn() !== false;
        $st->closeCursor();
        return $ada;
    }

    /** lazy_write: isi tidak berubah → cukup perpanjang masa berlaku. */
    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->pdo->prepare('UPDATE sesi_php SET kedaluwarsa = :k WHERE id = :id')
            ->execute(['k' => time() + $this->umurDetik, 'id' => self::kunciId($id)]);
    }

    private function kunci(string $id): void
    {
        $nama = 'dellearn_sesi_' . substr(self::kunciId($id), 0, 40);   // nama GET_LOCK maks. 64 karakter
        if (isset($this->kunci[$nama])) {
            return;
        }
        $st = $this->pdo->prepare('SELECT GET_LOCK(:n, 10)');
        $st->execute(['n' => $nama]);
        $dapat = (int) $st->fetchColumn();
        $st->closeCursor();
        if ($dapat !== 1) {
            throw new RuntimeException('Session sedang dipakai request lain terlalu lama.');
        }
        $this->kunci[$nama] = true;
    }

    private static function kunciId(string $id): string
    {
        return hash('sha256', $id);
    }
}
