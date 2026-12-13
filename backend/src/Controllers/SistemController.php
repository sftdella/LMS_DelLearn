<?php

declare(strict_types=1);

namespace DelLearn\Controllers;

use DelLearn\Core\Request;
use DelLearn\Core\Response;
use PDO;

/** Status layanan. /health publik (tanpa detail), /sistem/status khusus Admin. */
final class SistemController
{
    public const VERSI_API = 'M2';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** GET /health — apakah API & database dapat dipakai. */
    public function health(Request $request): Response
    {
        $this->pdo->query('SELECT 1')->fetchColumn();
        $kurang = $this->kekuranganDeployment();
        if ($kurang !== []) {
            // Nama pengaturan yang kurang hanya ke log server (Vercel → Logs); publik cukup pesan umum
            error_log('[DelLearn] Konfigurasi deployment belum lengkap: ' . implode(', ', $kurang));
            return Response::gagal(503, 'Konfigurasi server belum lengkap.');
        }
        return Response::ok(['status' => 'ok']);
    }

    /**
     * DEPLOY_SERVERLESS=1 (Vercel): semua yang harus persisten wajib di luar container. Nilai rahasia tidak pernah
     * dikembalikan — hanya nama pengaturan yang belum benar.
     * @return list<string>
     */
    private function kekuranganDeployment(): array
    {
        $c = dellearn_config();
        if ($c['DEPLOY_SERVERLESS'] !== '1') {
            return [];
        }
        $kurang = [];
        if ($c['SESSION_DRIVER'] !== 'database') {
            $kurang[] = 'SESSION_DRIVER';
        }
        if ($c['STORAGE_DRIVER'] !== 'blob') {
            $kurang[] = 'STORAGE_DRIVER';
        }
        if (!str_starts_with($c['BLOB_READ_WRITE_TOKEN'], 'vercel_blob_rw_')) {
            $kurang[] = 'BLOB_READ_WRITE_TOKEN';
        }
        if (!preg_match('/^[0-9a-f]{64,}$/i', trim($c['KUNCI_PENGERJAAN']))) {
            $kurang[] = 'KUNCI_PENGERJAAN';
        }
        if ($c['TRUST_PROXY'] !== '1') {
            $kurang[] = 'TRUST_PROXY';
        }
        try {
            $this->pdo->query('SELECT 1 FROM sesi_php LIMIT 0')->closeCursor();
        } catch (\PDOException) {
            $kurang[] = 'tabel sesi_php (database/perubahan/004_vercel_sesi_php.sql)';
        }
        return $kurang;
    }

    /** GET /sistem/status — Admin. */
    public function status(Request $request): Response
    {
        $r = $this->pdo->query("SELECT VERSION() AS versi, NOW() AS waktu,
            (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE') AS tabel")->fetch();
        return Response::ok([
            'api'      => ['versi' => self::VERSI_API, 'php' => PHP_VERSION],
            'database' => ['terhubung' => true, 'server' => $r['versi'], 'tabel' => (int) $r['tabel']],
            'waktu'    => $r['waktu'],
            // Untuk memeriksa deployment (tanpa nilai rahasia)
            'deployment' => [
                'serverless' => dellearn_config()['DEPLOY_SERVERLESS'] === '1',
                'session'    => dellearn_config()['SESSION_DRIVER'] === 'database' ? 'database' : 'file',
                'penyimpanan' => dellearn_config()['STORAGE_DRIVER'] === 'blob' ? 'blob' : 'lokal',
                'https'      => Request::koneksiHttps(),
                'kekurangan' => $this->kekuranganDeployment(),
            ],
        ]);
    }
}
