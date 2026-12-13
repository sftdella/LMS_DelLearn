<?php

declare(strict_types=1);

namespace DelLearn\Core;

/**
 * Request HTTP: method, path (relatif terhadap folder public/), parameter route, dan body JSON.
 */
final class Request
{
    /** Batas ukuran body JSON (byte). */
    public const BATAS_BODY = 1_048_576;
    /** Batas ukuran request upload (multipart/form-data): file maks. 10 MB + ruang untuk isian form. */
    public const BATAS_UPLOAD = 12_582_912;

    /** @var array<string, array> berkas unggahan ($_FILES) untuk request multipart */
    private array $files = [];
    /** @var array<string, mixed> isian form ($_POST) untuk request multipart */
    private array $form = [];

    /** @var array<string, string> */
    private array $params = [];
    /** @var array<string, mixed>|null */
    private ?array $json = null;
    /** Data yang dipasang middleware, mis. 'user' */
    private array $atribut = [];

    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query,
        private readonly array $headers,
        private readonly string $bodyMentah
    ) {
    }

    public static function dariGlobal(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        // Folder tempat index.php berada (mis. /dellearn/backend/public) dibuang dari path
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        if ($base !== '' && str_starts_with($uri, $base . '/')) {
            $uri = substr($uri, strlen($base));
        } elseif ($base !== '' && $uri === $base) {
            $uri = '/';
        }
        if (str_starts_with($uri, '/index.php')) {
            $uri = substr($uri, strlen('/index.php')) ?: '/';
        }
        $path = '/' . trim(rawurldecode($uri), '/');

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $panjang = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $multipart = str_starts_with(strtolower($headers['content-type'] ?? ''), 'multipart/form-data');
        if ($panjang > ($multipart ? self::BATAS_UPLOAD : self::BATAS_BODY)) {
            throw new HttpException(413, $multipart ? 'Ukuran file terlalu besar (maksimal 10 MB).' : 'Data yang dikirim terlalu besar.');
        }
        if ($multipart) {
            // Isi multipart sudah diurai PHP ke $_FILES/$_POST (php://input kosong untuk multipart)
            $req = new self($method, $path, $_GET, $headers, '');
            $req->files = $_FILES;
            $req->form = $_POST;
            return $req;
        }
        $body = (string) file_get_contents('php://input', false, null, 0, self::BATAS_BODY + 1);
        if (strlen($body) > self::BATAS_BODY) {
            throw new HttpException(413, 'Data yang dikirim terlalu besar.');
        }
        return new self($method, $path, $_GET, $headers, $body);
    }

    /**
     * Satu berkas unggahan (isian form bernama $nama), atau null bila tidak dikirim.
     *
     * @return array{nama: string, tmp: string, ukuran: int, galat: int}|null
     */
    public function berkas(string $nama): ?array
    {
        $f = $this->files[$nama] ?? null;
        if (!is_array($f) || is_array($f['name'] ?? null)) {   // satu file saja, bukan array file[]
            return null;
        }
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return ['nama' => (string) ($f['name'] ?? ''), 'tmp' => (string) ($f['tmp_name'] ?? ''), 'ukuran' => (int) ($f['size'] ?? 0), 'galat' => (int) ($f['error'] ?? 0)];
    }

    /** Isian teks form multipart. */
    public function form(string $nama): ?string
    {
        $v = $this->form[$nama] ?? null;
        return is_string($v) ? $v : null;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $nama): ?string
    {
        return $this->headers[strtolower($nama)] ?? null;
    }

    public function query(string $nama, ?string $bawaan = null): ?string
    {
        $v = $this->query[$nama] ?? $bawaan;
        return is_string($v) ? $v : $bawaan;
    }

    public function denganParams(array $params): self
    {
        $salinan = clone $this;
        $salinan->params = $params;
        return $salinan;
    }

    public function param(string $nama): ?string
    {
        return $this->params[$nama] ?? null;
    }

    public function set(string $kunci, mixed $nilai): void
    {
        $this->atribut[$kunci] = $nilai;
    }

    public function get(string $kunci): mixed
    {
        return $this->atribut[$kunci] ?? null;
    }

    /**
     * Body JSON sebagai array. Body kosong = []. Selain JSON objek → 400/415.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        if (trim($this->bodyMentah) === '') {
            return $this->json = [];
        }
        $tipe = strtolower((string) $this->header('content-type'));
        if (!str_starts_with($tipe, 'application/json')) {
            throw new HttpException(415, 'Data harus dikirim dalam format JSON (Content-Type: application/json).');
        }
        try {
            $data = json_decode($this->bodyMentah, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpException::badRequest('Format JSON tidak valid.');
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw HttpException::badRequest('Data JSON harus berupa objek.');
        }
        return $this->json = $data;
    }

    /** Nilai teks dari body JSON (null bila tidak ada / bukan teks). */
    public function input(string $nama): ?string
    {
        $v = $this->json()[$nama] ?? null;
        return is_string($v) ? $v : null;
    }

    /**
     * Alamat IP pengirim dari koneksi langsung (REMOTE_ADDR). Header X-Forwarded-For SENGAJA diabaikan:
     * dapat dipalsukan klien, sehingga pembatas login per IP mudah dilewati.
     *
     * Pengecualian: TRUST_PROXY=1 (deployment Vercel). Container hanya dapat dicapai lewat proxy Vercel, yang
     * MENIMPA header X-Real-IP / X-Forwarded-For dengan IP klien asli — tanpa ini semua pengguna terlihat
     * ber-IP sama (IP proxy) dan pembatas login per IP akan mengunci semua orang.
     */
    public function ip(): string
    {
        return self::ipKlien();
    }

    public function isHttps(): bool
    {
        return self::koneksiHttps();
    }

    public static function ipKlien(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (self::percayaProxy()) {
            $dariProxy = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]));
            if (filter_var($dariProxy, FILTER_VALIDATE_IP)) {
                $ip = $dariProxy;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? strtolower($ip) : 'tidak-diketahui';
    }

    /** HTTPS langsung, atau (TRUST_PROXY=1) HTTPS yang diakhiri proxy Vercel lalu diteruskan ke container lewat HTTP. */
    public static function koneksiHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || (self::percayaProxy() && strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https');
    }

    private static function percayaProxy(): bool
    {
        return (dellearn_config()['TRUST_PROXY'] ?? '0') === '1';
    }
}
