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
        return Response::ok(['status' => 'ok']);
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
        ]);
    }
}
