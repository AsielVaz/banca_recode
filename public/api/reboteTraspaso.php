<?php
declare(strict_types=1);

use Banca\Core\Auth;
use Banca\Core\Csrf;
use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Core\Http;
use Banca\Core\Validation;
use Banca\Repository\BankingRepository;
use Banca\Service\MobileLoginService;
use Banca\Service\MobileTokenCodec;
use Banca\Service\TransferService;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$error = static fn (string $message, int $status = 200): never => Http::json([
    ['estatus' => 'Error', 'mensaje' => $message, 'subMensaje' => 'error'],
], $status);

if (Http::method() !== 'POST') {
    header('Allow: POST');
    $error('Usa POST para solicitar un traspaso.', 405);
}
try {
    $token = $_POST['tokenApp'] ?? $_POST['token'] ?? null;
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($authorization !== '') {
        if (preg_match('/\ABearer[ \t]+([^\s]+)\z/i', trim($authorization), $matches) !== 1) {
            $error('El token de sesión no es válido. Inicia sesión de nuevo en la app.', 401);
        }
        $token = $matches[1];
    }

    $mobileAccount = null;
    if ($token !== null) {
        if (!is_string($token) || $token === '') {
            $error('El token de sesión no es válido. Inicia sesión de nuevo en la app.', 401);
        }
        $key = (string) Env::get('MOBILE_LEGACY_TOKEN_KEY', '');
        if ($key === '') {
            $error('El acceso móvil a traspasos no está disponible en este momento.', 503);
        }
        $codec = new MobileTokenCodec($key);
        $mobileAccount = (new MobileLoginService(Database::connection(), $codec))->authenticateToken($token);
        if ($mobileAccount === null) {
            $error('El token de sesión no es válido o venció. Inicia sesión de nuevo en la app.', 401);
        }
        $clientId = (int) $mobileAccount['cliente'];
        $userId = (int) $mobileAccount['id'];
    } else {
        if (!Auth::check()) {
            $error('Inicia sesión para realizar el traspaso.', 401);
        }
        $clientId = Auth::clientId();
        $userId = Auth::id();
        $account = BankingRepository::make()->activeSessionAccount($userId);
        if (!Auth::matchesAccount($account) || trim((string) ($account['2fa'] ?? '')) === '') {
            $error('Inicia sesión con la autenticación de dos factores habilitada.', 403);
        }

        // El formulario web anterior se admite cuando Fetch Metadata acredita el mismo origen.
        if (isset($_POST['_csrf']) || isset($_SERVER['HTTP_X_CSRF_TOKEN'])
            || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') !== 'same-origin') {
            try {
                Csrf::verify();
            } catch (RuntimeException $exception) {
                $error($exception->getMessage(), 403);
            }
        }
    }

    $origin = filter_var($_POST['cliente_origen'] ?? '', FILTER_VALIDATE_INT);
    $destination = filter_var($_POST['cliente_destino'] ?? '', FILTER_VALIDATE_INT);
    $requestKey = $_POST['clave_unica'] ?? '';
    if ($origin !== $clientId) {
        $error('La cartera de origen no corresponde a tu sesión.', 403);
    }
    if ($destination === false || $destination <= 0) {
        throw new InvalidArgumentException('Selecciona una cartera de destino válida.');
    }
    if (!is_string($requestKey) || preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $requestKey) !== 1) {
        throw new InvalidArgumentException('La clave única del traspaso no es válida.');
    }

    $amount = $_POST['monto'] ?? '';
    if (!is_string($amount)) {
        throw new InvalidArgumentException('El monto no es válido.');
    }
    (new TransferService())->execute(
        $clientId,
        $destination,
        $userId,
        Validation::money($amount),
        Validation::text($_POST['detalle'] ?? '', 'Detalle', 500, false),
        $requestKey,
        $mobileAccount,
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
    error_log('Banca 14 reboteTraspaso: ' . $exception::class . ' en ' . basename($exception->getFile()) . ':' . $exception->getLine());
    $error('No se pudo completar el traspaso. Inténtalo nuevamente.', 503);
}
