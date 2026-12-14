<?php
declare(strict_types=1);

use Banca\Core\Database;
use Banca\Core\Env;
use Banca\Service\StpCepReconciliation;
use Banca\Service\StpReconciliationApi;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

ini_set('display_errors', '0');
require dirname(__DIR__) . '/vendor/autoload.php';
Env::load(dirname(__DIR__) . '/.env');
date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'America/Mexico_City'));

try {
    $fecha = '';
    $pagina = 0;
    $dryRun = false;
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--dry-run') {
            $dryRun = true;
        } elseif (str_starts_with($argument, '--fecha=')) {
            $fecha = trim(substr($argument, 8));
            if ($fecha !== '') {
                $format = str_contains($fecha, '-') ? 'Y-m-d' : 'Ymd';
                $parsed = DateTimeImmutable::createFromFormat('!' . $format, $fecha);
                if ($parsed === false || $parsed->format($format) !== $fecha) {
                    throw new RuntimeException('Usa --fecha=AAAA-MM-DD o --fecha=AAAAMMDD.');
                }
            }
        } elseif (str_starts_with($argument, '--pagina=')) {
            $value = filter_var(substr($argument, 9), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($value === false) {
                throw new RuntimeException('La página debe ser un entero no negativo.');
            }
            $pagina = $value;
        } else {
            throw new RuntimeException('Uso: php bin/reconcile-stp-cep.php [--fecha=AAAA-MM-DD] [--pagina=0] [--dry-run]');
        }
    }

    if (!extension_loaded('curl')) {
        throw new RuntimeException('La conciliación requiere cURL en PHP CLI.');
    }
    $api = new StpReconciliationApi(
        trim((string) Env::get('STP_RECONCILIATION_URL', '')),
        trim((string) Env::get('STP_RECONCILIATION_KEY', '')),
        Env::bool('STP_RECONCILIATION_ALLOW_HTTP'),
    );
    $reconciler = new StpCepReconciliation(Database::connection(), $api->fetchPage(...));
    $summary = $reconciler->run($fecha, $pagina, $dryRun);
    if ($dryRun) {
        $summary['modo'] = 'simulacion';
    }
    echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception instanceof RuntimeException && !$exception instanceof PDOException
        ? $exception->getMessage()
        : 'No se pudo completar la conciliación.';
    fwrite(STDERR, json_encode(['estatus' => 'error', 'mensaje' => $message], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
    exit(1);
}
