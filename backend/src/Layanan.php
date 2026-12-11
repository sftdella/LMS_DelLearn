<?php

declare(strict_types=1);

namespace DelLearn;

use DelLearn\Controllers\AksesController;
use DelLearn\Controllers\AuthController;
use DelLearn\Controllers\KelasController;
use DelLearn\Controllers\PengajarController;
use DelLearn\Controllers\PesertaController;
use DelLearn\Controllers\PertemuanController;
use DelLearn\Controllers\BerkasController;
use DelLearn\Controllers\ModulController;
use DelLearn\Controllers\EvaluasiController;
use DelLearn\Controllers\TugasController;
use DelLearn\Controllers\LaporanController;
use DelLearn\Repositories\DashboardRepository;
use DelLearn\Repositories\RekapRepository;
use DelLearn\Services\DashboardService;
use DelLearn\Services\RekapService;
use DelLearn\Core\Request;
use DelLearn\Repositories\PengumpulanRepository;
use DelLearn\Repositories\TugasRepository;
use DelLearn\Services\TugasService;
use DelLearn\Repositories\AktivitasRepository;
use DelLearn\Repositories\EvaluasiRepository;
use DelLearn\Repositories\PercobaanRepository;
use DelLearn\Repositories\SoalRepository;
use DelLearn\Services\AlurService;
use DelLearn\Services\EvaluasiService;
use DelLearn\Services\PengerjaanService;
use DelLearn\Repositories\BerkasRepository;
use DelLearn\Repositories\ModulRepository;
use DelLearn\Repositories\ProgresModulRepository;
use DelLearn\Services\BerkasService;
use DelLearn\Services\ModulService;
use DelLearn\Repositories\PertemuanRepository;
use DelLearn\Services\PertemuanService;
use DelLearn\Repositories\PesertaRepository;
use DelLearn\Services\PesertaService;
use DelLearn\Services\PengajarService;
use DelLearn\Controllers\SistemController;
use DelLearn\Repositories\AksesRepository;
use DelLearn\Repositories\KelasRepository;
use DelLearn\Repositories\PengajarRepository;
use DelLearn\Repositories\UserRepository;
use DelLearn\Services\AksesService;
use DelLearn\Services\AuthService;
use DelLearn\Services\KelasService;
use DelLearn\Services\PembatasLogin;

/**
 * Penyedia objek (controller/service) yang dibuat MALAS: hanya saat rute yang cocok membutuhkannya,
 * dan sekali per request. Alamat yang salah tidak membuka koneksi database.
 */
final class Layanan
{
    private array $objek = [];

    private function sekali(string $kunci, callable $buat): object
    {
        return $this->objek[$kunci] ??= $buat();
    }

    public function auth(): AuthService
    {
        return $this->sekali('auth', fn () => new AuthService(new UserRepository(db()), new PembatasLogin(db())));
    }

    public function authController(): AuthController
    {
        return $this->sekali('authC', fn () => new AuthController($this->auth()));
    }

    public function aksesController(): AksesController
    {
        return $this->sekali('aksesC', fn () => new AksesController($this->akses()));
    }

    public function sistemController(): SistemController
    {
        return $this->sekali('sistemC', fn () => new SistemController(db()));
    }

    public function akses(): AksesService
    {
        return $this->sekali('akses', fn () => new AksesService(new AksesRepository(db())));
    }

    public function kelasRepo(): KelasRepository
    {
        return $this->sekali('kelasRepo', fn () => new KelasRepository(db()));
    }

    public function pengajarRepo(): PengajarRepository
    {
        return $this->sekali('pengajarRepo', fn () => new PengajarRepository(db()));
    }

    public function pengajarController(): PengajarController
    {
        return $this->sekali('pengajarC', fn () => new PengajarController(new PengajarService(db(), $this->pengajarRepo(), $this->kelasRepo())));
    }

    public function pesertaController(): PesertaController
    {
        return $this->sekali('pesertaC', fn () => new PesertaController(new PesertaService(db(), new PesertaRepository(db()), $this->kelasRepo(), $this->akses())));
    }

    public function pertemuanController(): PertemuanController
    {
        return $this->sekali('pertemuanC', fn () => new PertemuanController(new PertemuanService(db(), new PertemuanRepository(db()), $this->kelasRepo(), $this->akses())));
    }

    public function modulService(): ModulService
    {
        return $this->sekali('modulS', fn () => new ModulService(db(), new ModulRepository(db()), new ProgresModulRepository(db()), $this->berkasRepo(),
            $this->kelasRepo(), new PertemuanRepository(db()), new PesertaRepository(db()), new AksesRepository(db()), $this->akses(),
            fn (int $pesertaId, int $modulId, int $pertemuanId): string => $this->alur()->alasanKunci($pesertaId, 'modul', $modulId, $pertemuanId)));
    }

