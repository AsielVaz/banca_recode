<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Service\MobileLoginService;
use Banca\Service\MobileTokenCodec;
use Banca\Service\TotpService;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
// Las tablas temporales se usan sólo en esta conexión y no modifican cuentas reales.
$pdo->exec('CREATE TEMPORARY TABLE usuarios (id INT PRIMARY KEY, nombre VARCHAR(50), appat VARCHAR(50),
    apmat VARCHAR(50), email VARCHAR(100), password VARCHAR(255), usuario VARCHAR(100), tipo VARCHAR(30),
    cliente INT, `2fa` VARCHAR(50)) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE clientes (id INT PRIMARY KEY, activo INT, apple_token TEXT) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE logsesiones (usuario VARCHAR(100), agent TEXT, ip VARCHAR(100),
    hora_i TIME, fecha DATE, tipo VARCHAR(30), activa VARCHAR(3)) ENGINE=InnoDB');
$registrySql = file_get_contents(dirname(__DIR__) . '/database/mobile_token_registry.sql');
$pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $registrySql));
$pdo->exec("INSERT INTO clientes VALUES (20,1,'anterior'),(21,1,'anterior')");

$secret = (new TotpService())->generateSecret();
$password = 'Password-de-prueba-14';
$email = 'mobile@example.test';
$insert = $pdo->prepare("INSERT INTO usuarios VALUES (:id,'Móvil','De','Prueba',:email,:password,'mobile','cliente',:client,:secret)");
$insert->execute(['id' => 1, 'email' => $email, 'password' => password_hash($password, PASSWORD_DEFAULT), 'client' => 20, 'secret' => $secret]);
$legacyEmail = 'legacy@example.test';
$insert->execute(['id' => 2, 'email' => $legacyEmail, 'password' => sha1(md5(sha1($legacyEmail . $password))), 'client' => 21, 'secret' => '']);
$escapedEmail = 'legacy-escaped@interno';
$escapedHash = sha1(md5(sha1($escapedEmail . "Prueba\\'Movil14")));
$insert->execute(['id' => 3, 'email' => $escapedEmail, 'password' => $escapedHash, 'client' => 21, 'secret' => $secret]);

$key = 'PruebaMovil-.$=14';
$codec = new MobileTokenCodec($key);
$service = new MobileLoginService($pdo, $codec);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$invalidCredentials = ['estatus' => 'Error', 'metodo' => 'login14', 'mensaje' => 'Usuario o contraseña incorrectos.'];
$assert($service->login($email, 'incorrecta', '', 'no-guardar') === $invalidCredentials, 'La contraseña incorrecta debe devolver un error de credenciales.');
$assert($service->login('desconocido@example.test', $password, '', null) === $invalidCredentials, 'El correo desconocido debe recibir el mismo error.');
$assert($service->login('', '', '', null) === $invalidCredentials, 'Las credenciales vacías deben devolver un error de credenciales.');
$invalidTotp = [
    'estatus' => '2FA no valido',
    'metodo' => 'login14',
    'mensaje' => 'El código 2FA es incorrecto o ha vencido. Ingresa el código actual de tu aplicación de autenticación.',
];
$assert($service->login($email, $password, '', 'no-guardar') === $invalidTotp,
    'No se conservó la respuesta de 2FA inválido.');
$assert($pdo->query('SELECT apple_token FROM clientes WHERE id=20')->fetchColumn() === 'anterior', 'Un acceso no autorizado modificó la notificación.');

$totp = new TotpService();
$totpKey = (new ReflectionMethod($totp, 'base32Decode'))->invoke($totp, $secret);
$code = (new ReflectionMethod($totp, 'code'))->invoke($totp, $totpKey, intdiv(time(), 30));
$login = $service->login($email, $password, $code, 'push-de-prueba');
$assert(is_array($login) && array_keys($login) === ['estatus', 'metodo', 'mensaje', 'token', 'tokenApp']
    && $login['estatus'] === 'exito' && $login['metodo'] === 'login14' && $login['mensaje'] === 'Login correcto.', 'Cambió la respuesta de acceso.');
$today = new DateTimeImmutable('today');
$date = $today->format('Y-m-d');
$assert($codec->decode($login['token']) === '1' && $codec->decode($login['tokenApp']) === "1,20,{$date}", 'Los tokens no contienen los campos esperados.');
$issuedBeforeCheck = (int) $pdo->query('SELECT COUNT(*) FROM mobile_token_registry')->fetchColumn();
$tokenAccount = $service->authenticateToken($login['tokenApp']);
$assert((int) ($tokenAccount['id'] ?? 0) === 1 && (int) ($tokenAccount['cliente'] ?? 0) === 20,
    'La autenticación móvil debe obtener la cartera del token registrado.');
$assert($service->authenticateToken($login['token']) === null
    && $service->authenticateToken($codec->encode("1,20,{$date}")) === null,
    'La autenticación móvil aceptó un token de identidad o sin registro.');
$assert((int) $pdo->query('SELECT COUNT(*) FROM mobile_token_registry')->fetchColumn() === $issuedBeforeCheck,
    'La verificación de acceso no debe emitir nuevos tokens.');
