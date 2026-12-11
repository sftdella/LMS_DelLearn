<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\BerkasService;

/** POST /berkas (upload multipart) dan GET /berkas/{id} (unduh berizin). */
final class BerkasController
{
    public function __construct(private readonly BerkasService $berkas)
    {
    }

    public function unggah(Request $r): Response
    {
        return Response::ok(['berkas' => $this->berkas->unggah($r->get('user'), $r)], 201);
    }

    /** ?unduh=1 → disimpan sebagai file (attachment); tanpa itu ditampilkan di browser (inline). */
    public function unduh(Request $r): Response
    {
        return $this->berkas->unduh($r->get('user'), (int) $r->param('id'), $r->query('unduh') === '1');
    }
}
