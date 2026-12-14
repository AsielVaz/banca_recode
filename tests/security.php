<?php
declare(strict_types=1);

use Banca\Core\Auth;
use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Repository\BankingRepository;
use Banca\Service\SpeiGateway;
use Banca\Service\TotpService;
use Banca\Service\WithdrawalService;

require dirname(__DIR__) . '/src/bootstrap.php';

$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
};

$index = file_get_contents(dirname(__DIR__) . '/public/index.php') ?: '';
foreach ([
    'Strict-Transport-Security',
    'Cross-Origin-Opener-Policy',
    'Content-Security-Policy',
    'X-Content-Type-Options',
    'X-Frame-Options',
    'Referrer-Policy',
] as $header) {
    $assert(str_contains($index, $header), "Falta la cabecera {$header}.");
}
$assert(!str_contains($index, "'unsafe-inline'"), 'La CSP permite contenido inline inseguro.');

$htaccess = file_get_contents(dirname(__DIR__) . '/.htaccess') ?: '';
foreach (['src|views|vendor|storage|tests|database|docs', 'composer\\.(?:json|lock)', 'Options -Indexes'] as $rule) {
    $assert(str_contains($htaccess, $rule), "Falta una regla de protección: {$rule}");
}

$key = trim((string) Env::get('APP_KEY', ''));
$assert(strlen($key) >= 32, 'APP_KEY no tiene longitud suficiente.');
$assert(preg_match('/change|replace|example|placeholder|changeme/i', $key) !== 1, 'APP_KEY conserva un valor de ejemplo.');
$assert((int) Env::get('SESSION_IDLE_TIMEOUT', '0') >= 300, 'No se configuró el tiempo de inactividad.');
$assert((int) Env::get('SESSION_ABSOLUTE_TIMEOUT', '0') >= 300, 'No se configuró la duración absoluta.');
$assert((int) Env::get('SESSION_ABSOLUTE_TIMEOUT', '0') >= (int) Env::get('SESSION_IDLE_TIMEOUT', '0'), 'La duración absoluta es menor al tiempo de inactividad.');

$pdo = Database::connection();
$repository = new BankingRepository($pdo);
$pdo->beginTransaction();
try {
    $email = 'security-' . bin2hex(random_bytes(6)) . '@example.test';
    $ip = '198.51.100.' . random_int(1, 254);
    $_SERVER['REMOTE_ADDR'] = $ip;
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $repository->logLogin($email, false);
    }
    $assert($repository->failedLogins($email, '203.0.113.10') >= 6, 'El límite por cuenta no detectó los intentos.');
    $assert($repository->failedLogins('other@example.test', $ip) >= 6, 'El límite por IP no detectó los intentos.');

    $candidate = $pdo->query("SELECT u.id, u.cliente FROM usuarios u
        JOIN clientes c ON c.id = u.cliente AND c.activo = 1
        WHERE u.`2fa` IS NOT NULL AND TRIM(u.`2fa`) <> '' ORDER BY u.id LIMIT 1")->fetch();
    $assert($candidate !== false, 'Se requiere una cartera activa con 2FA para la prueba de retiros.');
    $userId = (int) $candidate['id'];
    $initialFailures = $repository->failedWithdrawalCodes($userId);
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $repository->logFailedWithdrawalCode($userId);
    }
    $assert($repository->failedWithdrawalCodes($userId) === $initialFailures + 8, 'No se contabilizaron los fallos de 2FA de retiro.');
    $service = new WithdrawalService($repository);
    $attempts = [
        static fn () => $service->execute($userId, (int) $candidate['cliente'], [
            'concept' => 'Deposito', 'totp' => '000000', 'reference' => '10HUM0123456789ABCDE',
        ]),
        static fn () => $service->executeBatch($userId, (int) $candidate['cliente'], '000000', [['reference' => '10HUM0123456789ABCDE']]),
    ];
    foreach ($attempts as $attempt) {
        try {
            $attempt();
            throw new LogicException('Se permitió autorizar un retiro tras agotar los intentos.');
        } catch (RuntimeException $exception) {
            $assert(str_contains($exception->getMessage(), 'Demasiados intentos'), 'Se esperaba un bloqueo de 2FA de retiro.');
        }
    }
} finally {
    $pdo->rollBack();
}

$assert(!(new TotpService())->verify('!!!', '123456'), 'Se aceptó un secreto 2FA inválido.');
$oldMode = $_SERVER['SPEI_MODE'] ?? null;
$oldEndpoint = $_SERVER['SPEI_API_URL'] ?? null;
$_SERVER['SPEI_MODE'] = 'api';
$_SERVER['SPEI_API_URL'] = 'http://example.invalid';
try {
    (new SpeiGateway())->send(['reference' => '10HUM0123456789ABCDE']);
    throw new LogicException('El adaptador SPEI aceptó una URL sin HTTPS.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'HTTPS'), 'No se rechazó explícitamente el transporte SPEI sin TLS.');
} finally {
    $_SERVER['SPEI_MODE'] = $oldMode;
    $_SERVER['SPEI_API_URL'] = $oldEndpoint;
}

$account = [
    'id' => 1,
    'cliente' => 1,
    'email' => 'session@example.test',
    'nombre' => 'Prueba',
    'password' => 'fixture-original',
    '2fa' => '',
];
Auth::login($account);
$assert(Auth::matchesAccount($account), 'La sesión activa no coincide con su cuenta.');
$assert(!Auth::matchesAccount(array_replace($account, ['cliente' => 2])), 'Se conservó acceso a una cartera reasignada.');
$assert(!Auth::matchesAccount(false), 'Se conservó acceso sin una cuenta activa.');
$changed = array_replace($account, ['password' => 'fixture-actualizado']);
$assert(!Auth::matchesAccount($changed), 'La rotación de credenciales no invalida una sesión anterior.');
$oldSession = session_id();
Auth::refreshCredentials($changed);
$assert(session_id() !== $oldSession && Auth::matchesAccount($changed), 'La sesión que actualizó las credenciales no se renovó.');
$_SESSION['auth']['authenticated_at'] = time() - 601;
try {
    Auth::requireRecentAuthentication(600);
    throw new LogicException('Se autorizó un cambio sensible con autenticación antigua.');
} catch (RuntimeException $exception) {
    $assert(str_contains($exception->getMessage(), 'iniciar sesión'), 'No se solicitó un nuevo inicio de sesión.');
}
$_SESSION['auth']['authenticated_at'] = time() - 3601;
$_SESSION['auth']['last_activity'] = time() - ((int) Env::get('SESSION_IDLE_TIMEOUT', '1800') + 1);
$assert(Auth::check() === false, 'Una sesión inactiva continuó autenticada.');
$assert(session_status() === PHP_SESSION_ACTIVE && Auth::user() === null, 'La sesión expirada no pudo continuar como sesión anónima.');

echo "Seguridad correcta: {$passed} controles verificados.\n";
