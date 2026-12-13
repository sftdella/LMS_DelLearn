<?php

declare(strict_types=1);

namespace DelLearn\Core;

/**
 * Respons API. JSON dengan format tetap:
 *   sukses: { "ok": true,  "data": ... }
 *   gagal : { "ok": false, "pesan": "...", "errors": { ... } }
 * atau isi berkas (Response::berkas) untuk unduhan berizin.
 */
final class Response
{
    /** @var array{path: string, mime: string, nama: string, unduh: bool, aliran?: resource, ukuran?: int|null}|null */
    private ?array $berkas = null;

    /** @param array<string, string> $headers */
    private function __construct(
        private readonly int $status,
        private readonly array $body,
        private readonly array $headers = []
    ) {
    }

    public static function ok(mixed $data = null, int $status = 200): self
    {
        return new self($status, ['ok' => true, 'data' => $data ?? new \stdClass()]);
    }

    /** @param array<string, string> $errors */
    public static function gagal(int $status, string $pesan, array $errors = [], array $headers = []): self
    {
        return new self($status, ['ok' => false, 'pesan' => $pesan, 'errors' => $errors ?: new \stdClass()], $headers);
    }

    /** Isi berkas dari disk. $mime harus berasal dari pemeriksaan server (bukan dari pengunggah). */
    public static function berkas(string $path, string $mime, string $nama, bool $unduh): self
    {
        $r = new self(200, []);
        $r->berkas = ['path' => $path, 'mime' => $mime, 'nama' => $nama, 'unduh' => $unduh];
        return $r;
    }

    /**
     * Isi berkas dari stream (Vercel Blob privat) — dialirkan potong demi potong, tidak dimuat utuh ke memori.
     * @param resource $aliran
     */
    public static function berkasAliran($aliran, ?int $ukuran, string $mime, string $nama, bool $unduh): self
    {
        $r = new self(200, []);
        $r->berkas = ['path' => '', 'mime' => $mime, 'nama' => $nama, 'unduh' => $unduh, 'aliran' => $aliran, 'ukuran' => $ukuran];
        return $r;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->body;
    }

    public function kirim(): void
    {
        if ($this->berkas !== null) {
            $this->kirimBerkas();
            return;
        }
        if (!headers_sent()) {
            http_response_code($this->status);
            header_remove('X-Powered-By');   // versi PHP tidak dibocorkan (expose_php tidak dapat diubah saat runtime)
            header('Content-Type: application/json; charset=utf-8');
            // API tidak boleh di-cache, dibingkai, atau ditafsirkan sebagai jenis lain
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
            header('Referrer-Policy: no-referrer');
            foreach ($this->headers as $nama => $nilai) {
                header("{$nama}: {$nilai}");
            }
        }
        echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function kirimBerkas(): void
    {
        $b = $this->berkas;
        $aliran = $b['aliran'] ?? null;
        $ukuran = $aliran !== null ? ($b['ukuran'] ?? null) : (int) filesize($b['path']);
        // Nama file aman untuk header: versi ASCII + versi UTF-8 (RFC 5987)
        $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $b['nama']) ?: 'berkas';
        $jenis = $b['unduh'] ? 'attachment' : 'inline';
        header_remove('X-Powered-By');
        http_response_code(200);
        header('Content-Type: ' . $b['mime']);
        if ($ukuran !== null) {
            header('Content-Length: ' . $ukuran);
        }
        header("Content-Disposition: {$jenis}; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($b['nama']));
        header('X-Content-Type-Options: nosniff');           // tidak pernah ditafsirkan sebagai HTML/skrip
        header('X-Frame-Options: SAMEORIGIN');               // boleh ditampilkan di halaman DelLearn sendiri
        header('Cache-Control: private, no-store');
        header('Referrer-Policy: no-referrer');
        // PDF memakai penampil bawaan browser; gambar tidak butuh apa pun selain dirinya
        header($b['mime'] === 'application/pdf' ? "Content-Security-Policy: frame-ancestors 'self'"
            : "Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
        if ($aliran !== null) {
            fpassthru($aliran);
            fclose($aliran);
            return;
        }
        readfile($b['path']);
    }
}
