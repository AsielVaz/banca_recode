<?php
declare(strict_types=1);

use Banca\Core\Auth;
use Banca\Core\Csrf;
use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Core\Flash;
use Banca\Core\Http;
use Banca\Core\Validation;
use Banca\Core\View;
use Banca\Repository\BankingRepository;
use Banca\Repository\PasskeyRepository;
use Banca\Service\AuthService;
use Banca\Service\BankResolver;
use Banca\Service\SpeiWithdrawalLimit;
use Banca\Service\BatchTemplateService;
use Banca\Service\OperationToken;
use Banca\Service\LegacyCepPdf;
use Banca\Service\WithdrawalReceiptPdf;
use Banca\Service\PaymentsStatementExport;
use Banca\Service\TotpEnrollment;
use Banca\Service\TransferService;
use Banca\Service\WithdrawalService;
use Banca\Service\WithdrawalConcept;
use Banca\Service\WebAuthnConfig;
use Banca\Service\WebAuthnController;
use Banca\Service\WebAuthnService;

require dirname(__DIR__) . '/src/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Permissions-Policy: camera=(), microphone=(), geolocation=(), publickey-credentials-get=(self), publickey-credentials-create=(self)");
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('X-Permitted-Cross-Domain-Policies: none');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$route = Http::route();
$method = Http::method();

if ($route === '/health' && $method === 'GET') {
    try {
        Database::connection()->query('SELECT 1')->fetchColumn();
        Http::json(['status' => 'ok', 'database' => 'available']);
    } catch (Throwable) {
        Http::json(['status' => 'unavailable', 'database' => 'unavailable'], 503);
    }
}

$repository = BankingRepository::make();
$webauthnConfig = WebAuthnConfig::load();
$passkeys = new PasskeyRepository(Database::connection());
$webauthn = new WebAuthnService($webauthnConfig, $passkeys);

if (isset($_GET['webauthn'])) {
    $action = $_GET['webauthn'];
    if (!is_string($action)) {
        Http::json(['ok' => false, 'message' => 'Operación WebAuthn no disponible.'], 404);
    }
    (new WebAuthnController(Database::connection(), $webauthnConfig, $repository, $passkeys, $webauthn))
        ->handle($action);
}

/** @param callable():void $callback */
function postAction(callable $callback, string $success, string $failureRoute): never
{
    try {
        Csrf::verify();
        $callback();
        Flash::set('success', $success);
    } catch (Throwable $exception) {
        Flash::set('error', operationError($exception, 'No se pudo completar la operación. Inténtalo de nuevo.'));
    }
    Http::redirect($failureRoute);
}

function operationError(Throwable $exception, string $fallback): string
{
    if (!$exception instanceof PDOException && ($exception instanceof RuntimeException || $exception instanceof InvalidArgumentException)) {
        return $exception->getMessage();
    }
    error_log('Banca 14: ' . $exception::class . ' en ' . basename($exception->getFile()) . ':' . $exception->getLine());
    return $fallback;
}

if ($route === '/login' && $method === 'GET') {
    if (Auth::check()) {
        Http::redirect('/');
    }
    View::render('login', ['title' => 'Acceso seguro', 'webauthnEnabled' => $webauthn->isEnabled()], false);
    exit;
}

if ($route === '/login' && $method === 'POST') {
    postAction(static function () use ($repository): void {
        (new AuthService($repository))->attempt((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''), (string) ($_POST['totp'] ?? ''));
    }, 'Sesión iniciada correctamente.', '/');
}

if ($route === '/logout' && $method === 'POST') {
    Csrf::verify();
    Auth::logout();
    Http::redirect('/login');
}

Auth::requireUser();
$sessionAccount = $repository->activeSessionAccount(Auth::id());
if (!Auth::matchesAccount($sessionAccount)) {
    Auth::logout();
    Http::redirect('/login');
}
$hasTotp = trim((string) $sessionAccount['2fa']) !== '';
if (!$hasTotp && !in_array([$route, $method], [
    ['/security', 'GET'],
    ['/security/totp/start', 'POST'], ['/security/totp/enable', 'POST'],
], true)) {
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        Http::json(['ok' => false, 'message' => 'Configura el 2FA para usar Banca 14.'], 403);
    }
    Http::redirect('/security');
}

