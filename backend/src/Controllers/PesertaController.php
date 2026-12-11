<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\PesertaService;

/** /peserta dan /kelas/{id}/peserta. */
final class PesertaController
{
    public function __construct(private readonly PesertaService $peserta)
    {
    }

    public function daftar(Request $r): Response
    {
        return Response::ok(['peserta' => $this->peserta->daftar($r->get('user'), $r)]);
    }

    public function daftarKelas(Request $r): Response
    {
        return Response::ok(['peserta' => $this->peserta->daftarKelas($r->get('user'), (int) $r->param('id'))]);
    }

    public function detail(Request $r): Response
    {
        return Response::ok(['peserta' => $this->peserta->detail($r->get('user'), (int) $r->param('id'))]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['peserta' => $this->peserta->tambah($r->json())], 201);
    }

    /** PUT /peserta/{id} — termasuk pindah kelas (isian kelasId; null = belum ada kelas) */
    public function ubah(Request $r): Response
    {
        return Response::ok(['peserta' => $this->peserta->ubah((int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->peserta->hapus((int) $r->param('id')));
    }
}
