<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Service\StpCepReconciliation;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
$pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
// Las tablas temporales ocultan sus homónimas exclusivamente en esta conexión.
$pdo->exec('CREATE TEMPORARY TABLE stp_his_api (clave_rastreo VARCHAR(40), fecha_op DATE) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE pre_ejecuta_plantilla (folio VARCHAR(40), cep VARCHAR(200), estado VARCHAR(20), status INT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO stp_his_api VALUES ('H0','2026-12-10'),(' H1 ','2026-12-09'),('H2','2026-12-08'),('H3','2026-12-07')");
$pdo->exec("INSERT INTO pre_ejecuta_plantilla VALUES ('H0',NULL,NULL,0),('H1',NULL,NULL,0),('H2',NULL,NULL,0),
    ('H3',NULL,NULL,0),('NUEVO',NULL,NULL,0),('NUEVO',NULL,NULL,7),('SINCEP',NULL,NULL,0)");
$url = 'https://example.test/cep/1';
$apiCalls = [];
$fetch = static function (string $fecha, int $pagina) use (&$apiCalls, $url): array {
    $apiCalls[] = [$fecha, $pagina];
    return ['mensaje' => 'OK', 'datos' => [
        ['claveRastreo' => 'H0', 'urlCEP' => $url],
        ['claveRastreo' => 'H1', 'urlCEP' => $url],
        ['claveRastreo' => 'H2', 'urlCEP' => $url],
        ['claveRastreo' => 'H3', 'urlCEP' => $url],
        ['claveRastreo' => ' NUEVO ', 'urlCEP' => ' ' . $url . ' '],
        ['claveRastreo' => 'NUEVO', 'urlCEP' => $url . '/duplicado'],
        ['claveRastreo' => 'SINCEP', 'urlCEP' => ' NULL '],
        ['claveRastreo' => '', 'urlCEP' => $url],
        ['claveRastreo' => 'SIN-FILA', 'urlCEP' => $url],
    ]];
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$confirmed = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM pre_ejecuta_plantilla WHERE estado='CONFIRMADO'")->fetchColumn();
$today = new DateTimeImmutable('2026-12-10');
$reconciler = new StpCepReconciliation($pdo, $fetch);
$preview = $reconciler->run('', 0, true, $today);
$check($confirmed() === 0, 'La simulación escribió movimientos.');
$summary = $reconciler->run('20261204', 2, false, $today);
$check($apiCalls === [['', 0], ['20261204', 2]], 'No se conservaron los parámetros de consulta.');
$check($summary === [
    'estatus' => 'ok', 'mensaje_api' => 'OK', 'fecha_consultada' => '20261204',
    'total_procesados' => 9, 'total_actualizados' => 3, 'total_omitidos' => 6,
], 'El resumen cambió respecto del contrato original.');
$check($preview['total_actualizados'] === $summary['total_actualizados'], 'La simulación y la ejecución eligieron folios distintos.');
$result = $pdo->query("SELECT folio, cep, estado, status FROM pre_ejecuta_plantilla ORDER BY folio, status")->fetchAll();
$check($confirmed() === 3, 'No se confirmaron los tres registros que coinciden por folio.');
foreach ($result as $row) {
    $confirm = in_array($row['folio'], ['NUEVO', 'H3'], true);
    $check($row['cep'] === ($confirm ? $url : null), 'La CEP almacenada no coincide.');
    $check($row['estado'] === ($confirm ? 'CONFIRMADO' : null), 'Se actualizó un estado fuera del contrato.');
}
$check((int) $pdo->query("SELECT COUNT(*) FROM pre_ejecuta_plantilla WHERE status = 7 AND folio = 'NUEVO'")->fetchColumn() === 1, 'Se alteró una columna ajena al CEP.');
$check($reconciler->run('20261204', 2, false, $today) === $summary
    && $pdo->query('SELECT folio, cep, estado, status FROM pre_ejecuta_plantilla ORDER BY folio, status')->fetchAll() === $result,
    'Reejecutar la misma página cambió los resultados.');

$brokenPage = new StpCepReconciliation($pdo, static fn (): array => ['datos' => [
    ['claveRastreo' => 'NUEVO', 'urlCEP' => 'https://example.test/cambio'],
    ['claveRastreo' => 'SINCEP', 'urlCEP' => str_repeat('X', 201)],
]]);
try {
    $brokenPage->run('', 0, false, $today);
    throw new LogicException('Se confirmó una página con un error de escritura.');
} catch (PDOException) {
    $check($pdo->query('SELECT folio, cep, estado, status FROM pre_ejecuta_plantilla ORDER BY folio, status')->fetchAll() === $result,
        'Una falla dejó la página parcialmente aplicada.');
}
$check((int) $pdo->query("SELECT IS_FREE_LOCK('banca14:stp:cep:umbrella')")->fetchColumn() === 1, 'El job retuvo el bloqueo.');
echo "Conciliación Umbrella correcta: contrato, simulación, ventana histórica, reejecución y rollback comprobados.\n";
