<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\DashboardService;
use DelLearn\Services\RekapService;

/** /rekap-nilai, /nilai-saya, /dashboard (Milestone 7). */
final class LaporanController
{
    public function __construct(private readonly RekapService $rekap, private readonly DashboardService $dashboard)
    {
    }

    /** GET /rekap-nilai?kelasId=&mapel=&cari= (Admin & Pengajar) → { baris, ringkasan, bobot } */
    public function rekap(Request $r): Response
    {
        return Response::ok($this->rekap->daftar($r->get('user'), $r));
    }

    /** GET /nilai-saya (Peserta) → nilai efektif + riwayat milik sendiri */
    public function nilaiSaya(Request $r): Response
    {
        return Response::ok($this->rekap->saya($r->get('user')));
    }

    /** GET /dashboard (semua role) → isi dashboard sesuai role */
    public function dashboard(Request $r): Response
    {
        return Response::ok($this->dashboard->untuk($r->get('user')));
    }
}
