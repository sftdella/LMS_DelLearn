<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\AksesService;

/**
 * Pemeriksaan hak akses (fondasi M2). Tidak mengembalikan data kelas/peserta — hanya keputusan akses,
 * agar frontend dapat menjaga halaman dan agar aturan akses dapat diuji sebelum CRUD dibuat.
 */
final class AksesController
{
    public function __construct(private readonly AksesService $akses)
    {
    }

    /** GET /akses/kelas/{id} */
    public function kelas(Request $request): Response
    {
        $id = (int) $request->param('id');
        $peran = $this->akses->pastikanKelas($request->get('user'), $id);
        return Response::ok(['kelasId' => $id, 'boleh' => true, 'peran' => $peran]);
    }

    /** GET /akses/peserta/{id} */
    public function peserta(Request $request): Response
    {
        $id = (int) $request->param('id');
        $hubungan = $this->akses->pastikanPeserta($request->get('user'), $id);
        return Response::ok(['pesertaId' => $id, 'boleh' => true, 'hubungan' => $hubungan]);
    }
}
