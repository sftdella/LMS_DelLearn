<?php

declare(strict_types=1);

namespace DelLearn\Core;

use Closure;
use DelLearn\Middleware\RoleMiddleware;
use InvalidArgumentException;

/**
 * Router dengan perlindungan BAWAAN. Setiap rute WAJIB menyatakan tingkat aksesnya:
 *
 *   $r->publik('GET', '/health', $handler);                 // terbuka — harus dipilih secara sadar
 *   $r->login('GET', '/auth/me', $handler);                 // wajib login
 *   $r->role(['admin'], 'GET', '/sistem/status', $handler); // wajib login + role tertentu (dicek di server)
 *
 * Aturan otomatis (tidak dapat dimatikan per rute):
 *   - POST/PUT/PATCH/DELETE selalu melewati pemeriksaan CSRF, termasuk rute publik (mis. login).
 *   - Urutan: CSRF → login → role → middleware tambahan → handler.
 *   - GET dianggap hanya-baca: handler GET tidak boleh mengubah data (aturan penulisan kode; tidak ada CSRF di GET).
 * Path cocok tetapi method lain → 405 (header Allow). Tidak ada yang cocok → 404.
 */
final class Router
{
    public const AKSES_PUBLIK = 'publik';
    public const AKSES_LOGIN = 'login';
    public const AKSES_ROLE = 'role';

    private const METHOD = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const ROLE_SAH = ['admin', 'pengajar', 'peserta'];

    /** @var list<array{method: string, pola: string, regex: string, akses: string, role: list<string>, csrf: bool, rantai: Closure}> */
    private array $rute = [];

    /**
     * @param Closure(Request, callable): Response $wajibLogin middleware autentikasi
     * @param Closure(Request, callable): Response $csrf       middleware CSRF
     */
    public function __construct(private readonly Closure $wajibLogin, private readonly Closure $csrf)
    {
    }

    /** Rute terbuka tanpa login. */
    public function publik(string $method, string $pola, callable $handler, array $middleware = []): void
    {
        $this->daftar($method, $pola, $handler, self::AKSES_PUBLIK, [], $middleware);
    }

    /** Rute untuk semua pengguna yang sudah login. */
    public function login(string $method, string $pola, callable $handler, array $middleware = []): void
    {
        $this->daftar($method, $pola, $handler, self::AKSES_LOGIN, [], $middleware);
    }

    /** @param list<string> $role Rute hanya untuk role tertentu. */
    public function role(array $role, string $method, string $pola, callable $handler, array $middleware = []): void
    {
        if ($role === [] || array_diff($role, self::ROLE_SAH)) {
            throw new InvalidArgumentException("Role rute {$pola} tidak valid.");
        }
        $this->daftar($method, $pola, $handler, self::AKSES_ROLE, array_values($role), $middleware);
    }

    /** Metadata semua rute (untuk pengujian/pemeriksaan: tidak ada rute yang diam-diam publik). */
    public function daftarRute(): array
    {
        return array_map(fn ($r) => ['method' => $r['method'], 'pola' => $r['pola'], 'akses' => $r['akses'], 'role' => $r['role'], 'csrf' => $r['csrf']], $this->rute);
    }

    private function daftar(string $method, string $pola, callable $handler, string $akses, array $role, array $tambahan): void
    {
        $method = strtoupper($method);
        if (!in_array($method, self::METHOD, true)) {
            throw new InvalidArgumentException("Method {$method} tidak didukung.");
        }
        if (!str_starts_with($pola, '/')) {
            throw new InvalidArgumentException("Pola rute harus diawali '/': {$pola}");
        }
        foreach ($this->rute as $r) {
            if ($r['method'] === $method && $r['pola'] === $pola) {
                throw new InvalidArgumentException("Rute {$method} {$pola} didaftarkan dua kali.");
            }
        }
        $csrf = $method !== 'GET';
        $middleware = [];
        if ($csrf) {
            $middleware[] = $this->csrf;
        }
        if ($akses !== self::AKSES_PUBLIK) {
            $middleware[] = $this->wajibLogin;
        }
        if ($akses === self::AKSES_ROLE) {
            $middleware[] = RoleMiddleware::hanya(...$role);
        }
        array_push($middleware, ...$tambahan);

        // Rantai middleware: setiap middleware memanggil $lanjut($req) untuk meneruskan
        $rantai = array_reduce(
            array_reverse($middleware),
            fn (callable $berikut, callable $mw) => fn (Request $q) => $mw($q, $berikut),
            Closure::fromCallable($handler)
        );
        $regex = '#^' . preg_replace('#\\\\\{([a-z_]+)\\\\\}#', '(?P<$1>[0-9]+)', preg_quote($pola, '#')) . '$#';
        $this->rute[] = ['method' => $method, 'pola' => $pola, 'regex' => $regex, 'akses' => $akses, 'role' => $role, 'csrf' => $csrf, 'rantai' => $rantai];
    }

    public function jalankan(Request $request): Response
    {
        $methodLain = [];
        foreach ($this->rute as $r) {
            if (!preg_match($r['regex'], $request->path(), $m)) {
                continue;
            }
            if ($r['method'] !== $request->method()) {
                $methodLain[] = $r['method'];
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return ($r['rantai'])($request->denganParams($params));
        }
        if ($methodLain) {
            $izin = implode(', ', array_unique($methodLain));
            throw new HttpException(405, "Method {$request->method()} tidak diizinkan untuk alamat ini.", [], ['Allow' => $izin]);
        }
        throw HttpException::notFound('Endpoint tidak ditemukan.');
    }
}
