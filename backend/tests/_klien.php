<?php
/**
 * Alat bantu pengujian API (dipakai uji_api.php & uji_auth.php):
 * klien HTTP (curl) yang menyimpan cookie seperti browser, server PHP bawaan sementara, dan pencatat hasil.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Hanya untuk command line.');
}

final class KlienUji
{
    /** @var array<string, string> cookie yang disimpan (nama → nilai) */
    public array $cookie = [];
    /** @var array<string, true> semua ID session yang pernah diterima (untuk membersihkan file session uji) */
    public static array $semuaSesi = [];

    public function __construct(private readonly string $baseUrl)
    {
    }

    /**
     * @param array<string, string> $header
     * @return array{status: int, header: array<string, list<string>>, body: string, json: ?array}
     */
    public function kirim(string $method, string $path, mixed $body = null, array $header = [], ?string $bodyMentah = null): array
    {
        $isi = null;
        if ($body !== null || $bodyMentah !== null) {
            $isi = $bodyMentah ?? json_encode($body, JSON_UNESCAPED_UNICODE);
            $header += ['Content-Type' => 'application/json'];
        }
        return $this->eksekusi($method, $path, $header, $isi);
    }

    /**
     * Upload multipart/form-data (POST). $isian = isian teks; berkas dikirim dengan nama file & MIME yang ditentukan
     * pemanggil (agar dapat menguji nama/MIME palsu).
     */
    public function unggah(string $path, string $fileLokal, string $namaFile, string $mime, array $isian = [], array $header = []): array
    {
        return $this->eksekusi('POST', $path, $header, $isian + ['file' => new CURLFile($fileLokal, $mime, $namaFile)]);
    }

    /** @param string|array|null $isi body mentah, atau array isian multipart */
    private function eksekusi(string $method, string $path, array $header, string|array|null $isi): array
    {
        $ch = curl_init($this->baseUrl . $path);
        $h = [];
        foreach ($header as $k => $v) {
            $h[] = "{$k}: {$v}";
        }
        if ($isi !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $isi);
        }
        if ($this->cookie) {
            $h[] = 'Cookie: ' . implode('; ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($this->cookie), $this->cookie));
        }
        $headerRespons = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_PATH_AS_IS     => true,   // "/../" dikirim apa adanya (uji manipulasi path)
            CURLOPT_HEADERFUNCTION => function ($c, string $baris) use (&$headerRespons) {
                if (str_contains($baris, ':')) {
                    [$k, $v] = explode(':', $baris, 2);
                    $headerRespons[strtolower(trim($k))][] = trim($v);
                }
                return strlen($baris);
            },
        ]);
        $isiRespons = curl_exec($ch);
        if ($isiRespons === false) {
            throw new RuntimeException('Server tidak dapat dihubungi: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        foreach ($headerRespons['set-cookie'] ?? [] as $sc) {
            [$pasangan] = explode(';', $sc, 2);
            [$nama, $nilai] = array_map('trim', explode('=', $pasangan, 2) + [1 => '']);
            if ($nilai === '' || $nilai === 'deleted' || preg_match('/expires=[^;]*19[0-9]{2}|max-age=0/i', $sc)) {
                unset($this->cookie[$nama]);
            } else {
                $this->cookie[$nama] = $nilai;
                self::$semuaSesi[$nilai] = true;
            }
        }
        $json = json_decode((string) $isiRespons, true);
        return ['status' => $status, 'header' => $headerRespons, 'body' => (string) $isiRespons, 'json' => is_array($json) ? $json : null];
    }

    public function sesi(): ?string
    {
        return $this->cookie['DELLEARNSESSID'] ?? null;
    }

    /** Ambil token CSRF dari server. */
    public function csrf(): string
    {
        return (string) ($this->kirim('GET', '/auth/csrf')['json']['data']['csrfToken'] ?? '');
    }

    /** Login lengkap (ambil token, lalu POST). Hasil respons login. */
    public function login(string $email, string $password, array $tambahan = []): array
    {
        $token = $this->csrf();
        return $this->kirim('POST', '/auth/login', ['email' => $email, 'password' => $password] + $tambahan, ['X-CSRF-Token' => $token]);
    }
}