$encoded = base64_decode($login['tokenApp'], true);
$oldKey = hash('sha256', $key, true);
$iv = substr($encoded, 0, 16);
$ciphertext = substr($encoded, 48);
$assert(hash_equals(substr($encoded, 16, 32), hash_hmac('sha256', $iv . $ciphertext, $oldKey, true))
    && openssl_decrypt($ciphertext, 'aes-256-cbc', $oldKey, OPENSSL_RAW_DATA, $iv) === "1,20,{$date}", 'El sobre no es compatible con el lector anterior.');
$assert($pdo->query('SELECT apple_token FROM clientes WHERE id=20')->fetchColumn() === 'push-de-prueba', 'No se conservó el registro del token de notificaciones.');

$numericLogin = $service->login($email, $password, (int) $code, null);
$assert($numericLogin['estatus'] === 'exito', 'El inicio móvil debe verificar códigos 2FA enviados como números.');
$escapedLogin = $service->login($escapedEmail, "Prueba'Movil14", $code, null);
$assert($escapedLogin['estatus'] === 'exito' && $codec->decode($escapedLogin['tokenApp']) === "3,21,{$date}",
    'Un identificador interno con hash histórico debe autenticar con 2FA.');
$assert($pdo->query('SELECT password FROM usuarios WHERE id=3')->fetchColumn() === $escapedHash, 'El inicio móvil cambió el hash existente.');

$legacy = $service->login($legacyEmail, $password, '', null);
$assert(($legacy['estatus'] ?? '') === 'Error' && !isset($legacy['token']) && !isset($legacy['tokenApp'])
    && str_contains($legacy['mensaje'], 'Configura el 2FA'), 'Una cuenta sin 2FA recibió acceso móvil.');
$result = $service->renew($login['tokenApp'], $today);
$assert(array_keys($result) === ['estatus', 'metodo', 'mensaje', 'tokenApp'] && $result['estatus'] === 'exito'
    && $result['mensaje'] === 'Bienvenido de nuevo' && $codec->decode($result['tokenApp']) === "1,20,{$date}", 'La renovación cambió el contrato.');
$assert($service->renew('token-invalido', $today)['estatus'] === 'Error', 'La renovación aceptó un formato inválido.');
$assert($service->renew($login['token'], $today)['estatus'] === 'Error', 'La renovación aceptó el token de identidad.');
$assert($service->renew($result['tokenApp'], $today)['estatus'] === 'exito', 'El token renovado no se registró.');
$monthEndToken = $codec->encode('1,20,2025-12-31');
$register = $pdo->prepare('INSERT INTO mobile_token_registry (token_hash, issued_on) VALUES (UNHEX(:hash), :issued)');
$register->execute([
    'hash' => hash_hmac('sha256', base64_decode($monthEndToken, true), $secret),
    'issued' => '2025-12-31',
]);
$assert($service->renew($monthEndToken, new DateTimeImmutable('2026-02-28'))['estatus'] === 'exito',
    'El token debe ser renovable el último día de un mes de vencimiento más corto.');
$expired = $service->renew($monthEndToken, new DateTimeImmutable('2026-03-01'));
$assert($expired['estatus'] === 'Error' && str_starts_with($expired['mensaje'], 'Token vencido'),
    'El token debe vencer al día siguiente de cumplir dos meses calendario.');
$pdo->exec('UPDATE usuarios SET cliente=21 WHERE id=1');
$assert($service->renew($login['tokenApp'], $today)['estatus'] === 'Error', 'La renovación aceptó una cartera reasignada.');
$pdo->exec('UPDATE usuarios SET cliente=20, `2fa`=NULL WHERE id=1');
$assert($service->renew($login['tokenApp'], $today)['estatus'] === 'Error', 'La renovación aceptó una cuenta sin 2FA.');
$replaceTotp = $pdo->prepare('UPDATE usuarios SET `2fa` = :secret WHERE id=1');
$replaceTotp->execute(['secret' => $totp->generateSecret()]);
$assert($service->renew($login['tokenApp'], $today)['estatus'] === 'Error', 'La renovación aceptó un token de un 2FA reemplazado.');
$replaceTotp->execute(['secret' => $secret]);
$pdo->exec('DELETE FROM mobile_token_registry');
$unregistered = $service->renew($login['tokenApp'], $today->modify('+3 days'));
$assert($unregistered['estatus'] === 'Error' && str_starts_with($unregistered['mensaje'], 'No se pudo validar el acceso biométrico'),
    'Un token reciente sin registro debe pedir un nuevo acceso sin indicar que venció.');

$recordFailure = $pdo->prepare("INSERT INTO logsesiones (usuario, ip, hora_i, fecha, tipo) VALUES (:email,'192.0.2.1',CURTIME(),CURDATE(),'Error')");
for ($i = 0; $i < 6; $i++) {
    $recordFailure->execute(['email' => $email]);
}
$blocked = $service->login($email, $password, $code, null);
$assert($blocked === [
    'estatus' => 'Inicio de sesion bloqueado por 1 hora debido a exceso de intentos fallidos.',
    'metodo' => 'login14',
    'mensaje' => 'Inicio de sesión bloqueado por demasiados intentos fallidos. Espera una hora antes de volver a intentar.',
], 'El bloqueo por reintentos debe incluir un mensaje específico y conservar el estado histórico.');

echo "API móvil correcta: respuestas, 2FA, notificaciones y compatibilidad del token verificadas.\n";
