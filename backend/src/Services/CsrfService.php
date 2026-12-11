<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\Session;

/**
 * Token CSRF per session: 256 bit acak (random_bytes), dibandingkan dengan hash_equals().
 * Frontend mengirim token di header X-CSRF-Token pada setiap POST/PUT/PATCH/DELETE.
 */
final class CsrfService
{
    private const KUNCI = '_csrf';

    /** Token session saat ini (dibuat bila belum ada). */
    public static function token(): string
    {
        $t = Session::get(self::KUNCI);
        return is_string($t) && strlen($t) === 64 ? $t : self::buatBaru();
    }

    public static function buatBaru(): string
    {
        $t = bin2hex(random_bytes(32));
        Session::set(self::KUNCI, $t);
        return $t;
    }

    public static function valid(?string $kiriman): bool
    {
        $t = Session::get(self::KUNCI);
        return is_string($t) && $t !== '' && is_string($kiriman) && $kiriman !== '' && hash_equals($t, $kiriman);
    }
}
