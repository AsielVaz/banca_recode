<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Service\SpeiWithdrawalLimit;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
$migration = file_get_contents(dirname(__DIR__) . '/database/spei_individual_withdrawal_limits.sql');
$pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $migration));
$limit = new SpeiWithdrawalLimit();
$account = '012000000000000000';
$day = '2026-12-14';
$reserve = static function (int $client, string $reference, float $amount, string $date = '2026-12-14', ?string $destination = null) use ($pdo, $limit, $account): void {
    $destination ??= $account;
    $limit->withDestinationLocks($pdo, [$destination], static function () use ($limit, $pdo, $client, $reference, $amount, $date, $destination): void {
        $limit->reserve($pdo, $client, $reference, $destination, $amount, $date);
    });
};
$rejects = static function (callable $call, string $expected): void {
    try {
        $call();
    } catch (RuntimeException $exception) {
        if (str_contains($exception->getMessage(), $expected)) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException('Se aceptó una operación que debía ser rechazada.');
};

$rejects(static fn () => SpeiWithdrawalLimit::amount('50,000.01'), '$50,000.00');
if (SpeiWithdrawalLimit::maximumInputCents(60000.00) !== 5000000
    || SpeiWithdrawalLimit::maximumInputCents(12345.67) !== 1234567
    || SpeiWithdrawalLimit::maximumInputCents(-0.01) !== 0) {
    throw new RuntimeException('El máximo del formulario no corresponde al menor valor entre el saldo y el tope SPEI.');
}
$reserve(1, '10HUM0123456789ABCDE', 50_000.00);
$reserve(1, '10HUM0123456789ABCDE', 50_000.00);
$rejects(static fn () => $reserve(2, '10HUM0123456789ABCDF', 30_000.01), '$80,000.00');
$reserve(2, '10HUM0123456789ABCDF', 30_000.00);
$rejects(static fn () => $reserve(3, '10HUM0123456789ABCDA', 0.01), '$80,000.00');
$rejects(static fn () => $reserve(1, '10HUM0123456789ABCDE', 50_000.00, '2026-12-15'), 'conciliación');
$reserve(3, '10HUM0123456789ABCDA', 50_000.00, '2026-12-15');
$reserve(3, '10HUM0123456789ABCDB', 50_000.00, $day, '012000000000000001');

$pdo->beginTransaction();
try {
    $reserve(3, '10HUM0123456789ABCDC', 30_000.00, $day, '012000000000000001');
} finally {
    $pdo->rollBack();
}
$reserve(3, '10HUM0123456789ABCDD', 30_000.00, $day, '012000000000000001');

echo "Límites SPEI correctos: centavos, distintos orígenes, destinos, cambio de día, reintentos y rollback.\n";