/** Server PHP bawaan sementara (php -S) untuk backend/public. Hasil [url, proses]. */
function mulaiServerUji(int $port, array $env = []): array
{
    $public = realpath(__DIR__ . '/../public');
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $public, $public . DIRECTORY_SEPARATOR . 'index.php'];
    $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $proses = proc_open($cmd, [0 => ['file', $nul, 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']], $pipa, null, array_merge(getenv(), $env), ['bypass_shell' => true]);
    if (!is_resource($proses)) {
        throw new RuntimeException('Server uji tidak dapat dijalankan.');
    }
    $url = "http://127.0.0.1:{$port}";
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $no, $err, 0.2);
        if ($s) {
            fclose($s);
            return [$url, $proses];
        }
        usleep(100_000);
    }
    proc_terminate($proses);
    throw new RuntimeException("Server uji di port {$port} tidak merespons.");
}

/** URL dari argumen --url=…, atau server PHP bawaan sementara. Hasil [url, proses|null]. */
function siapkanServer(array $argv, int $port): array
{
    foreach ($argv as $a) {
        if (str_starts_with($a, '--url=')) {
            return [rtrim(substr($a, 6), '/'), null];
        }
    }
    return mulaiServerUji($port);
}

$GLOBALS['uji_lulus'] = 0;
$GLOBALS['uji_gagal'] = 0;

function cek(string $nama, bool $ok, string $info = ''): void
{
    $ok ? $GLOBALS['uji_lulus']++ : $GLOBALS['uji_gagal']++;
    printf("  [%s] %s%s\n", $ok ? 'LULUS' : 'GAGAL', $nama, $info !== '' ? " — {$info}" : '');
}

/** Respons gagal berformat baku: { ok:false, pesan:string, errors:object } */
function formatGagal(array $r): bool
{
    $j = $r['json'];
    return is_array($j) && ($j['ok'] ?? null) === false && is_string($j['pesan'] ?? null) && $j['pesan'] !== ''
        && array_key_exists('errors', $j) && is_array($j['errors']) && str_starts_with($r['header']['content-type'][0] ?? '', 'application/json');
}

function formatSukses(array $r): bool
{
    $j = $r['json'];
    return is_array($j) && ($j['ok'] ?? null) === true && array_key_exists('data', $j)
        && str_starts_with($r['header']['content-type'][0] ?? '', 'application/json');
}

/** Hapus file session yang dibuat selama uji (hanya ID yang diterima klien uji). Hasil: jumlah file dihapus. */
function bersihkanSesiUji(): int
{
    // PHP menulis file session SETELAH respons terkirim; beri jeda agar request terakhir selesai menulis
    usleep(500_000);
    $n = 0;
    $folder = [dirname(__DIR__) . '/storage/sessions', (string) ini_get('session.save_path')];
    foreach (array_keys(KlienUji::$semuaSesi) as $idCookie) {
        $id = rawurldecode((string) $idCookie);   // cookie meng-encode "," menjadi %2C; nama file memakai karakter asli
        if (!preg_match('/^[A-Za-z0-9,-]+$/', $id)) {
            continue;
        }
        foreach ($folder as $d) {
            if ($d !== '' && is_file("{$d}/sess_{$id}") && @unlink("{$d}/sess_{$id}")) {
                $n++;
            }
        }
    }
    return $n;
}

function selesaiUji(): never
{
    printf("\nHASIL: %d lulus, %d gagal\n", $GLOBALS['uji_lulus'], $GLOBALS['uji_gagal']);
    exit($GLOBALS['uji_gagal'] === 0 ? 0 : 1);
}
