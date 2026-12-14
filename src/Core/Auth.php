<?php
declare(strict_types=1);

namespace Banca\Core;

use RuntimeException;

final class Auth
{
    /** @return array<string, mixed>|null */
    public static function user(): ?array
    {
        return isset($_SESSION['auth']) && is_array($_SESSION['auth']) ? $_SESSION['auth'] : null;
    }

    public static function id(): int
    {
        return (int) (self::user()['id'] ?? 0);
    }

    public static function clientId(): int
    {
        return (int) (self::user()['client_id'] ?? 0);
    }

    public static function check(): bool
    {
        $user = self::user();
        if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0 || (int) ($user['client_id'] ?? 0) <= 0) {
            return false;
        }

        $now = time();
        $authenticatedAt = (int) ($user['authenticated_at'] ?? 0);
        $lastActivity = (int) ($user['last_activity'] ?? 0);
        $idleTimeout = max(300, (int) Env::get('SESSION_IDLE_TIMEOUT', '1800'));
        $absoluteTimeout = max($idleTimeout, (int) Env::get('SESSION_ABSOLUTE_TIMEOUT', '7200'));
        if ($authenticatedAt <= 0 || $authenticatedAt > $now || $lastActivity < $authenticatedAt || $lastActivity > $now
            || $now - $lastActivity > $idleTimeout
            || $now - $authenticatedAt > $absoluteTimeout) {
            self::reset();
            return false;
        }

        $_SESSION['auth']['last_activity'] = $now;
        return true;
    }

    public static function requireUser(): void
    {
        if (!self::check()) {
            Http::redirect('/login');
        }
    }

    /** @param array<string, mixed> $user */
    public static function login(array $user): void
    {
        self::reset();
        $now = time();
        $_SESSION['auth'] = [
            'id' => (int) $user['id'],
            'client_id' => (int) $user['cliente'],
            'email' => (string) $user['email'],
            'name' => trim(implode(' ', array_filter([$user['nombre'] ?? '', $user['appat'] ?? '', $user['apmat'] ?? '']))),
            'type' => (string) ($user['tipo'] ?? ''),
            'method' => (string) ($user['_auth_method'] ?? 'password'),
            'authenticated_at' => $now,
            'last_activity' => $now,
            'credentials' => self::credentialFingerprint($user),
        ];
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    /** @param array<string,mixed>|false $account */
    public static function matchesAccount(array|false $account): bool
    {
        $fingerprint = self::user()['credentials'] ?? '';
        return $account !== false && (int) $account['id'] === self::id()
            && (int) $account['cliente'] === self::clientId()
            && is_string($fingerprint) && hash_equals($fingerprint, self::credentialFingerprint($account));
    }

    public static function requireRecentAuthentication(int $seconds): void
    {
        $time = (int) (self::user()['authenticated_at'] ?? 0);
        if ($time <= 0 || $time > time() || time() - $time > $seconds) {
            throw new RuntimeException('Por seguridad, vuelve a iniciar sesión antes de cambiar tus métodos de acceso.');
        }
    }

    /** @param array<string,mixed> $account */
    public static function refreshCredentials(array $account): void
    {
        $user = self::user();
        self::reset();
        $user['credentials'] = self::credentialFingerprint($account);
        $_SESSION['auth'] = $user;
    }

    /** @param array<string,mixed> $account */
    private static function credentialFingerprint(array $account): string
    {
        $values = [(string) ($account['password'] ?? ''), (string) ($account['2fa'] ?? '')];
        return hash_hmac('sha256', serialize($values), (string) Env::get('APP_KEY', ''));
    }

    private static function reset(): void
    {
        $_SESSION = [];
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('No fue posible renovar la sesión.');
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
    }
}

