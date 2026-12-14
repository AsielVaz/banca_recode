<?php
declare(strict_types=1);

use Banca\Core\Env;
use Banca\Core\Http;
use Banca\Service\StpRefundJob;
use Banca\Service\StpRefundReceipt;

ini_set('display_errors', '0');
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
Env::load(dirname(__DIR__, 2) . '/.env');
if (Http::method() !== 'GET') {
    header('Allow: GET');
    Http::json(['estatus' => 'metodo_no_permitido'], 405);
}

$https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
if (!in_array($https, ['on', '1'], true) && (int) ($_SERVER['SERVER_PORT'] ?? 0) !== 443) {
    Http::json(['estatus' => 'https_requerido'], 403);
}
$expected = (string) Env::get('STP_REFUND_API_KEY', '');
if (preg_match('/\A[a-f0-9]{64}\z/i', $expected) !== 1) {
    Http::json(['estatus' => 'servicio_no_configurado'], 503);
}
$key = $_GET['api_key'] ?? null;
if (!is_string($key) || strlen($key) !== 64 || !hash_equals($expected, $key)) {
    Http::json(['estatus' => 'no_autorizado'], 401);
}

try {
    $receipt = new StpRefundReceipt();
    Http::json((new StpRefundJob($receipt->send(...)))->run());
} catch (Throwable $error) {
    $detail = $error instanceof RuntimeException && !$error instanceof PDOException ? ' ' . $error->getMessage() : '';
    error_log('Banca 14: cron devolución STP (' . $error::class . ').' . $detail);
    Http::json(['estatus' => 'error', 'mensaje' => 'No se pudo completar el proceso de devoluciones.'], 503);
}
