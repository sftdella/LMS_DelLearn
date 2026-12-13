<?php

declare(strict_types=1);

namespace DelLearn\Core;

use RuntimeException;

/**
 * Klien Vercel Blob PRIVAT (STORAGE_DRIVER=blob) tanpa SDK — hanya stream PHP + openssl.
 *
 * Keamanan:
 *  - Store Blob dibuat dengan akses Private: setiap baca wajib token. URL Blob TIDAK pernah dikirim ke browser;
 *    isi berkas selalu dialirkan lewat GET /berkas/{id} yang lebih dulu memeriksa login & hak akses (BerkasService).
 *  - Token BLOB_READ_WRITE_TOKEN hanya dibaca dari environment server, tidak pernah dicatat ke log/respons.
 *  - Pathname = BLOB_PREFIX/<path_simpan> (nama acak dari server), tanpa akhiran acak & tanpa timpa —
 *    sehingga metadata di MySQL (berkas.path_simpan) tetap sama formatnya dengan penyimpanan lokal.
 *
 * Endpoint mengikuti kode resmi @vercel/blob (put.ts, get.ts, del.ts, api.ts); Vercel belum mendokumentasikan
 * REST API-nya untuk bahasa lain, jadi perilaku diuji pada deployment preview sebelum production.
 */
final class PenyimpananBlob
{
    private readonly string $storeId;

    /**
     * @param string $api      Alamat API Blob (bawaan resmi; dapat diganti seperti VERCEL_BLOB_API_URL di SDK)
     * @param string $urlBaca  Alamat baca privat; {store} diganti ID store
     */
    public function __construct(
        private readonly string $token,
        private readonly string $prefix,
        private readonly string $versiApi = '13',
        private readonly string $api = 'https://vercel.com/api/blob',
        private readonly string $urlBaca = 'https://{store}.private.blob.vercel-storage.com'
    ) {
        // Format token: vercel_blob_rw_<storeId>_<rahasia> (parseStoreIdFromReadWriteToken di SDK)
        $bagian = explode('_', $token);
        $this->storeId = (string) ($bagian[3] ?? '');
        if (!str_starts_with($token, 'vercel_blob_rw_') || $this->storeId === '' || !preg_match('/^[A-Za-z0-9]+$/', $this->storeId)) {
            throw new RuntimeException('BLOB_READ_WRITE_TOKEN tidak valid.');
        }
    }

    public static function dariKonfigurasi(): self
    {
        $c = dellearn_config();
        if ($c['BLOB_READ_WRITE_TOKEN'] === '') {
            throw new RuntimeException('STORAGE_DRIVER=blob mewajibkan BLOB_READ_WRITE_TOKEN.');
        }
        $api = getenv('VERCEL_BLOB_API_URL');
        $baca = getenv('DELLEARN_BLOB_BACA_URL');   // hanya untuk uji lokal dengan server tiruan
        return new self($c['BLOB_READ_WRITE_TOKEN'], trim($c['BLOB_PREFIX'], '/'), $c['BLOB_API_VERSION'] ?: '13',
            is_string($api) && $api !== '' ? rtrim($api, '/') : 'https://vercel.com/api/blob',
            is_string($baca) && $baca !== '' ? rtrim($baca, '/') : 'https://{store}.private.blob.vercel-storage.com');
    }

    /** Unggah isi file lokal (mis. file sementara upload) ke pathname privat. */
    public function simpan(string $relatif, string $fileLokal, string $mime): void
    {
        $isi = file_get_contents($fileLokal);
        if ($isi === false) {
            throw new RuntimeException('Berkas sementara tidak dapat dibaca.');
        }
        [$status, $body] = $this->minta('PUT', $this->api . '/?' . http_build_query(['pathname' => $this->pathname($relatif)]), [
            'x-vercel-blob-access: private',
            'x-content-type: ' . $mime,
            'x-add-random-suffix: 0',
            'x-allow-overwrite: 0',
            'content-type: application/octet-stream',
        ], $isi);
        if ($status !== 200) {
            throw new RuntimeException('Unggah ke Vercel Blob gagal (HTTP ' . $status . ' ' . self::kodeGalat($body) . ').');
        }
    }

