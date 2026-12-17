<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Core\Http;
use Banca\Core\Validation;
use Banca\Repository\BankingRepository;
use Banca\Service\MobileLoginService;
use Banca\Service\MobileTokenCodec;
use Banca\Service\TransferService;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
Env::load(dirname(__DIR__, 2) . '/.env');
date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'America/Mexico_City'));
ini_set('display_errors', '0');

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (Http::method() === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$action = $_POST['accion'] ?? '';
$error = static fn (string $message, int $status = 200): never => Http::json(
    $action === 'dameCarterasGrupo' ? ['error' => $message] : [
        ['estatus' => 'Error', 'mensaje' => $message, 'subMensaje' => 'error'],
    ],
    $status,
);
if (Http::method() !== 'POST') {
    header('Allow: POST, OPTIONS');
    $error('Usa POST para consultar carteras o traspasar.', 405);
}
if (!in_array($action, ['dameCarterasGrupo', 'enviarTraspaso', 'traspasoAbsoluto'], true)) {
    $error('La acción solicitada no existe.', 400);
}

$token = $_POST['token'] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 256) {
    $error('Inicia sesión de nuevo en la app para continuar.', 401);
}
$key = (string) Env::get('MOBILE_LEGACY_TOKEN_KEY', '');
if ($key === '') {
    $error('El acceso móvil a carteras no está disponible en este momento.', 503);
}

try {
    $pdo = Database::connection();
    $account = (new MobileLoginService($pdo, new MobileTokenCodec($key)))->authenticateToken($token);
    if ($account === null) {
        $error('El token de sesión no es válido o venció. Inicia sesión de nuevo en la app.', 401);
    }

    $clientId = (int) $account['cliente'];
    if ($action === 'dameCarterasGrupo') {
        $repository = new BankingRepository($pdo);
        if (!$repository->canInitiateTransfers($clientId)) {
            $error('El cliente no pertenece a ningún grupo o no es líder de grupo.');
        }
        Http::json($repository->destinationClients($clientId));
    }

    if ($action === 'traspasoAbsoluto' && filter_var($_POST['clienteOrigen'] ?? '', FILTER_VALIDATE_INT) !== $clientId) {
        $error('La cartera de origen no corresponde a tu sesión.');
    }
    $destination = filter_var($_POST['carteraDestino'] ?? '', FILTER_VALIDATE_INT);
    if ($destination === false || $destination <= 0) {
        throw new InvalidArgumentException('Selecciona una cartera de destino válida.');
    }
    $requestKey = $_POST['clave_unica'] ?? null;
    if ($requestKey !== null && (!is_string($requestKey) || preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $requestKey) !== 1)) {
        throw new InvalidArgumentException('La clave única del traspaso no es válida.');
    }
    $amount = $_POST['monto'] ?? '';
    if (!is_string($amount)) {
        throw new InvalidArgumentException('El monto no es válido.');
    }
    (new TransferService())->execute(
        $clientId,
        $destination,
        (int) $account['id'],
        Validation::money($amount),
        Validation::text($_POST['detalle'] ?? '', 'Detalle', 500, false),
        $requestKey,
        $account,
    );
    Http::json([[
        'estatus' => 'Se inserto correctamente el traspaso',
        'mensaje' => 'Traspaso entre cuentas efectuado',
        'subMensaje' => 'success',
    ]]);
} catch (Throwable $exception) {
    if ($exception instanceof InvalidArgumentException
        || ($exception instanceof RuntimeException && !$exception instanceof PDOException)) {
        $error($exception->getMessage());
    }
    error_log('Banca 14 bancaCarterasApi: ' . $exception::class . ' en ' . basename($exception->getFile()) . ':' . $exception->getLine());
    $error('No se pudo completar la operación de carteras. Inténtalo de nuevo.', 503);
}
