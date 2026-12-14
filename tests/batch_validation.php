<?php
declare(strict_types=1);

namespace Shuchkin {
    // Sustituye sólo la lectura del XLS para inyectar filas sintéticas.
    final class SimpleXLS
    {
        public static array $rows = [];

        public static function parse(string $path): self
        {
            return new self();
        }

        public function readRows(): \Generator
        {
            yield from self::$rows;
        }
    }
}

namespace {
    use Banca\Core\Database;
    use Banca\Repository\BankingRepository;
    use Banca\Service\BankResolver;
    use Banca\Service\BatchTemplateService;
    use Shuchkin\SimpleXLS;

    require dirname(__DIR__) . '/src/bootstrap.php';

    $pdo = Database::connection();
    $service = new BatchTemplateService(new BankResolver(new BankingRepository($pdo)));
    $codes = $pdo->query("SELECT DISTINCT LPAD(cve_id, 3, '0') FROM stp_cat_bancos WHERE activo = 1")->fetchAll(PDO::FETCH_COLUMN);
    $unknown = current(array_diff(['999', '998', '997', '000'], $codes));
    if (count($codes) < 2 || $unknown === false) {
        throw new RuntimeException('El catálogo no permite probar dos bancos activos y uno desconocido.');
    }

    $header = ['NOMBRE', 'TARJETA/CLABE', 'MONTO', 'TEL. (WHATSAPP)'];
    $first = ['Prueba A', $codes[0] . str_repeat('0', 15), '0.10', ''];
    $second = ['Prueba B', $codes[1] . str_repeat('0', 15), '0.20', ''];
    SimpleXLS::$rows = [$header, $first, $second];
    $exact = $service->parseFile('fixture.xls', 0.30);
    if (!$exact['valid'] || $exact['total'] !== 0.30 || $exact['rows'][0]['bank'] === $exact['rows'][1]['bank']) {
        throw new RuntimeException('La plantilla con saldo exacto o bancos distintos no se validó.');
    }
    if (BatchTemplateService::publicRow(['account' => '012345678901234567'] + $exact['rows'][0])['account'] !== '012345678901234567'
        || BatchTemplateService::publicRow(['account' => '4111111111111111'] + $exact['rows'][1])['account'] !== '4111111111111111') {
        throw new RuntimeException('La vista previa omitió dígitos de la cuenta o tarjeta.');
    }
    $short = $service->parseFile('fixture.xls', 0.29);
    if ($short['valid'] || $short['sufficient_balance']) {
        throw new RuntimeException('La plantilla fue aceptada con un centavo menos del saldo requerido.');
    }
    $second[1] = $unknown . str_repeat('0', 15);
    SimpleXLS::$rows = [$header, $first, $second];
    $invalid = $service->parseFile('fixture.xls', 0.30);
    if ($invalid['valid'] || !$invalid['sufficient_balance'] || $invalid['total'] !== 0.30 || $invalid['rows'][1]['valid']) {
        throw new RuntimeException('El importe de la fila con banco inválido no se reflejó correctamente en el resumen.');
    }

    echo "Plantilla correcta: saldo exacto en centavos y total completo con bancos inválidos.\n";
}
