<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\ModulService;

/** /modul, /modul/{id}/progres. */
final class ModulController
{
    public function __construct(private readonly ModulService $modul)
    {
    }

    public function daftar(Request $r): Response
    {
        return Response::ok(['modul' => $this->modul->daftar($r->get('user'), $r)]);
    }

    public function detail(Request $r): Response
    {
        return Response::ok(['modul' => $this->modul->detail($r->get('user'), (int) $r->param('id'))]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['modul' => $this->modul->tambah($r->get('user'), $r->json())], 201);
    }

    public function ubah(Request $r): Response
    {
        return Response::ok(['modul' => $this->modul->ubah($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->modul->hapus($r->get('user'), (int) $r->param('id')));
    }

    /** PUT /modul/{id}/progres (Peserta) */
    public function catatProgres(Request $r): Response
    {
        return Response::ok($this->modul->catatProgres($r->get('user'), (int) $r->param('id'), $r->json()));
    }

    /** GET /modul/{id}/progres (Admin & pengampu) */
    public function pemantauan(Request $r): Response
    {
        return Response::ok($this->modul->pemantauan($r->get('user'), (int) $r->param('id')));
    }
}