if ($route === '/security' && $method === 'GET') {
    $enrollment = new TotpEnrollment($repository);
    $secret = $enrollment->pendingSecret();
    if (!$hasTotp && $secret === null) {
        $enrollment->start();
        $secret = $enrollment->pendingSecret();
    }
    $enrollmentView = [
        'pendingSecret' => $secret,
        'qrImage' => $secret !== null ? $enrollment->qrImage($secret, (string) $sessionAccount['email']) : null,
    ];
    if (!$hasTotp) {
        View::render('totp-setup', $enrollmentView, false);
        exit;
    }
    View::render('security', $enrollmentView + [
        'title' => 'Seguridad', 'balance' => $repository->balance(Auth::clientId()),
        'webauthnEnabled' => $webauthn->isEnabled(),
        'passkeys' => $webauthn->isEnabled() ? $passkeys->publicCredentialsForUser(Auth::id()) : [],
    ]);
    exit;
}

if ($route === '/security/totp/start' && $method === 'POST') {
    postAction(static function () use ($repository, $hasTotp, $webauthnConfig): void {
        if ($hasTotp) {
            Auth::requireRecentAuthentication((int) $webauthnConfig['recent_auth_seconds']);
        }
        (new TotpEnrollment($repository))->start();
    }, 'Escanea el código QR con tu aplicación de autenticación.', '/security');
}

if ($route === '/security/totp/enable' && $method === 'POST') {
    try {
        Csrf::verify();
        if ($hasTotp) {
            Auth::requireRecentAuthentication((int) $webauthnConfig['recent_auth_seconds']);
        }
        $enrollment = new TotpEnrollment($repository);
        $password = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $code = is_string($_POST['totp'] ?? null) ? trim($_POST['totp']) : '';
        $sessionAccount['2fa'] = $enrollment->activate($sessionAccount, $password, $code);
        $notified = $enrollment->notify((string) $sessionAccount['email']);
        Auth::refreshCredentials($sessionAccount);
        Flash::set($notified ? 'success' : 'warning', $notified
            ? 'Autenticación 2FA activada. Enviamos una notificación al correo de tu cuenta.'
            : 'Autenticación 2FA activada. No fue posible enviar el aviso por correo.');
    } catch (Throwable $exception) {
        Flash::set('error', operationError($exception, 'No se pudo activar la autenticación 2FA.'));
    }
    Http::redirect('/security');
}

if ($route === '/movements/statement' && $method === 'GET') {
    $month = new DateTimeImmutable('first day of this month');
    $clientId = Auth::clientId();
    try {
        $from = Validation::date($_GET['from'] ?? $month->format('Y-m-d'), 'La fecha de inicio');
        $to = Validation::date($_GET['to'] ?? $month->modify('last day of this month')->format('Y-m-d'), 'La fecha de fin');
        if ($from > $to) {
            throw new InvalidArgumentException('La fecha de inicio debe ser igual o anterior a la fecha de fin.');
        }
        $movements = $repository->statementPayments($clientId, $from, $to);
        $xlsx = (new PaymentsStatementExport())->build($movements);
    } catch (Throwable $exception) {
        Flash::set('error', operationError($exception, 'No fue posible descargar el estado de cuenta.'));
        Http::redirect('/movements');
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"estado-cartera-{$clientId}-{$from}_{$to}.xlsx\"");
    echo $xlsx;
    exit;
}

if ($route === '/receipts/pdf' && $method === 'GET') {
    $value = $_GET['id'] ?? null;
    $id = is_string($value) && ctype_digit($value)
        ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    $receipt = $id === false ? false : $repository->withdrawalReceipt(Auth::clientId(), $id);
    if ($receipt === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Comprobante no encontrado.';
        exit;
    }

    session_write_close();
    $pdf = (new WithdrawalReceiptPdf())->build($receipt);
    header('Content-Type: application/pdf');
    header("Content-Disposition: inline; filename=\"comprobante-{$id}.pdf\"");
    echo $pdf;
    exit;
}

$user = Auth::user();
$balance = $repository->balance(Auth::clientId());

if ($route === '/' && $method === 'GET') {
    View::render('dashboard', [
        'title' => 'Resumen',
        'balance' => $balance,
        'movements' => $repository->movements(Auth::clientId(), 5),
        'withdrawals' => $repository->withdrawals(Auth::clientId(), 5),
        'canTransfer' => $repository->canInitiateTransfers(Auth::clientId()),
    ]);
    exit;
}

if ($route === '/movements' && $method === 'GET') {
    $month = new DateTimeImmutable('first day of this month');
    View::render('movements', [
        'title' => 'Movimientos',
        'balance' => $balance,
        'movements' => $repository->movements(Auth::clientId(), 300),
        'statementFrom' => $month->format('Y-m-d'),
        'statementTo' => $month->modify('last day of this month')->format('Y-m-d'),
    ]);
    exit;
}

if ($route === '/receipts' && $method === 'GET') {
    $withdrawals = array_map(static function (array $withdrawal): array {
        $withdrawal['pdf_url'] = Http::url('/receipts/pdf') . '&id=' . (int) $withdrawal['id'];
        $withdrawal['cep'] = LegacyCepPdf::verifiedReceiptUrl($withdrawal['cep']);
        return $withdrawal;
    }, $repository->withdrawals(Auth::clientId(), 300));
    View::render('receipts', ['title' => 'Retiros y comprobantes', 'balance' => $balance, 'withdrawals' => $withdrawals]);
    exit;
}

