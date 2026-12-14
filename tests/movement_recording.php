<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Service\MovementRecorder;
use Banca\Service\SpeiWithdrawalLimit;

require dirname(__DIR__) . '/src/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$pdo = Database::connection();
(new MovementRecorder())->assertTransactionalStorage($pdo);
$candidate = $pdo->query("SELECT u.id AS user_id, u.cliente AS client_id, SUM(p.saldo_acreditable) AS balance FROM usuarios u JOIN clientes c ON c.id = u.cliente AND c.activo = 1 JOIN pagos p ON p.nombre = u.cliente GROUP BY u.id, u.cliente HAVING balance > 1 ORDER BY balance DESC LIMIT 1")->fetch();
$assert($candidate !== false, 'No existe un usuario con saldo para la prueba transaccional.');

$reference = '10HUM' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 15));
$account = '4152310000000000';
$pdo->beginTransaction();
try {
    $recorder = new MovementRecorder();
    $movement = [
        'name' => 'PRUEBA TRANSACCIONAL',
        'account' => $account,
        'amount' => 0.01,
        'concept' => 'Prueba automática con rollback',
        'email' => '',
        'phone' => '',
        'bank' => '012',
        'totp' => '000000',
    ];
    $provider = [
        'provider_id' => null,
        'status' => 'PENDIENTE',
        'message' => 'Prueba local.',
        'cep' => null,
        'queued' => true,
    ];
    $withdrawalId = $recorder->record(
        $pdo,
        (int) $candidate['user_id'],
        (int) $candidate['client_id'],
        $movement,
        $reference,
        $provider,
    );

    $repeatedId = $recorder->record(
        $pdo,
        (int) $candidate['user_id'],
        (int) $candidate['client_id'],
        $movement,
        $reference,
        $provider,
    );
    $assert($repeatedId === $withdrawalId, 'Un reintento creó un retiro diferente.');

    $statement = $pdo->prepare('SELECT w.id, w.id_pago, w.id_captura_edo, w.status, w.status_banxico, w.estado, w.status_pre, w.espera_liquidacion, w.concepto, p.id_captura_edo_cta, p.monto, p.saldo_acreditable, p.descripcion, p.descripcion_detallada, c.referencia, c.descripcion AS captura_descripcion FROM pre_ejecuta_plantilla w JOIN pagos p ON p.id = w.id_pago JOIN captura_edo_cta c ON c.id = w.id_captura_edo WHERE w.id = :id');
    $statement->execute(['id' => $withdrawalId]);
    $linked = $statement->fetch();
    $assert($linked !== false, 'No se crearon los tres registros relacionados.');
    $assert((int) $linked['id_captura_edo'] === (int) $linked['id_captura_edo_cta'], 'El pago apunta a una captura distinta.');
    $assert((string) $linked['referencia'] === $reference, 'La captura no conserva la referencia idempotente.');
    $assert((string) $linked['status'] === '0' && $linked['status_banxico'] === null && $linked['estado'] === null && $linked['status_pre'] === null && (int) $linked['espera_liquidacion'] === 0, 'El retiro no quedó en el estado inicial que consume la cola SPEI histórica.');
    $assert((string) $linked['concepto'] === 'Deposito', 'Un concepto textual no fue normalizado antes de registrarse.');
    $assert((float) $linked['monto'] === 0.01 && (float) $linked['saldo_acreditable'] === -0.01, 'El cargo contable no conserva los signos esperados.');
    $descriptions = (string) $linked['descripcion'] . (string) $linked['descripcion_detallada'] . (string) $linked['captura_descripcion'];
    $assert(!str_contains($descriptions, $account), 'Un número de tarjeta completo quedó guardado en las descripciones.');

    $notification = $pdo->prepare('SELECT COUNT(*) FROM mailer_movimientos WHERE id_movimiento = :payment AND cliente = :client');
    $notification->execute(['payment' => $linked['id_pago'], 'client' => $candidate['client_id']]);
    $assert((int) $notification->fetchColumn() === 1, 'No se creó la notificación enlazada al pago.');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$check = $pdo->prepare('SELECT COUNT(*) FROM pre_ejecuta_plantilla WHERE folio = :reference');
$check->execute(['reference' => $reference]);
$assert((int) $check->fetchColumn() === 0, 'La prueba dejó información persistida.');

$batchRows = [];
for ($i = 0; $i < 2; $i++) {
    $batchRows[] = ['reference' => '10HUM' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 15))] + $movement;
}
$batchRows[1]['account'] = '012' . str_pad((string) random_int(0, 999_999_999_999_999), 15, '0', STR_PAD_LEFT);
$batchRows[1]['concept'] = '00123';
$userId = (int) $candidate['user_id'];
$clientId = (int) $candidate['client_id'];
$rollback = new LogicException('Rollback de la prueba de plantilla.');
try {
    Database::transaction(static function (PDO $pdo) use ($recorder, $userId, $clientId, $batchRows, $check, $assert, $rollback): void {
        $limit = new SpeiWithdrawalLimit();
        $day = SpeiWithdrawalLimit::businessDay();
        $account = $batchRows[1]['account'];
        // El cupo ya consumido por la otra cartera simula dos retiros individuales.
        $limit->reserve($pdo, $clientId + 1, '10HUM' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 15)), $account, 50000.00, $day);
        $limit->reserve($pdo, $clientId + 1, '10HUM' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 15)), $account, 29999.99, $day);
        $recorder->recordBatch($pdo, $userId, $clientId, $batchRows);
        $recorder->recordBatch($pdo, $userId, $clientId, $batchRows);
        try {
            $limit->reserve($pdo, $clientId + 1, '10HUM' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 15)), $account, 0.01, $day);
            throw new LogicException('La fila de la plantilla no consumió el cupo compartido.');
        } catch (RuntimeException $exception) {
            $assert(str_contains($exception->getMessage(), '$80,000.00'), 'Se esperaba el tope compartido por destino.');
        }
        $snapshot = $pdo->prepare('SELECT plantilla, cliente, nombre, tarjeta, clabe, institucion, monto,
            fecha_creacion, status, status_banxico, id_stp, folio, estado, status_pre, consulta_cep, cep,
            espera_liquidacion, email_alterno, usuario_inserta, procesado, telefono_notificacion, concepto,
            estatus_saldo, id_pago, id_captura_edo FROM pre_ejecuta_plantilla WHERE folio = :reference');
        foreach ($batchRows as $index => $row) {
            $check->execute(['reference' => $row['reference']]);
            $assert((int) $check->fetchColumn() === 1, 'El lote omitió o duplicó un retiro.');
            $snapshot->execute(['reference' => $row['reference']]);
            $registered = $snapshot->fetch();
            $assert($registered !== false, 'No se encontró el registro para comprobar el contrato SPEI.');
            $expected = [
                'plantilla' => '0', 'cliente' => (string) $clientId, 'nombre' => $row['name'],
                'tarjeta' => $index === 0 ? $row['account'] : null, 'clabe' => $index === 1 ? $row['account'] : null,
                'institucion' => '12', 'monto' => '0.01', 'status' => '0', 'status_banxico' => null,
                'id_stp' => null, 'folio' => $row['reference'], 'estado' => null, 'status_pre' => null,
                'consulta_cep' => '0', 'cep' => null, 'espera_liquidacion' => '0', 'email_alterno' => '',
                'usuario_inserta' => (string) $userId, 'procesado' => '0', 'telefono_notificacion' => '',
                'concepto' => $index === 0 ? 'Deposito' : '00123', 'estatus_saldo' => '1',
            ];
            foreach ($expected as $column => $value) {
                $actual = $registered[$column] === null ? null : (string) $registered[$column];
                $assert($actual === $value, "Cambió el campo {$column} del contrato SPEI.");
            }
            $assert($registered['fecha_creacion'] !== null && (int) $registered['id_pago'] > 0
                && (int) $registered['id_captura_edo'] > 0, 'Falta la fecha del retiro o sus enlaces contables.');
        }
        throw $rollback;
    });
} catch (LogicException $exception) {
    if ($exception !== $rollback) {
        throw $exception;
    }
}
foreach ($batchRows as $row) {
    $check->execute(['reference' => $row['reference']]);
    $assert((int) $check->fetchColumn() === 0, 'El rollback dejó un retiro de la plantilla registrado.');
    $quota = $pdo->prepare('SELECT COUNT(*) FROM spei_individual_withdrawal_limits WHERE client_id = :client AND reference = :reference');
    $quota->execute(['client' => $clientId, 'reference' => $row['reference']]);
    $assert((int) $quota->fetchColumn() === 0, 'El rollback dejó una reserva de cupo de la plantilla.');
}

$failedRows = $batchRows;
$failedRows[1]['name'] = new class {
    public function __toString(): string
    {
        throw new LogicException('Fallo controlado al guardar la segunda fila.');
    }
};
try {
    Database::transaction(static fn (PDO $pdo) => $recorder->recordBatch($pdo, $userId, $clientId, $failedRows));
    throw new RuntimeException('La plantilla se confirmó pese al fallo de la segunda fila.');
} catch (LogicException $exception) {
    $assert($exception->getMessage() === 'Fallo controlado al guardar la segunda fila.', 'La prueba falló antes de llegar a la segunda fila.');
}
foreach ($batchRows as $row) {
    $check->execute(['reference' => $row['reference']]);
    $assert((int) $check->fetchColumn() === 0, 'El fallo de una fila dejó un retiro registrado.');
}

echo "Registro transaccional correcto: enlaces, reintentos y rollback de la plantilla verificados.\n";
