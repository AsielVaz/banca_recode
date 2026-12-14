<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Validation;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class SpeiWithdrawalLimit
{
    private const MAX_OPERATION_CENTS = 5_000_000;
    private const MAX_DAILY_CENTS = 8_000_000;

    public static function maximumInputCents(float $balance): int
    {
        return (int) round(max(0.0, min($balance, self::MAX_OPERATION_CENTS / 100)) * 100);
    }

    public static function amount(mixed $value): float
    {
        $amount = Validation::money($value);
        if ((int) round($amount * 100) > self::MAX_OPERATION_CENTS) {
            throw new RuntimeException('Cada retiro SPEI puede ser de hasta $50,000.00 MXN.');
        }
        return $amount;
    }

    public static function assertDailyCents(int $cents): void
    {
        if ($cents > self::MAX_DAILY_CENTS) {
            throw new RuntimeException('Los retiros SPEI para este destino excederían el límite diario de $80,000.00 MXN.');
        }
    }

    public static function businessDay(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format('Y-m-d');
    }

    /** @param list<string> $accounts */
    public function withDestinationLocks(PDO $pdo, array $accounts, callable $callback): mixed
    {
        $accounts = array_unique($accounts);
        sort($accounts, SORT_STRING);
        $lock = $pdo->prepare('SELECT GET_LOCK(:name, :timeout)');
        $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $deadline = microtime(true) + 10;
        $held = [];
        try {
            foreach ($accounts as $account) {
                // Conserva el nombre compartido con los retiros de la versión anterior.
                $name = 'b14:individual:' . substr(hash('sha256', $account), 0, 48);
                $lock->bindValue('name', $name);
                $lock->bindValue('timeout', max(0, (int) ceil($deadline - microtime(true))), PDO::PARAM_INT);
                $lock->execute();
                if ((int) $lock->fetchColumn() !== 1) {
                    throw new RuntimeException('Ya se está procesando un retiro para uno de los destinos. Intenta de nuevo en unos segundos.');
                }
                $held[] = $name;
            }
            return $callback();
        } finally {
            foreach (array_reverse($held) as $name) {
                $release->execute(['name' => $name]);
            }
        }
    }

    /** Reserva el monto mientras el llamador conserva el bloqueo del destino. */
    public function reserve(PDO $pdo, int $clientId, string $reference, string $account, float $amount, string $day): void
    {
        $cents = (int) round(self::amount($amount) * 100);
        $key = hash('sha256', $account);
        $lookup = $pdo->prepare('SELECT account_key, amount_cents, withdrawal_day FROM spei_individual_withdrawal_limits
            WHERE client_id = :client AND reference = :reference');
        $lookup->execute(['client' => $clientId, 'reference' => $reference]);
        $previous = $lookup->fetch();
        if ($previous !== false) {
            if ($previous['account_key'] !== $key || (int) $previous['amount_cents'] !== $cents || $previous['withdrawal_day'] !== $day) {
                throw new RuntimeException('Hay un retiro pendiente de conciliación con este folio. Contacta a soporte.');
            }
            return;
        }

        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount_cents), 0) FROM spei_individual_withdrawal_limits
            WHERE account_key = :account AND withdrawal_day = :day');
        $sum->execute(['account' => $key, 'day' => $day]);
        self::assertDailyCents((int) $sum->fetchColumn() + $cents);

        $insert = $pdo->prepare('INSERT INTO spei_individual_withdrawal_limits (client_id, reference, account_key, amount_cents, withdrawal_day)
            VALUES (:client, :reference, :account, :amount, :day)');
        $insert->execute(['client' => $clientId, 'reference' => $reference, 'account' => $key, 'amount' => $cents, 'day' => $day]);
    }
}
