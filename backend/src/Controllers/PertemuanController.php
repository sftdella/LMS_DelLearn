<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\PertemuanService;

/** /kelas/{id}/pertemuan dan /pertemuan/{id}. */
final class PertemuanController
{
    public function __construct(private readonly PertemuanService $pertemuan)
    {
    }

    public function daftar(Request $r): Response
    {
        return Response::ok(['pertemuan' => $this->pertemuan->daftar($r->get('user'), (int) $r->param('id')), 'hariIni' => date('Y-m-d')]);
    }

    public function detail(Request $r): Response
    {
        return Response::ok(['pertemuan' => $this->pertemuan->detail($r->get('user'), (int) $r->param('id'))]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['pertemuan' => $this->pertemuan->tambah($r->get('user'), (int) $r->param('id'), $r->json())], 201);
    }

    public function ubah(Request $r): Response
    {
        return Response::ok(['pertemuan' => $this->pertemuan->ubah($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function aturAkses(Request $r): Response
    {
        return Response::ok(['pertemuan' => $this->pertemuan->aturAkses($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->pertemuan->hapus($r->get('user'), (int) $r->param('id')));
    }
}
