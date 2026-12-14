<?php
declare(strict_types=1);

namespace Banca\Service;

use Closure;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use Throwable;

final class StpCepReconciliation
{
    public const LOCK_NAME = 'banca14:stp:cep:umbrella';

    /** @param Closure(string, int):array<string,mixed> $fetchPage */
    public function __construct(private readonly PDO $pdo, private readonly Closure $fetchPage)
    {
    }

    /** @return array<string,mixed> */
    public function run(string $fecha, int $pagina, bool $dryRun, ?DateTimeImmutable $today = null): array
    {
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $lock->execute(['name' => self::LOCK_NAME]);
        $acquired = $lock->fetchColumn();
        if ($acquired === 0 || $acquired === '0') {
            return ['estatus' => 'omitido', 'mensaje' => 'Ya hay una conciliación Umbrella en ejecución.'];
        }
        if ((string) $acquired !== '1') {
            throw new RuntimeException('No se pudo obtener el bloqueo de conciliación.');
        }

        try {
            $today ??= new DateTimeImmutable('today');
            $page = ($this->fetchPage)($fecha, $pagina);
            if (!is_array($page['datos'] ?? null)) {
                throw new RuntimeException('La respuesta de conciliación no contiene el nodo datos.');
            }

            $history = $this->pdo->prepare('SELECT clave_rastreo FROM stp_his_api WHERE fecha_op IN (?, ?, ?)');
            $history->execute([
                $today->format('Y-m-d'),
                $today->modify('-1 day')->format('Y-m-d'),
                $today->modify('-2 days')->format('Y-m-d'),
            ]);
            $seen = [];
            while (($key = $history->fetchColumn()) !== false) {
                $key = self::field($key);
                if ($key !== '') {
                    $seen[$key] = true;
                }
            }

            $updates = [];
            foreach ($page['datos'] as $row) {
                $folio = self::field($row['claveRastreo'] ?? null);
                $cep = self::field($row['urlCEP'] ?? null);
                if ($folio === '' || $cep === '' || strcasecmp($cep, 'null') === 0 || isset($seen[$folio])) {
                    continue;
                }
                $seen[$folio] = true;
                $updates[] = [$folio, $cep];
            }
            if (!$dryRun && $updates !== []) {
                $this->applyUpdates($updates);
            }

            return [
                'estatus' => 'ok',
                'mensaje_api' => $page['mensaje'] ?? '',
                'fecha_consultada' => $fecha,
                'total_procesados' => count($page['datos']),
                // Como en el proceso original, cuenta folios candidatos aunque no exista una fila local para el folio.
                'total_actualizados' => count($updates),
                'total_omitidos' => count($page['datos']) - count($updates),
            ];
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute(['name' => self::LOCK_NAME]);
        }
    }

    /** @param list<array{string,string}> $updates */
    private function applyUpdates(array $updates): void
    {
        $update = $this->pdo->prepare("UPDATE pre_ejecuta_plantilla SET cep = :cep, estado = 'CONFIRMADO'
            WHERE folio = :folio AND NOT ((BINARY cep <=> :same_cep) AND (BINARY estado <=> 'CONFIRMADO'))");
        $this->pdo->beginTransaction();
        try {
            foreach ($updates as [$folio, $cep]) {
                $update->execute(['cep' => $cep, 'folio' => $folio, 'same_cep' => $cep]);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private static function field(mixed $value): string
    {
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }
}
