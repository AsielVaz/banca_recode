<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Repository\BankingRepository;
use Banca\Service\BankResolver;

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = Database::connection();
$repository = new BankingRepository($pdo);
$catalogBank = $pdo->query("SELECT LPAD(cve_id,3,'0') code,nombre_corto FROM stp_cat_bancos WHERE activo=1 ORDER BY cve_id LIMIT 1")->fetch();
if ($catalogBank === false) {
    throw new RuntimeException('No existe un banco activo para comprobar la resolución de CLABE.');
}

$clabe = (string) $catalogBank['code'] . str_repeat('0', 15);
$resolved = (new BankResolver($repository))->resolve($clabe);
if ($resolved['code'] !== (string) $catalogBank['code']
    || $resolved['name'] !== trim((string) $catalogBank['nombre_corto'])
    || $resolved['source'] !== 'catálogo CLABE') {
    throw new RuntimeException('La CLABE no se resolvió con sus primeros tres dígitos en stp_cat_bancos.');
}

$missing = $pdo->query("SELECT code FROM (SELECT '000' code UNION SELECT '999') candidates WHERE NOT EXISTS (SELECT 1 FROM stp_cat_bancos b WHERE b.activo=1 AND LPAD(b.cve_id,3,'0')=candidates.code) LIMIT 1")->fetchColumn();
if (is_string($missing)) {
    try {
        (new BankResolver($repository))->resolve($missing . str_repeat('0', 15));
        throw new RuntimeException('Una CLABE sin banco activo fue aceptada.');
    } catch (RuntimeException $exception) {
        if (str_contains($exception->getMessage(), 'fue aceptada')) {
            throw $exception;
        }
    }
}

$pdo->exec('CREATE TEMPORARY TABLE stp_cat_bancos (id INT PRIMARY KEY, cve_id CHAR(3), nombre_corto VARCHAR(60), activo TINYINT)');
$pdo->exec("INSERT INTO stp_cat_bancos VALUES (1,'072','Banco anterior',0),(2,'072','BANORTE',1),(3,'072','Banco Mercantil del Norte',1)");
$pdo->exec('CREATE TEMPORARY TABLE pre_ejecuta_plantilla (
    id INT PRIMARY KEY, cliente INT, institucion INT, folio VARCHAR(30), nombre VARCHAR(60),
    tarjeta VARCHAR(16), clabe VARCHAR(18), monto DECIMAL(14,2), fecha_creacion DATETIME,
    fecha_ejecucion DATETIME, status VARCHAR(30), status_banxico VARCHAR(30),
    estado VARCHAR(30), causa_devolucion VARCHAR(100), cep VARCHAR(255), concepto VARCHAR(100)
)');
$pdo->exec("INSERT INTO pre_ejecuta_plantilla (id, cliente, institucion, folio) VALUES
    (100,1,99,'OTRO-RETIRO'),(101,1,72,'MISMO-FOLIO'),(102,1,72,'MISMO-FOLIO'),(103,2,72,'OTRA-CARTERA')");

$withdrawals = $repository->withdrawals(1, 3);
if (array_column($withdrawals, 'id') !== [102, 101, 100]
    || array_column($withdrawals, 'banco') !== ['BANORTE', 'BANORTE', null]) {
    throw new RuntimeException('El catálogo duplicó retiros, alteró su orden o excluyó un retiro sin banco.');
}

echo "Resolución bancaria correcta: prefijos CLABE y un banco por retiro en el listado.\n";
