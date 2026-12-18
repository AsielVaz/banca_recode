<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Repository\BankingRepository;
use Banca\Service\PaymentsStatementExport;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
$pdo->exec('CREATE TEMPORARY TABLE pagos (id INT PRIMARY KEY, nombre VARCHAR(100), banco VARCHAR(10),
    tipo_movimiento VARCHAR(30), descripcion VARCHAR(50), detalle VARCHAR(50), monto DECIMAL(12,3),
    saldo_acreditable DECIMAL(12,3), status VARCHAR(30),
    fecha_asignacion DATE, fecha_operacion DATE, fecha_captura DATE) ENGINE=InnoDB');
$insert = $pdo->prepare('INSERT INTO pagos VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
for ($id = 1; $id <= 301; $id++) {
    $insert->execute([$id, '20', 'STP', 'Retiro', 'Movimiento de prueba', '=1+2', 2.125, -1.25, 'asignado', '2026-12-01', '2026-12-01', null]);
}
$insert->execute([302, '20', 'STP', 'Deposito', 'Fecha de operación', '', 6, 5.25, 'asignado', null, '2026-12-31', null]);
$insert->execute([303, '20', 'STP', 'Deposito', 'Anterior al rango', '', 6, 5.25, 'asignado', '2026-11-30', '2026-12-01', null]);
$insert->execute([304, '20', 'STP', 'Deposito', 'Posterior al rango', '', 6, 5.25, 'asignado', '2027-01-01', '2026-12-01', null]);
$insert->execute([305, '21', 'STP', 'Deposito', 'Otra cartera', '', 6, 5.25, 'asignado', '2026-12-14', '2026-12-14', null]);
$insert->execute([306, '20', 'OTRO', 'Deposito', 'Otro banco', '', -6, 5.25, 'pendiente', '2026-12-14', '2026-12-14', null]);
$insert->execute([307, '20', null, 'Deposito', 'Fecha de captura', '', 6, 0, 'pendiente', null, null, '2026-12-31']);

$repository = new BankingRepository($pdo);
$rows = iterator_to_array($repository->statementPayments(20, '2026-12-01', '2026-12-31'), false);
if (array_map('intval', array_column($rows, 'id')) !== [...range(1, 301), 306, 302, 307]
    || $rows[303]['fecha_movimiento'] !== '2026-12-31'
    || (float) $rows[0]['monto'] !== 2.125 || (float) $rows[0]['saldo_acreditable'] !== -1.25) {
    throw new RuntimeException('El estado alteró movimientos, importes o fechas de la cartera.');
}

$export = new PaymentsStatementExport();
foreach ([$rows, []] as $data) {
    if (!str_starts_with($export->build($data), "PK\x03\x04")) {
        throw new RuntimeException('El estado no se generó como un archivo XLSX.');
    }
}

echo "Estado de pagos correcto: cartera, fechas inclusivas, ambos importes y más de 300 movimientos.\n";
