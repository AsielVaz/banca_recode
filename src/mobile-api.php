<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Service\BankLookupClient;
use Banca\Service\MobileLoginService;
use Banca\Service\MobileTokenCodec;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($operation === 'login') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($method === 'OPTIONS') {
        exit;
    }
}
$expectedMethod = $operation === 'bank' ? 'GET' : 'POST';
if ($method !== $expectedMethod) {
    header('Allow: ' . $expectedMethod . ($operation === 'login' ? ', OPTIONS' : ''));
    http_response_code(405);
    exit;
}

try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    Env::load(dirname(__DIR__) . '/.env');
    date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'America/Mexico_City'));
    if ($operation === 'bank') {
        $bin = $_GET['numero'] ?? '';
        if (!is_string($bin) || preg_match('/\A[0-9]{6,8}\z/', $bin) !== 1) {
            echo '0';
            exit;
        }
        echo (new BankLookupClient())->lookup($bin, true);
        exit;
    }

    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) {
        http_response_code(413);
        exit;
    }
    $fields = $_POST;
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($contentType === 'application/json') {
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if ($raw === false || strlen($raw) > 16384) {
            http_response_code(413);
            exit;
        }
        $fields = json_decode($raw, true, 16);
        if (!is_array($fields)) {
            http_response_code(400);
            exit;
        }
    }
    $field = static fn (string $key): string => is_string($fields[$key] ?? null) ? $fields[$key] : '';
    $codec = new MobileTokenCodec((string) Env::get('MOBILE_LEGACY_TOKEN_KEY', ''));
    $service = new MobileLoginService(Database::connection(), $codec);
    if ($operation === 'login') {
        $code = $fields['2fa'] ?? '';
        $answer = $service->login(
            $field('usuario'),
            $field('password'),
            is_int($code) ? $code : trim($field('2fa')),
            is_string($fields['deviceToken'] ?? null) ? $fields['deviceToken'] : null,
        );
    } else {
        $answer = $service->renew($field('token'));
    }
    echo json_encode($answer, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $databaseError = $exception instanceof PDOException ? $exception : $exception->getPrevious();
    $driverCode = $databaseError instanceof PDOException ? (int) ($databaseError->errorInfo[1] ?? 0) : 0;
    error_log(sprintf(
        'Banca 14 API móvil (%s): %s en %s:%d%s',
        $operation,
        $exception::class,
        basename($exception->getFile()),
        $exception->getLine(),
        $driverCode > 0 ? ' MySQL=' . $driverCode : '',
    ));
    http_response_code(503);
    if ($operation !== 'bank') {
        echo json_encode(['estatus' => 'Error', 'metodo' => 'login14', 'mensaje' => 'Servicio no disponible. Intente de nuevo.']);
    }
}
