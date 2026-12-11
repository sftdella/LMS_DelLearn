<?php

declare(strict_types=1);

namespace DelLearn\Core;

use RuntimeException;

/**
 * Kesalahan yang BOLEH ditampilkan ke pengguna (pesan aman + kode HTTP).
 * Kesalahan lain (PDOException, Error, dll.) selalu dijawab 500 dengan pesan umum.
 */
final class HttpException extends RuntimeException
{
    /** @param array<string, string> $errors pesan per field */
    public function __construct(
        private readonly int $status,
        string $pesan,
        private readonly array $errors = [],
        private readonly array $headers = []
    ) {
        parent::__construct($pesan, $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public static function badRequest(string $pesan, array $errors = []): self
    {
        return new self(400, $pesan, $errors);
    }

    public static function unauthorized(string $pesan = 'Silakan login terlebih dahulu.'): self
    {
        return new self(401, $pesan);
    }

    public static function forbidden(string $pesan = 'Anda tidak memiliki akses.'): self
    {
        return new self(403, $pesan);
    }

    public static function notFound(string $pesan = 'Data tidak ditemukan.'): self
    {
        return new self(404, $pesan);
    }

    /** 409: permintaan sah tetapi bertentangan dengan keadaan data saat ini (mis. sudah dikerjakan, waktu habis). */
    public static function konflik(string $pesan): self
    {
        return new self(409, $pesan);
    }

    public static function validasi(array $errors, string $pesan = 'Periksa kembali isian Anda.'): self
    {
        return new self(422, $pesan, $errors);
    }
}
