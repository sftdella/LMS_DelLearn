<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use Closure;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Services\EvaluasiService;
use DelLearn\Services\PengerjaanService;

/**
 * /evaluasi (Pretest, Aktivitas, Latihan, Kuis), /tryout, Kelola Soal, pengerjaan peserta (/percobaan) dan pemantauan.
 * Peserta dilayani PengerjaanService (tanpa kunci jawaban, dengan jadwal & kunci alur); staf dilayani EvaluasiService.
 */
final class EvaluasiController
{
    /** @param Closure(): PengerjaanService $pengerjaan dibuat hanya bila dibutuhkan */
    public function __construct(
        private readonly EvaluasiService $evaluasi,
        private readonly Closure $pengerjaan
    ) {
    }

    private function kerja(): PengerjaanService
    {
        return ($this->pengerjaan)();
    }

    private static function peserta(Request $r): bool
    {
        return $r->get('user')['role'] === 'peserta';
    }

    // ---- evaluasi
    public function daftar(Request $r): Response
    {
        $u = $r->get('user');
        return Response::ok(['evaluasi' => self::peserta($r) ? $this->kerja()->daftar($u, $r) : $this->evaluasi->daftar($u, $r)]);
    }

    public function detail(Request $r): Response
    {
        $u = $r->get('user');
        $id = (int) $r->param('id');
        return Response::ok(['evaluasi' => self::peserta($r) ? $this->kerja()->detail($u, $id) : $this->evaluasi->detail($u, $id)]);
    }

    public function tambah(Request $r): Response
    {
        return Response::ok(['evaluasi' => $this->evaluasi->tambah($r->get('user'), $r->json())], 201);
    }

    public function ubah(Request $r): Response
    {
        return Response::ok(['evaluasi' => $this->evaluasi->ubah($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function hapus(Request $r): Response
    {
        return Response::ok($this->evaluasi->hapus($r->get('user'), (int) $r->param('id')));
    }

    public function geserUrutan(Request $r): Response
    {
        return Response::ok($this->evaluasi->geserUrutan($r->get('user'), (int) $r->param('id'), $r->json()));
    }

    // ---- kelola soal
    public function soal(Request $r): Response
    {
        return Response::ok($this->evaluasi->soal($r->get('user'), (int) $r->param('id')));
    }

    public function simpanSoal(Request $r): Response
    {
        return Response::ok($this->evaluasi->simpanSoal($r->get('user'), (int) $r->param('id'), $r->json()));
    }

    // ---- try out
    public function daftarTO(Request $r): Response
    {
        $u = $r->get('user');
        return Response::ok(['tryout' => self::peserta($r) ? $this->kerja()->daftar($u, $r, true) : $this->evaluasi->daftarTO($u, $r)]);
    }

    public function detailTO(Request $r): Response
    {
        $u = $r->get('user');
        $id = (int) $r->param('id');
        return Response::ok(['tryout' => self::peserta($r) ? $this->kerja()->detail($u, $id, true) : $this->evaluasi->detailTO($u, $id)]);
    }

    public function tambahTO(Request $r): Response
    {
        return Response::ok(['tryout' => $this->evaluasi->tambahTO($r->get('user'), $r->json())], 201);
    }

    public function ubahTO(Request $r): Response
    {
        return Response::ok(['tryout' => $this->evaluasi->ubahTO($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function hapusTO(Request $r): Response
    {
        return Response::ok($this->evaluasi->hapusTO($r->get('user'), (int) $r->param('id')));
    }

    // ---- pengerjaan (peserta) & pemantauan (staf)
    public function mulai(Request $r): Response
    {
        // 201 = percobaan baru; 200 = melanjutkan percobaan yang belum dikirim
        $h = $this->kerja()->mulai($r->get('user'), (int) $r->param('id'));
        return Response::ok(['percobaan' => $h['percobaan'], 'baru' => $h['baru']], $h['baru'] ? 201 : 200);
    }

    public function percobaan(Request $r): Response
    {
        return Response::ok(['percobaan' => $this->kerja()->percobaan($r->get('user'), (int) $r->param('id'))]);
    }

    public function jawab(Request $r): Response
    {
        return Response::ok($this->kerja()->jawab($r->get('user'), (int) $r->param('id'), $r->json()));
    }

    public function selesai(Request $r): Response
    {
        return Response::ok(['percobaan' => $this->kerja()->selesai($r->get('user'), (int) $r->param('id'), $r->json())]);
    }

    public function pemantauan(Request $r): Response
    {
        return Response::ok($this->kerja()->pemantauan($r->get('user'), (int) $r->param('id')));
    }

    public function alur(Request $r): Response
    {
        return Response::ok($this->kerja()->alurPertemuan($r->get('user'), (int) $r->param('id')));
    }
}
