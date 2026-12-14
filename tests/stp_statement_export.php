<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Repository\BankingRepository;
use Banca\Service\StpStatementExport;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
$pdo->exec('CREATE TEMPORARY TABLE pagos (id INT PRIMARY KEY, nombre VARCHAR(100), banco VARCHAR(10),
    tipo_movimiento VARCHAR(30), descripcion VARCHAR(50), detalle VARCHAR(50), saldo_acreditable DECIMAL(12,2),
    fecha_asignacion DATE, fecha_operacion DATE) ENGINE=InnoDB');
$insert = $pdo->prepare('INSERT INTO pagos VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
for ($id = 1; $id <= 301; $id++) {
    $insert->execute([$id, '20', 'STP', 'Retiro', 'Movimiento de prueba', '=1+2', -1.25, '2026-12-01', '2026-12-01']);
}
$insert->execute([302, '20', 'STP', 'Deposito', 'Fecha de operación', '', 5.25, null, '2026-12-31']);
$insert->execute([303, '20', 'STP', 'Deposito', 'Mes anterior', '', 5.25, '2026-11-30', '2026-12-01']);
$insert->execute([304, '20', 'STP', 'Deposito', 'Mes siguiente', '', 5.25, '2027-01-01', '2026-12-01']);
$insert->execute([305, '21', 'STP', 'Deposito', 'Otra cartera', '', 5.25, '2026-12-14', '2026-12-14']);
$insert->execute([306, '20', 'OTRO', 'Deposito', 'Otro banco', '', 5.25, '2026-12-14', '2026-12-14']);

$repository = new BankingRepository($pdo);
$rows = iterator_to_array($repository->monthlyStpMovements(20, '2026-12-01', '2027-01-01'), false);
if (array_map('intval', array_column($rows, 'id')) !== range(1, 302) || $rows[301]['fecha_movimiento'] !== '2026-12-31') {
    throw new RuntimeException('La consulta perdió movimientos o incluyó otro banco, cartera o mes.');
}

$export = new StpStatementExport();
foreach ([$rows, []] as $data) {
    if (!str_starts_with($export->build($data), "PK\x03\x04")) {
        throw new RuntimeException('El estado no se generó como un archivo XLSX.');
    }
}

echo "Estado STP correcto: cartera, banco, fechas, más de 300 movimientos y Excel sin movimientos.\n";