if ($route === '/contacts' && $method === 'GET') {
    $edit = isset($_GET['id']) ? $repository->contact((int) $_GET['id'], Auth::id()) : false;
    View::render('contacts', ['title' => 'Contactos', 'balance' => $balance, 'contacts' => $repository->contacts(Auth::id()), 'edit' => $edit]);
    exit;
}

if ($route === '/contacts/save' && $method === 'POST') {
    postAction(static function () use ($repository): void {
        $repository->saveContact(Auth::id(), [
            'numero' => Validation::account($_POST['numero'] ?? ''),
            'nombre' => Validation::text($_POST['nombre'] ?? '', 'Nombre', 100),
            'correo' => Validation::email($_POST['correo'] ?? ''),
            'telefono' => Validation::text($_POST['telefono'] ?? '', 'Teléfono', 100, false),
            'concepto' => Validation::text($_POST['concepto'] ?? '', 'Concepto', 100, false),
        ], !empty($_POST['id']) ? (int) $_POST['id'] : null);
    }, 'Contacto guardado.', '/contacts');
}

if ($route === '/contacts/delete' && $method === 'POST') {
    postAction(static function () use ($repository): void {
        $repository->deleteContact((int) ($_POST['id'] ?? 0), Auth::id());
    }, 'Contacto eliminado.', '/contacts');
}

if ($route === '/transfer' && $method === 'GET') {
    View::render('transfer', [
        'title' => 'Traspaso entre carteras',
        'balance' => $balance,
        'maximumAmountCents' => (int) round(max(0.0, $balance) * 100),
        'clients' => $repository->destinationClients(Auth::clientId()),
        'canTransfer' => $repository->canInitiateTransfers(Auth::clientId()),
    ]);
    exit;
}

if ($route === '/transfer' && $method === 'POST') {
    postAction(static function (): void {
        (new TransferService())->execute(
            Auth::clientId(),
            (int) ($_POST['destination'] ?? 0),
            Auth::id(),
            Validation::money($_POST['amount'] ?? ''),
            Validation::text($_POST['detail'] ?? '', 'Detalle', 500, false),
        );
    }, 'Traspaso realizado correctamente.', '/transfer');
}

if ($route === '/withdraw' && $method === 'GET') {
    View::render('withdraw', [
        'title' => 'Nuevo retiro SPEI', 'balance' => $balance, 'contacts' => $repository->contacts(Auth::id()),
        'maximumAmountCents' => SpeiWithdrawalLimit::maximumInputCents($balance),
        'speiMode' => Env::get('SPEI_MODE', 'disabled'),
        'operationToken' => OperationToken::issue('withdraw'),
    ]);
    exit;
}

if ($route === '/bank/resolve' && $method === 'POST') {
    try {
        Csrf::verify();
        $account = Validation::account($_POST['account'] ?? '');
        $bank = (new BankResolver($repository))->resolve($account);
        Http::json(['ok' => true, 'bank' => $bank]);
    } catch (Throwable $exception) {
        Http::json(['ok' => false, 'message' => operationError($exception, 'No se pudo consultar el banco.')], $exception instanceof PDOException ? 503 : 422);
    }
}

if ($route === '/withdraw' && $method === 'POST') {
    postAction(static function () use ($repository): void {
        $operation = $_POST['operation'] ?? '';
        $reference = OperationToken::reference('withdraw', $operation);
        $account = Validation::account($_POST['account'] ?? '');
        $amount = SpeiWithdrawalLimit::amount($_POST['amount'] ?? '');
        $bank = (new BankResolver($repository))->resolve($account);
        (new WithdrawalService($repository))->execute(Auth::id(), Auth::clientId(), [
            'name' => Validation::text($_POST['name'] ?? '', 'Beneficiario', 40),
            'account' => $account,
            'amount' => $amount,
            'concept' => WithdrawalConcept::normalize($_POST['concept'] ?? ''),
            'email' => Validation::email($_POST['email'] ?? ''),
            'phone' => Validation::text($_POST['phone'] ?? '', 'Teléfono', 20, false),
            'bank' => $bank['code'],
            'totp' => Validation::text($_POST['totp'] ?? '', 'Código 2FA', 6),
            'reference' => $reference,
        ]);
        OperationToken::complete('withdraw', $operation);
    }, 'Retiro registrado correctamente.', '/receipts');
}