    /**
     * Buka isi berkas untuk dialirkan ke browser. Mengembalikan [stream, ukuran] atau null bila tidak ada.
     * Header respons sudah diterima saat fungsi ini kembali, sehingga 404/galat dapat dijawab JSON yang benar.
     *
     * @return array{0: resource, 1: int|null}|null
     */
    public function buka(string $relatif): ?array
    {
        $url = $this->urlBlob($relatif);
        $konteks = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "Authorization: Bearer {$this->token}\r\n",
            'ignore_errors' => true,   // 4xx/5xx tetap dibaca statusnya, bukan warning
            'timeout'       => 30,
        ]]);
        $h = @fopen($url, 'rb', false, $konteks);
        if ($h === false) {
            throw new RuntimeException('Vercel Blob tidak dapat dihubungi.');
        }
        $meta = stream_get_meta_data($h);
        [$status, $ukuran] = self::statusDanUkuran($meta['wrapper_data'] ?? []);
        if ($status === 404) {
            fclose($h);
            return null;
        }
        if ($status !== 200) {
            fclose($h);
            throw new RuntimeException('Membaca Vercel Blob gagal (HTTP ' . $status . ').');
        }
        return [$h, $ukuran];
    }

    /** Hapus pathname (dipakai bila metadata gagal disimpan setelah unggah). Galat diabaikan pemanggil. */
    public function hapus(string $relatif): void
    {
        [$status] = $this->minta('POST', $this->api . '/delete',['content-type: application/json'],
            (string) json_encode(['urls' => [$this->urlBlob($relatif)]]));
        if ($status !== 200) {
            throw new RuntimeException('Hapus di Vercel Blob gagal (HTTP ' . $status . ').');
        }
    }

    /** Ada atau tidak (dipakai skrip migrasi agar unggahan dapat diulang dengan aman). */
    public function ada(string $relatif): bool
    {
        [$status] = $this->minta('GET', $this->api . '?' . http_build_query(['url' => $this->urlBlob($relatif)]), []);
        return $status === 200;
    }

    private function pathname(string $relatif): string
    {
        $relatif = trim(str_replace('\\', '/', $relatif), '/');
        if ($relatif === '' || str_contains($relatif, '..') || str_contains($relatif, '//') || !preg_match('#^[A-Za-z0-9._/-]+$#', $relatif)) {
            throw new RuntimeException('Path berkas tidak valid.');
        }
        return ($this->prefix !== '' ? $this->prefix . '/' : '') . $relatif;
    }

    private function urlBlob(string $relatif): string
    {
        return str_replace('{store}', $this->storeId, $this->urlBaca) . '/'
            . implode('/', array_map('rawurlencode', explode('/', $this->pathname($relatif))));
    }

    /** @return array{0: int, 1: string} */
    private function minta(string $metode, string $url, array $header, ?string $isi = null): array
    {
        $header = array_merge([
            'authorization: Bearer ' . $this->token,
            'x-api-version: ' . $this->versiApi,
            'x-vercel-blob-store-id: ' . $this->storeId,
        ], $header);
        $opsi = ['method' => $metode, 'header' => implode("\r\n", $header) . "\r\n", 'ignore_errors' => true, 'timeout' => 60];
        if ($isi !== null) {
            $opsi['content'] = $isi;
        }
        $h = @fopen($url, 'rb', false, stream_context_create(['http' => $opsi]));
        if ($h === false) {
            throw new RuntimeException('Vercel Blob tidak dapat dihubungi.');
        }
        [$status] = self::statusDanUkuran(stream_get_meta_data($h)['wrapper_data'] ?? []);
        $body = (string) stream_get_contents($h);
        fclose($h);
        return [$status, $body];
    }

    /** Status HTTP terakhir (setelah redirect) dan Content-Length dari daftar header stream. */
    private static function statusDanUkuran(array $headers): array
    {
        $status = 0;
        $ukuran = null;
        foreach ($headers as $baris) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $baris, $m)) {
                $status = (int) $m[1];
                $ukuran = null;
            } elseif (preg_match('/^content-length:\s*(\d+)/i', (string) $baris, $m)) {
                $ukuran = (int) $m[1];
            }
        }
        return [$status, $ukuran];
    }

    /** Kode galat dari JSON {"error":{"code":...}} — tanpa isi lain (tidak membocorkan token/URL). */
    private static function kodeGalat(string $body): string
    {
        $j = json_decode($body, true);
        return is_array($j) && isset($j['error']['code']) && is_string($j['error']['code'])
            ? preg_replace('/[^a-z_]/', '', $j['error']['code']) : '';
    }
}