    public function berkasRepo(): BerkasRepository
    {
        return $this->sekali('berkasRepo', fn () => new BerkasRepository(db()));
    }

    public function modulController(): ModulController
    {
        return $this->sekali('modulC', fn () => new ModulController($this->modulService()));
    }

    public function berkasService(): BerkasService
    {
        return $this->sekali('berkasS', fn () => new BerkasService($this->berkasRepo(), $this->modulService(),
            fn (array $u, int $evaluasiId): bool => $u['role'] === 'peserta'
                ? $this->pengerjaanService()->bolehLihat($u, $evaluasiId)
                : $this->evaluasiService()->bolehLihat($u, $evaluasiId),
            fn (array $u, int $berkasId): bool => $this->tugasService()->bolehBerkas($u, $berkasId)));
    }

    public function berkasController(): BerkasController
    {
        return $this->sekali('berkasC', fn () => new BerkasController($this->berkasService()));
    }

    // ---- Milestone 6 — Tugas, pengumpulan & penilaian

    public function tugasService(): TugasService
    {
        return $this->sekali('tugasS', fn () => new TugasService(db(), new TugasRepository(db()), new PengumpulanRepository(db()), $this->berkasRepo(),
            $this->kelasRepo(), new PertemuanRepository(db()), new PesertaRepository(db()), new AksesRepository(db()), $this->akses(),
            fn (array $u, Request $r): array => $this->berkasService()->simpanUnggahan($u, $r, 'tugas_jawaban')));
    }

    public function tugasController(): TugasController
    {
        return $this->sekali('tugasC', fn () => new TugasController($this->tugasService()));
    }

    // ---- Milestone 7 — Rekap nilai & dashboard

    public function rekapService(): RekapService
    {
        return $this->sekali('rekapS', fn () => new RekapService(new RekapRepository(db()), $this->kelasRepo(), new PesertaRepository(db()), $this->akses()));
    }

    public function laporanController(): LaporanController
    {
        return $this->sekali('laporanC', fn () => new LaporanController($this->rekapService(), new DashboardService($this->kelasRepo(), $this->pengajarRepo(),
            new PesertaRepository(db()), new PertemuanRepository(db()), new ModulRepository(db()), new TugasRepository(db()), $this->evaluasiRepo(),
            new PercobaanRepository(db()), new PengumpulanRepository(db()), new DashboardRepository(db()), $this->evaluasiService(), $this->alur(),
            $this->rekapService())));
    }

    public function kelasController(): KelasController
    {
        return $this->sekali('kelasC', fn () => new KelasController(new KelasService(db(), $this->kelasRepo(), $this->pengajarRepo(), $this->akses())));
    }

    // ---- Milestone 5 — Evaluasi & pengerjaan

    public function evaluasiRepo(): EvaluasiRepository
    {
        return $this->sekali('evaluasiRepo', fn () => new EvaluasiRepository(db()));
    }

    public function soalRepo(): SoalRepository
    {
        return $this->sekali('soalRepo', fn () => new SoalRepository(db()));
    }

    public function aktivitasRepo(): AktivitasRepository
    {
        return $this->sekali('aktivitasRepo', fn () => new AktivitasRepository(db()));
    }

    public function evaluasiService(): EvaluasiService
    {
        return $this->sekali('evaluasiS', fn () => new EvaluasiService(db(), $this->evaluasiRepo(), $this->soalRepo(), $this->aktivitasRepo(),
            $this->kelasRepo(), new PertemuanRepository(db()), $this->berkasRepo(), $this->akses()));
    }

    /** Kunci alur berurutan peserta (dipakai pengerjaan & modul). */
    public function alur(): AlurService
    {
        return $this->sekali('alur', fn () => new AlurService(db(), $this->evaluasiRepo(), new ModulRepository(db()), new ProgresModulRepository(db()),
            new PercobaanRepository(db()), new PertemuanRepository(db())));
    }

    public function pengerjaanService(): PengerjaanService
    {
        return $this->sekali('pengerjaanS', fn () => new PengerjaanService(db(), $this->evaluasiRepo(), $this->soalRepo(), $this->aktivitasRepo(),
            new PercobaanRepository(db()), new PertemuanRepository(db()), $this->kelasRepo(), new PesertaRepository(db()), new AksesRepository(db()),
            $this->akses(), $this->alur(), $this->evaluasiService()));
    }

    public function evaluasiController(): EvaluasiController
    {
        return $this->sekali('evaluasiC', fn () => new EvaluasiController($this->evaluasiService(), fn () => $this->pengerjaanService()));
    }
}
