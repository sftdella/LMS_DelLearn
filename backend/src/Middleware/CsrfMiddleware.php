<?php

declare(strict_types=1);

namespace DelLearn\Middleware;

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\CsrfService;

/**
 * Untuk method yang mengubah data (POST/PUT/PATCH/DELETE): header X-CSRF-Token wajib sama
 * dengan token di session. Token diperoleh dari GET /auth/csrf (atau respons login / me).
 */
final class CsrfMiddleware
{
    private const METHOD_DILINDUNGI = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __invoke(Request $request, callable $lanjut): Response
    {
        if (in_array($request->method(), self::METHOD_DILINDUNGI, true) && !CsrfService::valid($request->header('x-csrf-token'))) {
            throw HttpException::forbidden('Token keamanan (CSRF) tidak valid atau sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
        }
        return $lanjut($request);
    }
}
