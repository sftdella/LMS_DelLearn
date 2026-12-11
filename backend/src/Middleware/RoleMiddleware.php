<?php

declare(strict_types=1);

namespace DelLearn\Middleware;

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Core\Response;

/**
 * Hanya role tertentu. Dipasang SETELAH AuthMiddleware. Role berasal dari database
 * (atribut 'user'), sehingga tidak dapat dinaikkan lewat isi request atau localStorage.
 */
final class RoleMiddleware
{
    /** @param list<string> $role */
    private function __construct(private readonly array $role)
    {
    }

    public static function hanya(string ...$role): self
    {
        return new self($role);
    }

    public function __invoke(Request $request, callable $lanjut): Response
    {
        $user = $request->get('user');
        if (!is_array($user)) {
            throw HttpException::unauthorized();
        }
        if (!in_array($user['role'], $this->role, true)) {
            throw HttpException::forbidden('Anda tidak memiliki akses ke fitur ini.');
        }
        return $lanjut($request);
    }
}
