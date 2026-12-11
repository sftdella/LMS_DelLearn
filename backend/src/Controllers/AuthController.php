<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\AuthService;
use DelLearn\Services\CsrfService;

/** Endpoint /auth/*: validasi input → AuthService → respons JSON. */
final class AuthController
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    /** GET /auth/csrf — token CSRF untuk session ini (dipakai sebelum login). Tidak memerlukan database. */
    public static function csrf(Request $request): Response
    {
        return Response::ok(['csrfToken' => CsrfService::token()]);
    }

    /** POST /auth/login — body { "email": "...", "password": "..." }. Field email boleh berisi ID Pengguna (username). */
    public function login(Request $request): Response
    {
        $data = $request->json();
        $identitas = strtolower(trim((string) ($request->input('email') ?? '')));
        $password = $request->input('password') ?? '';

        $errors = [];
        if (!array_key_exists('email', $data) || !is_string($data['email'])) {
            $errors['email'] = 'Email / ID Pengguna wajib diisi.';
        } elseif ($identitas === '') {
            $errors['email'] = 'Email / ID Pengguna wajib diisi.';
        } elseif (mb_strlen($identitas) > 191) {
            $errors['email'] = 'Email / ID Pengguna terlalu panjang.';
        } elseif (str_contains($identitas, '@') ? !filter_var($identitas, FILTER_VALIDATE_EMAIL) : !preg_match('/^[a-z0-9._-]{3,50}$/', $identitas)) {
            $errors['email'] = 'Format email / ID Pengguna tidak valid.';
        }
        if (!array_key_exists('password', $data) || !is_string($data['password']) || $password === '') {
            $errors['password'] = 'Password wajib diisi.';
        } elseif (strlen($password) > 1024) {
            $errors['password'] = 'Password terlalu panjang.';
        }
        if ($errors) {
            throw HttpException::validasi($errors, 'Lengkapi Email / ID Pengguna dan Password dengan benar.');
        }

        $akun = $this->auth->login($identitas, $password, $request->ip());
        return Response::ok(['user' => AuthService::publik($akun), 'csrfToken' => CsrfService::token()]);
    }

    /**
     * POST /auth/ganti-password — wajib login + token CSRF. Body { "passwordLama", "passwordBaru", "konfirmasiPassword" }.
     * Satu-satunya rute (selain /auth/me & logout) yang terbuka bagi akun dengan password awal.
     */
    public function gantiPassword(Request $request): Response
    {
        $data = $request->json();
        $errors = [];
        foreach (['passwordLama' => 'Password lama', 'passwordBaru' => 'Password baru', 'konfirmasiPassword' => 'Konfirmasi password'] as $kolom => $label) {
            if (!array_key_exists($kolom, $data) || !is_string($data[$kolom]) || $data[$kolom] === '') {
                $errors[$kolom] = "{$label} wajib diisi.";
            } elseif (strlen($data[$kolom]) > 1024) {
                $errors[$kolom] = "{$label} terlalu panjang.";
            }
        }
        if ($errors) {
            throw HttpException::validasi($errors, 'Periksa kembali isian password.');
        }
        $akun = $this->auth->gantiPassword($request->get('user'), $data['passwordLama'], $data['passwordBaru'], $data['konfirmasiPassword'], $request->ip());
        return Response::ok(['user' => AuthService::publik($akun), 'csrfToken' => CsrfService::token(), 'pesan' => 'Password berhasil diganti.']);
    }

    /** POST /auth/logout — wajib login + token CSRF. */
    public function logout(Request $request): Response
    {
        $this->auth->logout();
        return Response::ok(['pesan' => 'Berhasil keluar.']);
    }

    /** GET /auth/me — identitas pengguna yang sedang login (401 bila belum). */
    public function me(Request $request): Response
    {
        return Response::ok(['user' => AuthService::publik($request->get('user')), 'csrfToken' => CsrfService::token()]);
    }
}
