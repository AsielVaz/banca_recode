<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Repository\BankingRepository;
use DateTimeImmutable;
use PDO;
use Throwable;

final class MobileLoginService
{
    private const BLOCKED = 'Inicio de sesion bloqueado por 1 hora debido a exceso de intentos fallidos.';
    private const ENROLL_TOTP = 'Configura el 2FA en banca.sistema14.com para acceder desde la app.';
    private const INVALID_CREDENTIALS = [
        'estatus' => 'Error',
        'metodo' => 'login14',
        'mensaje' => 'Usuario o contraseña incorrectos.',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly MobileTokenCodec $tokens,
    ) {
    }

    /** @return array<string,string> */
    public function login(string $email, string $password, string|int $code, ?string $deviceToken): array
    {
        $submittedEmail = trim($email);
        $email = mb_strtolower($submittedEmail);
        if (is_int($code)) {
            $code = $code >= 0 && $code <= 999999 ? sprintf('%06d', $code) : '';
        }
        // El campo email histórico también contiene identificadores internos.
        if ($email === '' || strlen($email) > 100 || preg_match('/[\x00-\x1f\x7f]/', $email) === 1
            || $password === '' || strlen($password) > 4096) {
            return self::INVALID_CREDENTIALS;
        }
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 2)');
        $lockName = 'b14:mobile:' . substr(hash('sha256', $email), 0, 40);
        $lock->execute(['name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            return [
                'estatus' => self::BLOCKED,
                'metodo' => 'login14',
                'mensaje' => 'Ya se está procesando un intento de inicio de sesión. Espera unos segundos y vuelve a intentar.',
            ];
        }

        try {
            $repository = new BankingRepository($this->pdo);
            $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100);
            if ($repository->failedLogins($email, $ip) >= 6) {
                return [
                    'estatus' => self::BLOCKED,
                    'metodo' => 'login14',
                    'mensaje' => 'Inicio de sesión bloqueado por demasiados intentos fallidos. Espera una hora antes de volver a intentar.',
                ];
            }
            $user = $repository->userByEmail($email);
            if ($user === false || (
                !(new AuthService($repository))->verifyCurrentPassword($user, $password)
                && !self::matchesLegacyMobileHash((string) $user['password'], $submittedEmail, $password)
            )) {
                $repository->logLogin($email, false);
                return self::INVALID_CREDENTIALS;
            }
            $account = $repository->activeSessionAccount((int) $user['id']);
            if ($account === false || (int) $account['cliente'] !== (int) $user['cliente'] || $account['password'] !== $user['password']) {
                $repository->logLogin($email, false);
                return self::INVALID_CREDENTIALS;
            }
            $secret = trim((string) ($account['2fa'] ?? ''));
            if ($secret === '') {
                return ['estatus' => 'Error', 'metodo' => 'login14', 'mensaje' => self::ENROLL_TOTP];
            }
            if (preg_match('/\A[0-9]{6}\z/', $code) !== 1 || !(new TotpService())->verify($secret, $code, 3)) {
                $repository->logLogin($email, false);
                return [
                    'estatus' => '2FA no valido',
                    'metodo' => 'login14',
                    'mensaje' => 'El código 2FA es incorrecto o ha vencido. Ingresa el código actual de tu aplicación de autenticación.',
                ];
            }
            $userId = (int) $account['id'];
            $clientId = (int) $account['cliente'];
            $date = date('Y-m-d');
            $answer = [
                'estatus' => 'exito',
                'metodo' => 'login14',
                'mensaje' => 'Login correcto.',
                'token' => $this->tokens->encode((string) $userId),
                'tokenApp' => $this->tokens->encode($userId . ',' . $clientId . ',' . $date),
            ];
            $this->pdo->beginTransaction();
            try {
                $current = $this->pdo->prepare('SELECT u.id FROM usuarios u JOIN clientes c ON c.id = u.cliente
                    WHERE u.id = :user AND c.id = :client AND c.activo = 1
                    AND BINARY u.password <=> :password AND BINARY u.`2fa` <=> :totp FOR UPDATE');
                $current->execute([
                    'user' => $userId, 'client' => $clientId, 'password' => $account['password'], 'totp' => $account['2fa'],
                ]);
                if ($current->fetchColumn() === false) {
                    $this->pdo->rollBack();
                    return self::INVALID_CREDENTIALS;
                }
                if ($deviceToken !== null && strlen($deviceToken) <= 4096) {
                    $device = $this->pdo->prepare('UPDATE clientes SET apple_token = :token WHERE id = :id AND activo = 1');
                    $device->execute(['token' => $deviceToken, 'id' => $clientId]);
                }
                $repository->logLogin($email, true);
                $this->recordIssuedToken($answer['tokenApp'], $date, $secret);
                $this->pdo->commit();
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
            return $answer;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
        }
    }

