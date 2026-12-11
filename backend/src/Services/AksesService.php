<?php

declare(strict_types=1);

namespace DelLearn\Services;

use DelLearn\Core\HttpException;
use DelLearn\Repositories\AksesRepository;

/**
 * Aturan akses data berdasarkan role (dipakai semua endpoint data mulai Milestone 3):
 *   Admin    → semua kelas & peserta
 *   Pengajar → hanya kelas yang ia ampu, dan peserta yang aktif di kelas itu
 *   Peserta  → hanya kelas tempat ia terdaftar aktif, dan data dirinya sendiri
 *
 * Bagi Pengajar/Peserta, data yang tidak ada dan data milik orang lain SAMA-SAMA dijawab 403,
 * agar keberadaan data orang lain tidak dapat ditebak. Admin mendapat 404 untuk data yang tidak ada.
 */
final class AksesService
{
    public function __construct(private readonly AksesRepository $repo)
    {
    }

    /** @return string peran pengguna terhadap kelas: 'admin' | 'pengampu' | 'anggota' */
    public function pastikanKelas(array $user, int $kelasId): string
    {
        switch ($user['role']) {
            case 'admin':
                if (!$this->repo->kelasAda($kelasId)) {
                    throw HttpException::notFound('Kelas tidak ditemukan.');
                }
                return 'admin';
            case 'pengajar':
                if ($user['pengajar_id'] !== null && $this->repo->pengajarMengampu((int) $user['pengajar_id'], $kelasId)) {
                    return 'pengampu';
                }
                break;
            case 'peserta':
                if ($user['peserta_id'] !== null && $this->repo->pesertaTerdaftar((int) $user['peserta_id'], $kelasId)) {
                    return 'anggota';
                }
                break;
        }
        throw HttpException::forbidden('Anda tidak memiliki akses ke kelas ini.');
    }

    /**
     * Boleh MENGELOLA isi kelas (mis. pertemuan): Admin (kelas harus ada → 404) atau pengampu kelas.
     * Peserta & pengajar lain → 403.
     */
    public function pastikanKelolaKelas(array $user, int $kelasId): void
    {
        $peran = $user['role'] === 'peserta' ? null : $this->pastikanKelas($user, $kelasId);
        if (!in_array($peran, ['admin', 'pengampu'], true)) {
            throw HttpException::forbidden('Anda tidak memiliki akses untuk mengelola kelas ini.');
        }
    }

    /** @return string hubungan pengguna dengan peserta: 'admin' | 'pengajar' | 'diri_sendiri' */
    public function pastikanPeserta(array $user, int $pesertaId): string
    {
        switch ($user['role']) {
            case 'admin':
                if (!$this->repo->pesertaAda($pesertaId)) {
                    throw HttpException::notFound('Peserta tidak ditemukan.');
                }
                return 'admin';
            case 'pengajar':
                if ($user['pengajar_id'] !== null && $this->repo->pesertaDiKelasPengajar((int) $user['pengajar_id'], $pesertaId)) {
                    return 'pengajar';
                }
                break;
            case 'peserta':
                if ($user['peserta_id'] !== null && (int) $user['peserta_id'] === $pesertaId) {
                    return 'diri_sendiri';
                }
                break;
        }
        throw HttpException::forbidden('Anda tidak memiliki akses ke data peserta ini.');
    }
}
