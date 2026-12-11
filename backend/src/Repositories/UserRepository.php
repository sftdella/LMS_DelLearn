<?php

declare(strict_types=1);

namespace DelLearn\Repositories;

use PDO;

/**
 * Akses tabel users (+ profil pengajar/peserta yang terhubung lewat user_id).
 * Semua query memakai prepared statement.
 */
final class UserRepository
{
    private const KOLOM = 'u.id, u.username, u.email, u.password_hash, u.role, u.nama, u.status, u.wajib_ganti_password, u.login_terakhir,
        pg.id AS pengajar_id, pg.status AS pengajar_status, ps.id AS peserta_id, ps.status AS peserta_status';

    private const JOIN = 'FROM users u
        LEFT JOIN pengajar pg ON pg.user_id = u.id AND pg.deleted_at IS NULL
        LEFT JOIN peserta  ps ON ps.user_id = u.id AND ps.deleted_at IS NULL';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Akun (belum dihapus) berdasarkan email, atau username bila identitas tanpa "@". */
    public function cariUntukLogin(string $identitas): ?array
    {
        $kolom = str_contains($identitas, '@') ? 'u.email' : 'u.username';
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . ' ' . self::JOIN . " WHERE u.deleted_at IS NULL AND {$kolom} = :identitas LIMIT 1");
        $st->execute(['identitas' => $identitas]);
        return $st->fetch() ?: null;
    }

    /** Akun berdasarkan ID — dipakai setiap request untuk memastikan akun masih ada & aktif. */
    public function cariById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT ' . self::KOLOM . ' ' . self::JOIN . ' WHERE u.deleted_at IS NULL AND u.id = :id LIMIT 1');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    public function catatLogin(int $id): void
    {
        $st = $this->pdo->prepare('UPDATE users SET login_terakhir = NOW() WHERE id = :id');
        $st->execute(['id' => $id]);
    }

    /** Ganti hash bila algoritma/biaya password_hash() bawaan PHP berubah. */
    public function perbaruiHash(int $id, string $hash): void
    {
        $st = $this->pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $st->execute(['hash' => $hash, 'id' => $id]);
    }

    /**
     * Ganti password sendiri: hash baru + penanda wajib ganti dihapus. Hanya berhasil bila hash lama masih
     * sama dengan yang diperiksa (dua permintaan bersamaan tidak saling menimpa). Hasil: true bila 1 baris berubah.
     */
    public function gantiPassword(int $id, string $hashLama, string $hashBaru): bool
    {
        $st = $this->pdo->prepare('UPDATE users SET password_hash = :baru, wajib_ganti_password = 0
            WHERE id = :id AND password_hash = :lama AND deleted_at IS NULL');
        $st->execute(['baru' => $hashBaru, 'id' => $id, 'lama' => $hashLama]);
        return $st->rowCount() === 1;
    }
}
