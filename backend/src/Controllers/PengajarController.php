<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\PengajarService;

/** /pengajar — kelola data pengajar (Admin); pengajar boleh melihat datanya sendiri. */
final class PengajarController
{
    public function __construct(private readonly PengajarService $pengajar)
    {
    }

    public function daftar(Request $r): Response
    {
        return Response::ok(['pengajar' => $this->pengajar->daftar()]);
    }

    public function detail(Request $r): Response
    {
        return Response::ok(['pengajar' => $this->pengajar->detail($r->get('user'), (int) $r->param('id'))]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['pengajar' => $this->pengajar->tambah($r->json())], 201);
    }

    public function ubah(Request $r): Response
    {
        return Response::ok(['pengajar' => $this->pengajar->ubah((int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->pengajar->hapus((int) $r->param('id')));
    }
}
