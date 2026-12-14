<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Core\Validation;
use Banca\Repository\BankingRepository;
use PDO;
use RuntimeException;

final class WithdrawalService
{
    private const MAX_2FA_FAILURES = 8;

    public function __construct(
        private readonly BankingRepository $repository,
        private readonly TotpService $totp = new TotpService(),
        private readonly SpeiGateway $gateway = new SpeiGateway(),
        private readonly MovementRecorder $recorder = new MovementRecorder(),
        private readonly SpeiWithdrawalLimit $limit = new SpeiWithdrawalLimit(),
    ) {
    }

    /** @param array{name:string,account:string,amount:float,concept:string,email:string,phone:string,bank:string,totp:string,reference:string} $data */
    public function execute(int $userId, int $clientId, array $data): int
    {
        $data['concept'] = WithdrawalConcept::normalize($data['concept'] ?? '');
        $reference = (string) ($data['reference'] ?? '');
        if (!OperationToken::isValidReference($reference)) {
            throw new RuntimeException('La referencia de la operación no es válida.');
        }

        return $this->withClientLock($clientId, function (PDO $pdo) use ($userId, $clientId, $data, $reference): int {
            $this->authorize($userId, $clientId, $data['totp']);
            $existing = $pdo->prepare('SELECT id FROM pre_ejecuta_plantilla WHERE cliente = :client AND folio = :reference LIMIT 1');
            $existing->execute(['client' => $clientId, 'reference' => $reference]);
            $existingId = $existing->fetchColumn();
            if ($existingId !== false) {
                return (int) $existingId;
            }

            $data['account'] = Validation::account($data['account']);
            $data['amount'] = SpeiWithdrawalLimit::amount($data['amount']);
            return $this->limit->withDestinationLocks($pdo, [$data['account']], fn (): int =>
                $this->sendIndividual($pdo, $userId, $clientId, $data, $reference));
        });
    }

    /** @param array{name:string,account:string,amount:float,concept:string,email:string,phone:string,bank:string,totp:string,reference:string} $data */
    private function sendIndividual(PDO $pdo, int $userId, int $clientId, array $data, string $reference): int
    {
        if ($data['amount'] > $this->repository->balance($clientId)) {
            throw new RuntimeException('Saldo insuficiente para completar el retiro.');
        }
        $this->recorder->assertTransactionalStorage($pdo);
        $source = $this->recorder->resolveSourceAccount($pdo);
        $day = SpeiWithdrawalLimit::businessDay();
        $direct = Env::get('SPEI_MODE', 'disabled') === 'api';
        if ($direct) {
            // Se conserva el cupo si el proveedor acepta pero la respuesta o el registro local fallan.
            $this->limit->reserve($pdo, $clientId, $reference, $data['account'], $data['amount'], $day);
        }
        $provider = $this->gateway->send([
            'reference' => $reference,
            'client_id' => $clientId,
            'beneficiary' => $data['name'],
            'account' => $data['account'],
            'amount' => $data['amount'],
            'concept' => $data['concept'],
            'bank' => $data['bank'],
            'source_company_id' => $source['company'],
            'source_account_id' => $source['account'],
        ]);

        return Database::transaction(function (PDO $transaction) use ($userId, $clientId, $data, $reference, $provider, $source, $day, $direct): int {
            if (!$direct) {
                $this->limit->reserve($transaction, $clientId, $reference, $data['account'], $data['amount'], $day);
            }
            return $this->recorder->record($transaction, $userId, $clientId, $data, $reference, $provider, $source);
        });
    }

    /** @param non-empty-list<array<string, mixed>> $rows */
    public function executeBatch(int $userId, int $clientId, string $code, array $rows): void
    {
        if (Env::get('SPEI_MODE', 'disabled') !== 'local_queue') {
            throw new RuntimeException('Para autorizar retiros por plantilla se requiere la cola SPEI local.');
        }
        $this->withClientLock($clientId, function (PDO $pdo) use ($userId, $clientId, $code, $rows): void {
            $this->authorize($userId, $clientId, $code);
            $this->recorder->assertTransactionalStorage($pdo);
            $accounts = [];
            foreach ($rows as &$row) {
                $row['account'] = Validation::account($row['account'] ?? '');
                $accounts[] = $row['account'];
            }
            unset($row);
            $this->limit->withDestinationLocks($pdo, $accounts, function () use ($userId, $clientId, $rows): void {
                $day = SpeiWithdrawalLimit::businessDay();
                Database::transaction(fn (PDO $pdo) => $this->recorder->recordBatch($pdo, $userId, $clientId, $rows, $day));
            });
        });
    }

    private function authorize(int $userId, int $clientId, string $code): void
    {
        $user = $this->repository->userById($userId);
        if ($user === false || (int) $user['cliente'] !== $clientId) {
            throw new RuntimeException('La cuenta ya no está autorizada para retirar de esta cartera.');
        }
        $secret = trim((string) ($user['2fa'] ?? ''));
        if ($secret === '') {
            throw new RuntimeException('Debes configurar la autenticación 2FA antes de retirar.');
        }
        $client = $this->repository->client($clientId);
        if ($client === false || (int) $client['activo'] !== 1) {
            throw new RuntimeException('La cartera no está activa.');
        }
        if ($this->repository->failedWithdrawalCodes($userId) >= self::MAX_2FA_FAILURES) {
            throw new RuntimeException('Demasiados intentos de 2FA. Espera unos minutos antes de volver a intentar.');
        }
        if (!$this->totp->verify($secret, $code, 1)) {
            $this->repository->logFailedWithdrawalCode($userId);
            throw new RuntimeException('El código 2FA no es válido.');
        }
    }

    private function withClientLock(int $clientId, callable $callback): mixed
    {
        $pdo = Database::connection();
        // Coordina retiros individuales y por plantilla entre instancias de la banca.
        $lockName = 'b14:client:' . substr(hash('sha256', (string) $clientId), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(:name, 10)');
        $lock->execute(['name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('La operación ya se está procesando. Espera unos segundos antes de reintentar.');
        }

        try {
            return $callback($pdo);
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => $lockName]);
        }
    }
}
