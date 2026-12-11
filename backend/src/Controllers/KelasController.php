<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\KelasService;

/** /mapel dan /kelas. Pembatasan role dideklarasikan di routes.php; batas kelas per pengguna di KelasService/AksesService. */
final class KelasController
{
    public function __construct(private readonly KelasService $kelas)
    {
    }

    /** GET /mapel */
    public function mapel(Request $r): Response
    {
        return Response::ok(['mapel' => $this->kelas->mapel()]);
    }

    /** GET /kelas — Admin semua; Pengajar kelas yang diampu; Peserta kelas aktifnya */
    public function daftar(Request $r): Response
    {
        return Response::ok(['kelas' => $this->kelas->daftar($r->get('user'))]);
    }

    /** GET /kelas/{id} */
    public function detail(Request $r): Response
    {
        return Response::ok(['kelas' => $this->kelas->detail($r->get('user'), (int) $r->param('id'))]);
    }

    /** POST /kelas (Admin) */
    public function tambah(Request $r): Response
    {
        return Response::ok(['kelas' => $this->kelas->tambah($r->json())], 201);
    }

    /** PUT /kelas/{id} (Admin) — semua isian form dikirim ulang */
    public function ubah(Request $r): Response
    {
        return Response::ok(['kelas' => $this->kelas->ubah((int) $r->param('id'), $r->json())]);
    }

    /** DELETE /kelas/{id} (Admin) — hapus lunak */
    public function hapus(Request $r): Response
    {
        return Response::ok($this->kelas->hapus((int) $r->param('id')));
    }
}
