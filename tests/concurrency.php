<?php
declare(strict_types=1);

use Banca\Core\Env;
use Banca\Service\SpeiWithdrawalLimit;
use Banca\Service\StpCepReconciliation;

require dirname(__DIR__) . '/src/bootstrap.php';

$connect = static function (): PDO {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        Env::get('DB_HOST', '127.0.0.1'),
        Env::get('DB_PORT', '3306'),
        Env::get('DB_DATABASE', ''),
        Env::get('DB_CHARSET', 'utf8mb4'),
    );
    return new PDO($dsn, Env::get('DB_USERNAME', ''), Env::get('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
};

$first = $connect();
$second = $connect();
$clientA = 'b14:test:client:' . bin2hex(random_bytes(8));
$clientB = 'b14:test:client:' . bin2hex(random_bytes(8));

$getLock = static function (PDO $pdo, string $name, int $timeout): int {
    $statement = $pdo->prepare('SELECT GET_LOCK(:name, :timeout)');
    $statement->bindValue('name', $name);
    $statement->bindValue('timeout', $timeout, PDO::PARAM_INT);
    $statement->execute();
    return (int) $statement->fetchColumn();
};
$release = static function (PDO $pdo, string $name): void {
    $statement = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
    $statement->execute(['name' => $name]);
};

try {
    if ($getLock($first, $clientA, 0) !== 1) {
        throw new RuntimeException('No fue posible adquirir el bloqueo del primer cliente.');
    }
    if ($getLock($second, $clientB, 0) !== 1) {
        throw new RuntimeException('Un cliente distinto quedó bloqueado incorrectamente.');
    }
    if ($getLock($second, $clientA, 0) !== 0) {
        throw new RuntimeException('Dos conexiones adquirieron simultáneamente el bloqueo del mismo cliente.');
    }
} finally {
    $release($first, $clientA);
    $release($second, $clientB);
}

$limit = new SpeiWithdrawalLimit();
$accountA = '012' . str_pad((string) random_int(0, 999_999_999_999_999), 15, '0', STR_PAD_LEFT);
$accountB = '002' . substr($accountA, 3);
$accountLock = 'b14:individual:' . substr(hash('sha256', $accountA), 0, 48);
$limit->withDestinationLocks($first, [$accountA, $accountA], static function () use ($limit, $second, $accountB, $getLock, $release, $accountLock): void {
    if ($getLock($second, $accountLock, 0) !== 0) {
        $release($second, $accountLock);
        throw new RuntimeException('Dos conexiones pudieron autorizar retiros simultáneos para el mismo destino.');
    }
    $limit->withDestinationLocks($second, [$accountB], static fn (): bool => true);
});
if ($getLock($second, $accountLock, 0) !== 1) {
    throw new RuntimeException('El bloqueo del destino no se liberó después de autorizar el retiro.');
}
$release($second, $accountLock);

try {
    if ($getLock($first, StpCepReconciliation::LOCK_NAME, 0) !== 1) {
        throw new RuntimeException('No se pudo adquirir el bloqueo de prueba para Umbrella.');
    }
    $reconciler = new StpCepReconciliation($second, static function (): never {
        throw new LogicException('Una ejecución solapada llegó a consultar la API.');
    });
    if ($reconciler->run('', 0, true)['estatus'] !== 'omitido') {
        throw new RuntimeException('El cron aceptó una ejecución simultánea.');
    }
} finally {
    $release($first, StpCepReconciliation::LOCK_NAME);
}

echo "Concurrencia correcta: clientes y destinos distintos operan en paralelo. El mismo cliente o destino queda serializado.\n";
