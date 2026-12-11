<?php

declare(strict_types=1);

namespace DelLearn\Middleware;

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\AuthService;

/**
 * Wajib login. Akun (dibaca ulang dari DB) dipasang ke request sebagai atribut 'user'.
 * Akun dengan password awal (users.wajib_ganti_password = 1) hanya boleh memakai rute di IZIN_SEBELUM_GANTI;
 * rute lain dijawab 403 dengan errors.wajibGantiPassword (frontend mengalihkan ke halaman ganti password).
 */
final class AuthMiddleware
{
    public const PESAN_WAJIB_GANTI = 'Anda wajib mengganti password awal sebelum memakai DelLearn.';

    /** Rute yang tetap terbuka selama password awal belum diganti. */
    private const IZIN_SEBELUM_GANTI = ['GET /auth/me', 'POST /auth/logout', 'POST /auth/ganti-password'];

    public function __construct(private readonly AuthService $auth)
    {
    }

    public function __invoke(Request $request, callable $lanjut): Response
    {
        $user = $this->auth->pengguna();
        if ($user === null) {
            throw HttpException::unauthorized();
        }
        if ((int) ($user['wajib_ganti_password'] ?? 0) === 1
            && !in_array($request->method() . ' ' . $request->path(), self::IZIN_SEBELUM_GANTI, true)) {
            throw new HttpException(403, self::PESAN_WAJIB_GANTI, ['wajibGantiPassword' => self::PESAN_WAJIB_GANTI]);
        }
        $request->set('user', $user);
        return $lanjut($request);
    }
}
