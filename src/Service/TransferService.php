<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Database;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class TransferService
{
    /** @param array<string,mixed>|null $mobileAccount Cuenta verificada a partir de tokenApp. */
    public function execute(
        int $originClient,
        int $destinationClient,
        int $userId,
        float $amount,
        string $detail,
        ?string $requestKey = null,
        ?array $mobileAccount = null,
    ): void
    {
        $detail = self::normalizeConcept($detail);
        if ($originClient === $destinationClient) {
            throw new InvalidArgumentException('La cartera de destino debe ser diferente a la de origen.');
        }
        Database::transaction(function (PDO $pdo) use ($originClient, $destinationClient, $userId, $amount, $detail, $requestKey, $mobileAccount): void {
            if ($requestKey !== null || $mobileAccount !== null) {
                $requestTable = $requestKey !== null ? 'legacy_transfer_requests' : 'mobile_transfer_replays';
                $tables = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'
                    AND TABLE_NAME IN ('clientes', 'usuarios', 'pagos', 'mailer_movimientos', 'transfer_exceptions', :request_table)");
                $tables->execute(['request_table' => $requestTable]);
                if ((int) $tables->fetchColumn() !== 6) {
                    throw new RuntimeException('El registro de traspasos no está disponible en este momento.');
                }
            }

            // Se bloquean en orden estable y se vuelve a validar aquí para que
            // ni un POST manipulado ni un cambio concurrente evadan la regla.
            $clients = $pdo->prepare('SELECT id, activo, grupo, lidera FROM clientes WHERE id IN (:origin, :destination) ORDER BY id FOR UPDATE');
            $clients->execute(['origin' => $originClient, 'destination' => $destinationClient]);
            $found = [];
            foreach ($clients->fetchAll() as $client) {
                $found[(int) $client['id']] = $client;
            }
            $origin = $found[$originClient] ?? null;
            $destination = $found[$destinationClient] ?? null;
            if ($origin === null || $destination === null || (int) $origin['activo'] !== 1 || (int) $destination['activo'] !== 1) {
                throw new RuntimeException('Una de las carteras no existe o está inactiva.');
            }
            $originGroup = (int) ($origin['grupo'] ?? 0);
            if ((int) $origin['lidera'] !== 1 || $originGroup === 0) {
                throw new RuntimeException('Sólo una cartera líder de un grupo puede realizar traspasos.');
            }
            if ((int) ($destination['grupo'] ?? 0) !== $originGroup) {
                $exception = $pdo->prepare('SELECT 1 FROM transfer_exceptions
                    WHERE origin_client_id = :origin AND destination_client_id = :destination FOR UPDATE');
                $exception->execute(['origin' => $originClient, 'destination' => $destinationClient]);
                if ($exception->fetchColumn() === false) {
                    throw new RuntimeException('Las carteras deben pertenecer al mismo grupo o tener una excepción autorizada.');
                }
            }

            $operator = $pdo->prepare('SELECT cliente, password, `2fa` FROM usuarios WHERE id = :user FOR UPDATE');
            $operator->execute(['user' => $userId]);
            $current = $operator->fetch();
            if ($current === false || (int) $current['cliente'] !== $originClient
                || ($mobileAccount !== null && ($current['password'] !== $mobileAccount['password'] || $current['2fa'] !== $mobileAccount['2fa']))) {
                throw new RuntimeException('La cuenta ya no está autorizada para operar esta cartera.');
            }

            if ($requestKey !== null && !$this->registerLegacyRequest($pdo, $originClient, $destinationClient, $amount, $detail, $requestKey)) {
                return;
            }
            if ($requestKey === null && $mobileAccount !== null
                && !$this->registerMobileRequest($pdo, $originClient, $destinationClient, $userId, $amount, $detail)) {
                return;
            }

            $lock = $pdo->prepare('SELECT id FROM pagos WHERE nombre = :client ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $lock->execute(['client' => $originClient]);
            $lock->fetchColumn();
            $balanceStatement = $pdo->prepare('SELECT COALESCE(SUM(saldo_acreditable), 0) FROM pagos WHERE nombre = :client');
            $balanceStatement->execute(['client' => $originClient]);
            $originBalance = round((float) $balanceStatement->fetchColumn(), 2);
            if ($amount > $originBalance) {
                throw new RuntimeException('Saldo insuficiente para completar el traspaso.');
            }
            $balanceStatement->execute(['client' => $destinationClient]);
            $destinationBalance = round((float) $balanceStatement->fetchColumn(), 2);

            $sql = "INSERT INTO pagos (nombre,monto,factura,empresa,status,fecha_asignacion,fecha_captura,tipo_movimiento,saldo_acreditable,banco,saldo,usuario_registra,fecha_banco,detalle,nombre_corto,tipo_captura,descripcion,origen_traspaso,destino_traspaso,cliente_origen_comision) VALUES (:client,:amount,'NA','99','asignado',CURDATE(),CURDATE(),:type,:credit,'99',:balance,:user,CURDATE(),:detail,'99','Manual','Traspaso',:origin,:destination,:commission)";
            $insert = $pdo->prepare($sql);
            $insert->execute([
                'client' => $destinationClient, 'amount' => $amount, 'type' => 'Deposito', 'credit' => $amount,
                'balance' => $destinationBalance + $amount, 'user' => $userId, 'detail' => $detail,
                'origin' => $originClient, 'destination' => $destinationClient, 'commission' => $originClient,
            ]);
            $insert->execute([
                'client' => $originClient, 'amount' => -$amount, 'type' => 'Retiro', 'credit' => -$amount,
                'balance' => $originBalance - $amount, 'user' => $userId, 'detail' => $detail,
                'origin' => $originClient, 'destination' => $destinationClient, 'commission' => $destinationClient,
            ]);
            $notify = $pdo->prepare("INSERT INTO mailer_movimientos (cliente,fecha,hora,enviado,mailer_tipo) VALUES (:client,CURDATE(),CURTIME(),'no','Banca')");
            $notify->execute(['client' => $originClient]);
            $notify->execute(['client' => $destinationClient]);
        });
    }

    private function registerMobileRequest(PDO $pdo, int $origin, int $destination, int $user, float $amount, string $detail): bool
    {
        // El origen ya está bloqueado. El cliente antiguo puede repetir el mismo POST sin clave.
        $request = hash('sha256', $user . ':' . $destination . ':' . (int) round($amount * 100) . ':' . $detail, true);
        $params = ['origin' => $origin, 'request' => $request];
        $recent = $pdo->prepare('SELECT 1 FROM mobile_transfer_replays
            WHERE origin_client_id = :origin AND request_hash = :request
            AND recorded_at >= CURRENT_TIMESTAMP - INTERVAL 60 SECOND');
        $recent->execute($params);
        if ($recent->fetchColumn() !== false) {
            return false;
        }
        $record = $pdo->prepare('INSERT INTO mobile_transfer_replays (origin_client_id, request_hash, recorded_at)
            VALUES (:origin, :request, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE recorded_at = CURRENT_TIMESTAMP');
        $record->execute($params);
        return true;
    }

    private function registerLegacyRequest(PDO $pdo, int $origin, int $destination, float $amount, string $detail, string $key): bool
    {
        // La cartera de origen ya está bloqueada. La clave se confirma junto con el traspaso.
        $keyHash = hash('sha256', $key, true);
        $payloadHash = hash('sha256', $destination . ':' . (int) round($amount * 100) . ':' . $detail, true);
        $lookup = $pdo->prepare('SELECT payload_hash FROM legacy_transfer_requests WHERE origin_client_id = :origin AND request_key = :request');
        $lookup->execute(['origin' => $origin, 'request' => $keyHash]);
        $previous = $lookup->fetchColumn();
        if ($previous !== false) {
            if (!hash_equals($previous, $payloadHash)) {
                throw new RuntimeException('La clave única ya fue utilizada para otro traspaso.');
            }
            return false;
        }

        $insert = $pdo->prepare('INSERT INTO legacy_transfer_requests (origin_client_id, request_key, payload_hash) VALUES (:origin, :request, :payload)');
        $insert->execute(['origin' => $origin, 'request' => $keyHash, 'payload' => $payloadHash]);
        return true;
    }

    public static function normalizeConcept(mixed $concept): string
    {
        $concept = trim(is_string($concept) ? $concept : '');
        return $concept === '' ? 'Deposito' : $concept;
    }
}

