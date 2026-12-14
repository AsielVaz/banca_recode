<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Database;
use Banca\Core\Validation;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class StpRefundJob
{
    private const LOCK = 'banca14:stp:refund';
    private const ELIGIBLE = "(status_pre LIKE '%error%' OR estado = 'DEVUELTO' OR estado = 'D')
        AND espera_liquidacion = 0 AND (procesado = 0 OR procesado IS NULL)";
    private const LABEL = 'Abono Retiro Fallido en BANCA DE 14';
    private const ACCOUNTS = ['DE' => 67, 'WK' => 114, 'EN' => 117, 'ZA' => 127, 'TO' => 130, 'KU' => 141, 'UM' => 166, 'CO' => 173];

    /** @param Closure(array<string, mixed>):bool $sendReceipt */
    public function __construct(private readonly Closure $sendReceipt)
    {
    }

    /** @return array<string, mixed> */
    public function run(): array
    {
        $pdo = Database::connection();
        $lock = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $lock->execute(['name' => self::LOCK]);
        $result = $lock->fetchColumn();
        if ((string) $result === '0') {
            return ['estatus' => 'ocupado', 'devoluciones' => 0];
        }
        if ((string) $result !== '1') {
            throw new RuntimeException('No se pudo bloquear el proceso de devoluciones.');
        }

        try {
            $this->assertStorage($pdo);
            $refund = Database::transaction($this->refundOne(...));
            $id = $refund['withdrawal_id'] ?? 0;
            $status = $refund === null ? null : $this->deliver($pdo, $refund);
            $retried = $this->retryReceipt($pdo, $id);

            return ['estatus' => 'ok', 'devoluciones' => $refund === null ? 0 : 1,
                'id_retiro' => $id ?: null, 'id_abono' => $refund['payment_id'] ?? null,
                'comprobante' => $status, 'comprobante_reintentado' => $retried];
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => self::LOCK]);
        }
    }

    /** @return array<string, mixed>|null */
    private function refundOne(PDO $pdo): ?array
    {
        $candidate = $pdo->query('SELECT id, cliente FROM pre_ejecuta_plantilla WHERE ' . self::ELIGIBLE . ' ORDER BY id LIMIT 1')->fetch();
        if ($candidate === false) {
            return null;
        }
        $id = (int) $candidate['id'];
        $clientId = (int) $candidate['cliente'];

        // Usa el mismo bloqueo por fila de cartera que los traspasos y retiros.
        $client = $pdo->prepare('SELECT id, correo FROM clientes WHERE id = :id FOR UPDATE');
        $client->execute(['id' => $clientId]);
        $recipient = $client->fetch();
        if ($clientId <= 0 || $recipient === false) {
            throw new RuntimeException("El retiro {$id} carece de una cartera válida.");
        }
        $select = $pdo->prepare('SELECT cliente, folio, monto, causa_devolucion, status_pre, estado
            FROM pre_ejecuta_plantilla WHERE id = :id AND ' . self::ELIGIBLE . ' FOR UPDATE');
        $select->execute(['id' => $id]);
        $withdrawal = $select->fetch();
        if ($withdrawal === false || (int) $withdrawal['cliente'] !== $clientId) {
            return null;
        }

        $previous = $pdo->prepare('SELECT withdrawal_id FROM stp_refunds WHERE withdrawal_id = :id');
        $previous->execute(['id' => $id]);
        if ($previous->fetchColumn() !== false) {
            $this->markProcessed($pdo, $id);
            return null;
        }
        $folio = trim((string) $withdrawal['folio']);
        if ($folio === '') {
            throw new RuntimeException("El retiro {$id} carece de folio.");
        }
        $amount = Validation::money($withdrawal['monto']);
        $amountValue = number_format($amount, 2, '.', '');
        $prefix = "ABONO POR BANCA 14 RETIRO ERRONEO FOLIO: {$folio} ERROR BANXICO:";
        $legacy = $pdo->prepare("SELECT id FROM pagos WHERE nombre = :client AND banco = 'STP'
            AND tipo_movimiento = 'Deposito' AND detalle = :label
            AND LEFT(descripcion, :length) = :prefix LIMIT 1");
        $legacy->execute(['client' => (string) $clientId, 'label' => self::LABEL, 'length' => mb_strlen($prefix), 'prefix' => $prefix]);
        if ($legacy->fetchColumn() !== false) {
            throw new RuntimeException("El retiro {$id} ya tiene un abono heredado. Requiere conciliación antes de actualizarlo.");
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City'));
        $date = $now->format('Y-m-d');
        $time = $now->format('H:i:s');
        $timestamp = $now->format('Y-m-d H:i:s');
        $banxico = trim((string) $withdrawal['causa_devolucion']);
        $system = trim((string) $withdrawal['status_pre']);
        $state = trim((string) $withdrawal['estado']);
        $description = "{$prefix} {$banxico} ERROR 14: {$system}";
        $reason = implode("\n", array_filter([
            $banxico !== '' ? 'Banxico · ' . $banxico : '',
            $system !== '' ? 'Sistema 14 · ' . $system : '',
            $state !== '' ? 'Estado del retiro · ' . $state : '',
        ]));

        // El saldo se consulta mientras la cartera está bloqueada.
        $balance = $pdo->prepare('SELECT COALESCE(SUM(saldo_acreditable), 0) FROM pagos WHERE nombre = :client');
        $balance->execute(['client' => (string) $clientId]);
        $newBalance = number_format(round((float) $balance->fetchColumn() + $amount, 2), 2, '.', '');
        $captureId = $this->insertCapture($pdo, $clientId, $folio, $amountValue, $description, $date, $time);
        $payment = $pdo->prepare("INSERT INTO pagos (nombre,factura,monto,empresa,status,fecha_asignacion,fecha_captura,
            tipo_movimiento,saldo_acreditable,banco,saldo,usuario_registra,id_factura,detalle,descripcion,notificado,id_captura_edo_cta)
            VALUES (:client,'NA',:amount,103,'asignado',:assigned,:captured,'Deposito',:credit,'STP',:balance,1,0,:label,:description,'no',:capture)");
        $payment->execute(['client' => (string) $clientId, 'amount' => $amountValue, 'assigned' => $date, 'captured' => $date,
            'credit' => $amountValue, 'balance' => $newBalance, 'label' => self::LABEL, 'description' => $description, 'capture' => $captureId]);
        $paymentId = (int) $pdo->lastInsertId();
        $notify = $pdo->prepare("INSERT INTO mailer_movimientos (cliente,fecha,hora,enviado,id_movimiento)
            VALUES (:client,:date,:time,'no',:payment)");
        $notify->execute(['client' => $clientId, 'date' => $date, 'time' => $time, 'payment' => $paymentId]);

        $refund = ['withdrawal_id' => $id, 'client_id' => $clientId, 'payment_id' => $paymentId, 'capture_id' => $captureId,
            'folio' => $folio, 'amount' => $amountValue, 'reason' => $reason, 'refunded_at' => $timestamp];
        $journal = $pdo->prepare('INSERT INTO stp_refunds (withdrawal_id,client_id,payment_id,capture_id,folio,amount,reason,refunded_at,receipt_retry_at)
            VALUES (:withdrawal_id,:client_id,:payment_id,:capture_id,:folio,:amount,:reason,:refunded_at,NOW())');
        $journal->execute($refund);
        $this->markProcessed($pdo, $id);
        return $refund + ['correo' => $recipient['correo']];
    }

    private function insertCapture(PDO $pdo, int $clientId, string $folio, string $amount, string $description, string $date, string $time): int
    {
        $code = str_starts_with($folio, '10H') ? substr($folio, 3, 2) : '';
        if ($code === '') {
            foreach (array_keys(self::ACCOUNTS) as $legacyCode) {
                if (strpos($folio, $legacyCode, 1) !== false) {
                    $code = $legacyCode;
                    break;
                }
            }
        }
        $capture = $pdo->prepare("INSERT INTO captura_edo_cta (id_captura,fecha_operacion,hora_operacion,fecha,referencia,
            descripcion,deposito,descrip_det,tipo_movimiento,fecha_sistema,cliente_asignado,cuenta)
            VALUES (0,:operation,:time,:date,:folio,:label,:amount,:description,'Deposito',:system_date,:client,:account)");
        $capture->execute(['operation' => $date, 'time' => $time, 'date' => $date, 'folio' => $folio, 'label' => self::LABEL,
            'amount' => $amount, 'description' => $description, 'system_date' => $date, 'client' => (string) $clientId,
            'account' => self::ACCOUNTS[$code] ?? 67]);
        return (int) $pdo->lastInsertId();
    }

    private function markProcessed(PDO $pdo, int $id): void
    {
        $update = $pdo->prepare('UPDATE pre_ejecuta_plantilla SET espera_liquidacion = 1, procesado = 1 WHERE id = :id AND ' . self::ELIGIBLE);
        $update->execute(['id' => $id]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException("El retiro {$id} dejó de cumplir el criterio de devolución.");
        }
    }

    private function assertStorage(PDO $pdo): void
    {
        $count = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'
            AND TABLE_NAME IN ('pre_ejecuta_plantilla','clientes','pagos','captura_edo_cta','mailer_movimientos','stp_refunds')");
        if ((int) $count->fetchColumn() !== 6) {
            throw new RuntimeException('El almacenamiento transaccional de devoluciones no está disponible.');
        }
    }

    /** @param array<string, mixed> $refund */
    private function deliver(PDO $pdo, array $refund): string
    {
        $id = (int) $refund['withdrawal_id'];
        try {
            $defer = $pdo->prepare('UPDATE stp_refunds SET receipt_retry_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE)
                WHERE withdrawal_id = :id AND receipt_sent_at IS NULL');
            $defer->execute(['id' => $id]);
            if (!(($this->sendReceipt)($refund))) {
                error_log("Banca 14: comprobante de devolución pendiente para retiro {$id}.");
                return 'pendiente';
            }
            $sent = $pdo->prepare('UPDATE stp_refunds SET receipt_sent_at = NOW() WHERE withdrawal_id = :id');
            $sent->execute(['id' => $id]);
            return 'enviado';
        } catch (Throwable $error) {
            error_log("Banca 14: comprobante pendiente para retiro {$id} (" . $error::class . ').');
            return 'pendiente';
        }
    }

    private function retryReceipt(PDO $pdo, int $except): ?string
    {
        try {
            $retry = $pdo->prepare('SELECT r.*, c.correo FROM stp_refunds r LEFT JOIN clientes c ON c.id = r.client_id
                WHERE r.receipt_sent_at IS NULL AND r.receipt_retry_at <= NOW() AND r.withdrawal_id <> :except
                ORDER BY r.receipt_retry_at, r.withdrawal_id LIMIT 1');
            $retry->execute(['except' => $except]);
            $pending = $retry->fetch();
            return $pending === false ? null : $this->deliver($pdo, $pending);
        } catch (Throwable $error) {
            error_log('Banca 14: no se pudo consultar la cola de comprobantes (' . $error::class . ').');
            return 'pendiente';
        }
    }
}
