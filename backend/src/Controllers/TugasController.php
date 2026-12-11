<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\TugasService;

/** /tugas, /tugas/{id}/berkas, /tugas/{id}/kumpul, /tugas/{id}/pengumpulan, /pengumpulan/{id}/nilai (Milestone 6). */
final class TugasController
{
    public function __construct(private readonly TugasService $tugas)
    {
    }

    public function daftar(Request $r): Response
    {
        return Response::ok(['tugas' => $this->tugas->daftar($r->get('user'), $r)]);
    }

    public function detail(Request $r): Response
    {
        return Response::ok(['tugas' => $this->tugas->detail($r->get('user'), (int) $r->param('id'))]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['tugas' => $this->tugas->tambah($r->get('user'), $r->json())], 201);
    }

    public function ubah(Request $r): Response
    {
        return Response::ok(['tugas' => $this->tugas->ubah($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->tugas->hapus($r->get('user'), (int) $r->param('id')));
    }

    /** POST /tugas/{id}/berkas (Peserta, multipart "file") → 201 { berkas } */
    public function unggahJawaban(Request $r): Response
    {
        return Response::ok(['berkas' => $this->tugas->unggahJawaban($r->get('user'), (int) $r->param('id'), $r)], 201);
    }

    /** POST /tugas/{id}/kumpul (Peserta) → 201 pengumpulan baru · 200 kirim ulang */
    public function kumpul(Request $r): Response
    {
        $hasil = $this->tugas->kumpul($r->get('user'), (int) $r->param('id'), $r->json());
        return Response::ok($hasil, $hasil['baru'] ? 201 : 200);
    }

    /** GET /tugas/{id}/pengumpulan (Admin & pengampu) */
    public function pengumpulan(Request $r): Response
    {
        return Response::ok($this->tugas->daftarPengumpulan($r->get('user'), (int) $r->param('id')));
    }

    /** PUT /pengumpulan/{id}/nilai (Admin & pengampu) */
    public function nilai(Request $r): Response
    {
        return Response::ok($this->tugas->nilai($r->get('user'), (int) $r->param('id'), $r->json()));
    }
}