if ($route === '/batch' && $method === 'GET') {
    View::render('batch', [
        'title' => 'Retiro por plantilla',
        'balance' => $balance,
        'speiMode' => Env::get('SPEI_MODE', 'disabled'),
    ]);
    exit;
}

if ($route === '/batch/template' && $method === 'GET') {
    $template = BANCA_ROOT . '/public/assets/plantilla.xls';
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="plantilla.xls"');
    header('Content-Length: ' . filesize($template));
    readfile($template);
    exit;
}

if ($route === '/batch/preview' && $method === 'POST') {
    try {
        Csrf::verify();
        $result = (new BatchTemplateService(new BankResolver($repository)))->parseUpload($_FILES['file'] ?? [], $balance);
        $canAuthorize = $result['valid'] && Env::get('SPEI_MODE', 'disabled') === 'local_queue';
        $operation = $canAuthorize ? OperationToken::issue('batch', BatchTemplateService::fingerprint($result['rows'])) : null;
        Http::json([
            'ok' => true,
            'valid' => $result['valid'],
            'operation' => $operation,
            'sufficientBalance' => $result['sufficient_balance'],
            'rows' => array_map([BatchTemplateService::class, 'publicRow'], $result['rows']),
            'summary' => [
                'count' => $result['count'],
                'total' => $result['total'],
                'balance' => $balance,
                'after' => round($balance - $result['total'], 2),
            ],
        ]);
    } catch (Throwable $exception) {
        Http::json(['ok' => false, 'message' => operationError($exception, 'No se pudo validar la plantilla.')], $exception instanceof PDOException ? 503 : 422);
    }
}

if ($route === '/batch' && $method === 'POST') {
    try {
        Csrf::verify();
        $alternateEmail = $_POST['email_alterno'] ?? '';
        if (!is_string($alternateEmail)) {
            throw new InvalidArgumentException('El correo alterno no tiene un formato válido.');
        }
        $alternateEmail = Validation::email(Validation::text($alternateEmail, 'Correo alterno', 200, false));
        $operation = $_POST['operation'] ?? '';
        $parsed = (new BatchTemplateService(new BankResolver($repository)))->parseUpload(
            $_FILES['file'] ?? [],
        );
        if (!$parsed['valid']) {
            $errors = array_values(array_filter($parsed['rows'], static fn (array $row): bool => !$row['valid']));
            $first = $errors[0] ?? ['row' => '?', 'error' => 'Error desconocido'];
            throw new RuntimeException("Corrige la fila {$first['row']}: {$first['error']}");
        }
        $fingerprint = BatchTemplateService::fingerprint($parsed['rows']);
        $rows = [];
        foreach ($parsed['rows'] as $index => $row) {
            $row['email'] = $alternateEmail;
            $rows[] = $row + ['reference' => OperationToken::reference('batch', $operation, $index + 1, $fingerprint)];
        }
        $totp = Validation::text($_POST['totp'] ?? '', 'Código 2FA', 6);
        (new WithdrawalService($repository))->executeBatch(Auth::id(), Auth::clientId(), $totp, $rows);
        // Mantiene los folios estables si se pierde la respuesta después del commit.
        Flash::set('success', 'La plantilla quedó registrada y pendiente de envío SPEI.');
        Http::json(['ok' => true, 'redirect' => Http::url('/receipts')]);
    } catch (Throwable $exception) {
        $message = operationError($exception, 'No se pudo registrar la plantilla. Vuelve a intentar con el mismo archivo.');
        Http::json(['ok' => false, 'message' => $message], $exception instanceof PDOException ? 503 : 422);
    }
}

if ($route === '/security/password' && $method === 'POST') {
    postAction(static function () use ($repository, $sessionAccount): void {
        $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        if (!(new AuthService($repository))->verifyCurrentPassword($sessionAccount, $current)) {
            throw new RuntimeException('La contraseña actual no es correcta.');
        }
        if (strlen($new) > 72 || str_contains($new, "\0")) {
            throw new RuntimeException('La contraseña nueva excede el tamaño permitido o contiene caracteres inválidos.');
        }
        if (strlen($new) < 12 || !preg_match('/[A-Z]/', $new) || !preg_match('/[a-z]/', $new) || !preg_match('/\d/', $new)) {
            throw new RuntimeException('La nueva contraseña debe tener al menos 12 caracteres, mayúscula, minúscula y número.');
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        if (!$repository->replacePassword(Auth::id(), $hash, $sessionAccount['password'])) {
            throw new RuntimeException('La contraseña cambió durante esta operación. Vuelve a iniciar sesión.');
        }
        $sessionAccount['password'] = $hash;
        Auth::refreshCredentials($sessionAccount);
    }, 'Contraseña actualizada.', '/security');
}

http_response_code(404);
View::render('not-found', ['title' => 'Página no encontrada']);
