<?php
declare(strict_types=1);

namespace Banca\Service;

use RuntimeException;
use Shuchkin\SimpleXLSXGen;

final class StpStatementExport
{
    /** @param iterable<array<string, mixed>> $movements */
    public function build(iterable $movements): string
    {
        $rows = [['<b>Fecha</b>', '<b>ID de movimiento</b>', '<b>Tipo</b>', '<b>Descripción</b>', '<b>Concepto</b>', '<b>Cargo (MXN)</b>', '<b>Abono (MXN)</b>']];
        foreach ($movements as $movement) {
            $amount = round((float) $movement['saldo_acreditable'], 2);
            [$year, $month, $day] = explode('-', $movement['fecha_movimiento']);
            $date = SimpleXLSXGen::date2excel((int) $year, (int) $month, (int) $day);
            $rows[] = [
                '<style nf="dd/mm/yyyy">' . $date . '</style>',
                (int) $movement['id'],
                $this->text($movement['tipo_movimiento']),
                $this->text($movement['descripcion']),
                $this->text($movement['detalle']),
                $amount < 0 ? $this->money(-$amount) : null,
                $amount >= 0 ? $this->money($amount) : null,
            ];
        }

        $xlsx = (string) SimpleXLSXGen::fromArray($rows, 'Movimientos STP')
            ->freezePanes('A2')
            ->autoFilter('A1:G' . count($rows))
            ->setColWidth('A', 14)
            ->setColWidth('B', 20)
            ->setColWidth('C', 22)
            ->setColWidth('D', 42)
            ->setColWidth('E', 34)
            ->setColWidth('F', 17)
            ->setColWidth('G', 17);

        if ($xlsx === '') {
            throw new RuntimeException('No fue posible generar el archivo Excel.');
        }
        return $xlsx;
    }

    private function text(mixed $value): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', (string) $value) ?? '';
        return SimpleXLSXGen::raw($text);
    }

    private function money(float $amount): string
    {
        return '<style nf="#,##0.00">' . number_format($amount, 2, '.', '') . '</style>';
    }
}
