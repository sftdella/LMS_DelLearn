<?php
/**
 * DelLearn API — front controller. Semua request API masuk lewat file ini.
 * Daftar endpoint ada di src/routes.php; perlindungan bawaan (CSRF, login, role) ada di src/Core/Router.php.
 *
 * Alamat endpoint relatif terhadap folder public/, mis.:
 *   http://localhost/dellearn/backend/public/auth/login   (Apache + .htaccess)
 *   http://127.0.0.1:8090/auth/login                      (php -S, lihat docs/BACKEND-MILESTONE-2.md)
 */

declare(strict_types=1);

use DelLearn\Core\HttpException;
use DelLearn\Core\Request;
use DelLearn\Core\Response;
use DelLearn\Core\Router;
use DelLearn\Layanan;
use DelLearn\Middleware\AuthMiddleware;
use DelLearn\Middleware\CsrfMiddleware;

require __DIR__ . '/../src/bootstrap.php';

// Fatal error (mis. kehabisan memori) tetap dijawab JSON tanpa detail internal
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[DelLearn] Fatal: ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) {
            Response::gagal(500, 'Terjadi kesalahan pada server.')->kirim();
        }
    }
});

try {
    $request = Request::dariGlobal();
    $layanan = new Layanan();
    $csrf = new CsrfMiddleware();
    $router = new Router(
        static fn (Request $r, callable $lanjut) => (new AuthMiddleware($layanan->auth()))($r, $lanjut),
        static fn (Request $r, callable $lanjut) => $csrf($r, $lanjut)
    );
    (require __DIR__ . '/../src/routes.php')($router, $layanan);

    $response = $router->jalankan($request);
} catch (HttpException $e) {
    $response = Response::gagal($e->status(), $e->getMessage(), $e->errors(), $e->headers());
} catch (PDOException $e) {
    // Deadlock / batas tunggu kunci saat beberapa admin mengubah data bersamaan → aman diulang
    error_log('[DelLearn] PDOException ' . ($e->errorInfo[1] ?? '?') . ': ' . $e->getMessage());
    $response = DelLearn\Core\DbGalat::bentrok($e)
        ? Response::gagal(409, 'Data sedang diubah pengguna lain. Silakan coba lagi.')
        : Response::gagal(500, 'Terjadi kesalahan pada server.');
} catch (RuntimeException $e) {
    // db() gagal terhubung → layanan database tidak tersedia (rincian hanya di log server)
    $dbMati = $e->getPrevious() instanceof PDOException;
    error_log('[DelLearn] ' . get_class($e) . ': ' . $e->getMessage());
    $response = $dbMati
        ? Response::gagal(503, 'Layanan database sedang tidak tersedia. Coba lagi nanti.')
        : Response::gagal(500, 'Terjadi kesalahan pada server.');
} catch (Throwable $e) {
    error_log('[DelLearn] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $response = Response::gagal(500, 'Terjadi kesalahan pada server.');
}

$response->kirim();
