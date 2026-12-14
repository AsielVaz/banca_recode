<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Auth;
use Banca\Core\Csrf;
use Banca\Core\Http;
use Banca\Repository\BankingRepository;
use Banca\Repository\PasskeyRepository;
use lbuchs\WebAuthn\WebAuthnException;
use PDO;
use RuntimeException;
use Throwable;

final class WebAuthnController
{
    private const MAX_BODY_BYTES = 131072;
    private readonly WebAuthnRateLimiter $limiter;

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config,
        private readonly BankingRepository $users,
        private readonly PasskeyRepository $passkeys,
        private readonly WebAuthnService $service,
    ) {
        $this->limiter = new WebAuthnRateLimiter($pdo, (int) $config['max_options_per_minute']);
    }

    public function handle(string $action): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respond(['ok' => false, 'message' => 'Método no permitido.'], 405);
        }
        if (strlen($action) > 32) {
            $this->respond(['ok' => false, 'message' => 'Operación WebAuthn no disponible.'], 404);
        }
        $payload = [];
        $ip = mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 100);
        try {
            if (!$this->service->isEnabled()) {
                throw new RuntimeException('El acceso con Passkey no está habilitado.');
            }
            $this->assertSecureRequest();
            $payload = $this->payload();
            try {
                self::assertCsrf($payload);
            } catch (RuntimeException $exception) {
                $this->respond(['ok' => false, 'message' => $exception->getMessage()], 403);
            }
            switch ($action) {
                case 'login-options':
                    $identity = is_string($payload['identity'] ?? null) ? mb_substr(trim($payload['identity']), 0, 254) : '';
                    $this->limiter->assertAvailable($action, $ip, $identity);
                    $this->limiter->hit($action, $ip, $identity);
                    $user = $identity !== '' ? $this->users->userByIdentifier($identity) : false;
                    if ($identity !== '' && $user === false) {
                        $this->failureDelay();
                        throw new RuntimeException('No hay una Passkey disponible para esa cuenta.');
                    }
                    $this->respond(['ok' => true, 'options' => $this->service->loginOptions($user !== false ? $user : null)]);

                case 'login-verify':
                    $this->limiter->assertAvailable($action, $ip);
                    $this->limiter->hit($action, $ip);
                    $result = $this->service->verifyLogin($payload);
                    $user = $this->users->userById((int) $result['user_id']);
                    $account = $user === false ? false : $this->users->activeSessionAccount((int) $user['id']);
                    if ($account === false || (int) $account['cliente'] !== (int) $user['cliente']) {
                        throw new RuntimeException('La cuenta asociada ya no puede iniciar sesión.');
                    }
                    $user['_auth_method'] = 'passkey';
                    Auth::login($user);
                    $this->users->logLogin((string) $user['email'], true);
                    $this->respond(['ok' => true, 'redirect' => Http::url('/')]);

                case 'register-options':
                    $this->requireCurrentSession();
                    Auth::requireRecentAuthentication((int) $this->config['recent_auth_seconds']);
                    $user = $this->currentUserRecord();
                    $this->respond(['ok' => true, 'options' => $this->service->registrationOptions($user)]);

                case 'register-verify':
                    $this->requireCurrentSession();
                    Auth::requireRecentAuthentication((int) $this->config['recent_auth_seconds']);
                    $result = $this->service->verifyRegistration($payload, $this->currentUserRecord());
                    $this->respond(['ok' => true, 'data' => $result]);

                case 'rename':
                    $this->requireCurrentSession();
                    if (!$this->passkeys->rename((int) ($payload['credential_id'] ?? 0), Auth::id(), (string) ($payload['name'] ?? ''))) {
                        throw new RuntimeException('La Passkey no existe o no pertenece a tu cuenta.');
                    }
                    $this->respond(['ok' => true, 'message' => 'Nombre actualizado.']);

                case 'delete':
                    $this->requireCurrentSession();
                    Auth::requireRecentAuthentication((int) $this->config['recent_auth_seconds']);
                    if (!$this->passkeys->delete((int) ($payload['credential_id'] ?? 0), Auth::id())) {
                        throw new RuntimeException('La Passkey no existe o no pertenece a tu cuenta.');
                    }
                    $this->respond(['ok' => true, 'message' => 'Passkey eliminada.']);

                default:
                    $this->respond(['ok' => false, 'message' => 'Operación WebAuthn no disponible.'], 404);
            }
        } catch (WebAuthnException $exception) {
            $this->auditFailure($action, $payload, $exception);
            $this->failureDelay();
            $this->respond(['ok' => false, 'message' => 'No fue posible verificar la Passkey. Solicita una nueva comprobación.'], 422);
        } catch (PDOException $exception) {
            $this->auditFailure($action, $payload, $exception);
            $this->respond(['ok' => false, 'message' => 'No fue posible completar la operación con la Passkey.'], 503);
        } catch (RuntimeException $exception) {
            $this->auditFailure($action, $payload, $exception);
            $this->failureDelay();
            $status = str_contains(mb_strtolower($exception->getMessage()), 'demasiad') ? 429 : 422;
            $this->respond(['ok' => false, 'message' => $exception->getMessage()], $status);
        } catch (Throwable $exception) {
            $this->auditFailure($action, $payload, $exception);
            $this->failureDelay();
            $this->respond(['ok' => false, 'message' => 'No fue posible completar la operación con la Passkey.'], 500);
        }
    }

    /** @param array<string, mixed> $payload */
    public static function assertCsrf(array $payload): void
    {
        $sent = $payload['csrf_token'] ?? '';
        if (!is_string($sent) || $sent === '' || !hash_equals(Csrf::token(), $sent)) {
            throw new RuntimeException('La sesión del formulario venció. Recarga la página.');
        }
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        if (trim(explode(';', $contentType, 2)[0]) !== 'application/json') {
            $this->respond(['ok' => false, 'message' => 'Formato de solicitud no permitido.'], 415);
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY_BYTES) {
            $this->respond(['ok' => false, 'message' => 'La solicitud excede el tamaño permitido.'], 413);
        }
        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if ($raw !== false && strlen($raw) > self::MAX_BODY_BYTES) {
            $this->respond(['ok' => false, 'message' => 'La solicitud excede el tamaño permitido.'], 413);
        }
        $decoded = json_decode($raw === false ? '' : $raw, true, 32);
        if (!is_array($decoded)) {
            $this->respond(['ok' => false, 'message' => 'La solicitud no es válida.'], 400);
        }
        return $decoded;
    }

    private function requireCurrentSession(): void
    {
        if (!Auth::check()) {
            throw new RuntimeException('Debes iniciar sesión para administrar Passkeys.');
        }
        $account = $this->users->activeSessionAccount(Auth::id());
        if (!Auth::matchesAccount($account)) {
            Auth::logout();
            throw new RuntimeException('Vuelve a iniciar sesión para administrar Passkeys.');
        }
        if (trim((string) $account['2fa']) === '') {
            $this->respond(['ok' => false, 'message' => 'Configura el 2FA para administrar Passkeys.'], 403);
        }
    }

    /** @return array<string, mixed> */
    private function currentUserRecord(): array
    {
        $user = $this->users->userById(Auth::id());
        if ($user === false) {
            throw new RuntimeException('La cuenta autenticada ya no está disponible.');
        }
        return $user;
    }

    /** @param array<string, mixed> $payload */
    private function auditFailure(string $action, array $payload, Throwable $exception): void
    {
        $clientData = [];
        $encoded = $payload['response']['clientDataJSON'] ?? '';
        if (is_string($encoded) && strlen($encoded) <= 8192 && preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) === 1) {
            try {
                $parsed = json_decode(WebAuthnService::base64UrlDecode($encoded), true);
                $clientData = is_array($parsed) ? $parsed : [];
            } catch (Throwable) {
                $clientData = [];
            }
        }
        $context = [
            'event' => 'webauthn_failure',
            'action' => $action,
            'expected_origin' => (string) $this->config['origin'],
            'received_origin' => mb_substr((string) ($clientData['origin'] ?? ''), 0, 200),
            'rp_id' => (string) $this->config['rp_id'],
            'exception_class' => $exception::class,
        ];
        try {
            $statement = $this->pdo->prepare("INSERT INTO logsesiones (usuario,agent,ip,hora_i,fecha,tipo,activa) VALUES (:user,:agent,:ip,CURTIME(),CURDATE(),'WA Error','no')");
            $statement->execute([
                'user' => (string) (Auth::user()['email'] ?? 'publico'),
                'agent' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 100),
            ]);
        } catch (PDOException) {
            error_log('Banca 14: no fue posible registrar un evento WebAuthn.');
        }
    }

    /** @param array<string, mixed> $data */
    private function respond(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    private function failureDelay(): void
    {
        usleep(random_int(75_000, 225_000));
    }

    private function assertSecureRequest(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin !== null && !hash_equals((string) $this->config['origin'], (string) $origin)) {
            $this->respond(['ok' => false, 'message' => 'El origen de la solicitud no corresponde a esta banca.'], 403);
        }
        $host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return;
        }
        $forwarded = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
        $secure = strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on'
            || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https'
            || $forwarded === 'https';
        if (!$secure) {
            throw new RuntimeException('WebAuthn requiere una conexión HTTPS.');
        }
    }
}