    private static function matchesLegacyMobileHash(string $storedHash, string $email, string $password): bool
    {
        if (preg_match('/\A[0-9a-f]{40}\z/', $storedHash) !== 1) {
            return false;
        }
        // adminLoginApp.php calculaba el hash sobre los valores escapados por MySQL.
        $salted = strtr($email . $password, [
            "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z',
            "\\" => "\\\\", "'" => "\\'", '"' => '\\"',
        ]);
        return hash_equals($storedHash, sha1(md5(sha1($salted))));
    }

    /** @return array<string,string> */
    public function renew(string $token, ?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $date = $today->format('Y-m-d');
        $session = $this->validateToken($token, $today);
        if ($session['account'] === null) {
            return [
                'estatus' => 'Error',
                'metodo' => 'login14',
                'mensaje' => $session['expired']
                    ? 'Token vencido, inicie sesión de nuevo con su usuario, contraseña y código 2FA.'
                    : 'No se pudo validar el acceso biométrico. Inicia sesión con tu usuario, contraseña y código 2FA para activarlo de nuevo.',
            ];
        }
        $account = $session['account'];
        $renewed = $this->tokens->encode($account['id'] . ',' . $account['cliente'] . ',' . $date);
        $this->recordIssuedToken($renewed, $date, trim((string) $account['2fa']));
        return [
            'estatus' => 'exito',
            'metodo' => 'login14',
            'mensaje' => 'Bienvenido de nuevo',
            'tokenApp' => $renewed,
        ];
    }

    /** @return array<string,mixed>|null */
    public function authenticateToken(string $token): ?array
    {
        return $this->validateToken($token, new DateTimeImmutable('today'))['account'];
    }

    /** @return array{account:array<string,mixed>|null,expired:bool} */
    private function validateToken(string $token, DateTimeImmutable $today): array
    {
        $date = $today->format('Y-m-d');
        $decoded = $this->tokens->decode($token);
        $error = ['account' => null, 'expired' => false];
        if ($decoded === null || preg_match('/\A([1-9][0-9]{0,9}),([1-9][0-9]{0,9}),(\d{4}-\d{2}-\d{2})\z/', $decoded, $parts) !== 1) {
            return $error;
        }
        [, $userId, $clientId, $issued] = $parts;
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $issued);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $issued || $issued > $date) {
            return $error;
        }
        $expirationMonth = $parsedDate->modify('first day of +2 months');
        $expirationDay = min((int) $parsedDate->format('j'), (int) $expirationMonth->format('t'));
        $expiration = sprintf('%s-%02d', $expirationMonth->format('Y-m'), $expirationDay);
        if ($date > $expiration) {
            return ['account' => null, 'expired' => true];
        }
        $account = (new BankingRepository($this->pdo))->activeSessionAccount((int) $userId);
        if ($account === false || (int) $account['cliente'] !== (int) $clientId) {
            return $error;
        }
        $secret = trim((string) ($account['2fa'] ?? ''));
        if ($secret === '') {
            return $error;
        }
        $registered = $this->pdo->prepare('SELECT 1 FROM mobile_token_registry
            WHERE token_hash = UNHEX(:hash) AND issued_on = :issued');
        $registered->execute(['hash' => $this->tokenFingerprint($token, $secret), 'issued' => $issued]);
        if ($registered->fetchColumn() === false) {
            return $error;
        }
        return ['account' => $account, 'expired' => false];
    }

    private function recordIssuedToken(string $token, string $date, string $secret): void
    {
        $insert = $this->pdo->prepare('INSERT INTO mobile_token_registry (token_hash, issued_on)
            VALUES (UNHEX(:hash), :issued)');
        $insert->execute(['hash' => $this->tokenFingerprint($token, $secret), 'issued' => $date]);
    }

    private function tokenFingerprint(string $token, string $secret): string
    {
        // Tokens are already encoded or validated by the codec before reaching this method.
        return hash_hmac('sha256', base64_decode(str_replace(' ', '+', $token), true), $secret);
    }
}
