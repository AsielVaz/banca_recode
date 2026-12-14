<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Env;
use Banca\Repository\BankingRepository;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use RuntimeException;
use Throwable;

final class TotpEnrollment
{
    public function __construct(
        private readonly BankingRepository $repository,
        private readonly TotpService $totp = new TotpService(),
    ) {
    }

    public function pendingSecret(): ?string
    {
        $secret = $_SESSION['pending_totp'] ?? null;
        return is_string($secret) && $secret !== '' && (int) ($_SESSION['pending_totp_expires'] ?? 0) > time()
            ? $secret : null;
    }

    public function start(): void
    {
        $_SESSION['pending_totp'] = $this->totp->generateSecret();
        $_SESSION['pending_totp_expires'] = time() + 300;
    }

    public function qrImage(string $secret, string $email): ?string
    {
        try {
            if (!class_exists(QRCode::class)) {
                error_log('Banca 14: falta instalar la dependencia chillerlan/php-qrcode.');
                return null;
            }
            $options = new QROptions();
            $options->outputBase64 = false;
            $svg = (new QRCode($options))->render($this->totp->uri($secret, $email));
            return 'data:image/svg+xml;base64,' . base64_encode($svg);
        } catch (Throwable $exception) {
            error_log('Banca 14: no fue posible generar el QR de 2FA (' . $exception::class . ').');
            return null;
        }
    }

    /** @param array<string, mixed> $account */
    public function activate(array $account, string $password, string $code): string
    {
        $secret = $this->pendingSecret();
        if ($secret === null) {
            throw new RuntimeException('El código QR venció. Escanea el nuevo código e inténtalo de nuevo.');
        }
        $userId = (int) $account['id'];
        if ($this->repository->failedTotpEnrollments($userId) >= 6) {
            throw new RuntimeException('Demasiados intentos de configuración. Espera unos minutos antes de volver a intentar.');
        }
        if ($password === '' || strlen($password) > 4096 || str_contains($password, "\0")
            || !(new AuthService($this->repository))->verifyCurrentPassword($account, $password)
            || preg_match('/\A[0-9]{6}\z/', $code) !== 1 || !$this->totp->verify($secret, $code)) {
            $this->repository->logFailedTotpEnrollment($userId);
            throw new RuntimeException('Revisa la contraseña y el código de tu aplicación de autenticación.');
        }
        if (!$this->repository->replaceTotp($account, $secret)) {
            throw new RuntimeException('Los datos de acceso cambiaron. Vuelve a iniciar sesión.');
        }
        unset($_SESSION['pending_totp'], $_SESSION['pending_totp_expires']);
        return $secret;
    }

    public function notify(string $email): bool
    {
        $from = (string) Env::get('SECURITY_MAIL_FROM', 'no-reply@sistema14.com');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            error_log('Banca 14: dirección inválida para la notificación de activación de 2FA.');
            return false;
        }
        try {
            $sent = @mail(
                $email,
                'Banca 14 - Confirmacion de activacion de 2FA',
                "La autenticación de dos factores se configuró correctamente en tu cuenta de Banca 14.\n\n"
                . 'Si no reconoces esta actividad, contacta a soporte de Sistema 14.',
                ['From' => $from, 'MIME-Version' => '1.0', 'Content-Type' => 'text/plain; charset=UTF-8'],
            );
            if ($sent) {
                return true;
            }
        } catch (Throwable $exception) {
            error_log('Banca 14: error del transporte de correo para 2FA (' . $exception::class . ').');
            return false;
        }
        error_log('Banca 14: el transporte de correo no aceptó la notificación de activación de 2FA.');
        return false;
    }
}
