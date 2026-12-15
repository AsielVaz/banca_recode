<?php
declare(strict_types=1);

namespace Banca\Service;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Common\Version;
use chillerlan\QRCode\Data\QRCodeDataException;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use FPDF;

final class WithdrawalReceiptPdf
{
    private const ORANGE = [255, 149, 0];
    private const GOLD = [255, 183, 0];
    private const DARK = [26, 26, 26];
    private const GRAY = [102, 102, 102];
    private const LIGHT_GRAY = [153, 153, 153];
    private const WHITE = [255, 255, 255];

    /** @param array<string, mixed> $withdrawal */
    public function build(array $withdrawal): string
    {
        $pdf = new FPDF('P', 'cm', 'Letter');
        $pdf->SetTitle('Comprobante interno BANCA14');
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();

        $createdAt = (string) $withdrawal['fecha_creacion'];
        $date = '';
        $time = '';
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?: (\d{2}:\d{2}:\d{2}))?/', $createdAt, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $date = $parts[3] . '/' . $parts[2] . '/' . $parts[1];
            // El comprobante original muestra la hora de creación también como hora de ejecución.
            $time = $parts[4] ?? '';
        }

        $this->header($pdf, number_format((float) $withdrawal['monto'], 2));
        $bank = (string) ($withdrawal['banco'] ?: $withdrawal['institucion']);
        $this->bankDetails($pdf, mb_strtoupper($bank, 'UTF-8'));
        $this->transactionDetails($pdf, $withdrawal, $date, $time);
        $this->verification($pdf, LegacyCepPdf::verifiedReceiptUrl($withdrawal['cep']), (string) $withdrawal['id_stp']);
        $this->footer($pdf, $date, $time);

        return $pdf->Output('S');
    }

    private function header(FPDF $pdf, string $amount): void
    {
        $this->rectangle($pdf, 0, 0, 21.6, 3.5, self::DARK);
        $this->rectangle($pdf, 0, 3.5, 21.6, 0.3, self::ORANGE);
        $pdf->Image(dirname(__DIR__, 2) . '/public/assets/banca14-logo.png', 1, 0.5, 2.5, 2.5, 'PNG');
        $this->cell($pdf, 3.8, 1, 5, 0.8, 'BANCA14', 18, self::ORANGE);
        $this->cell($pdf, 3.8, 1.8, 5, 0.5, 'Banca Digital Complementaria', 10, [204, 204, 204], style: '');
        $this->cell($pdf, 16, 1, 4, 0.4, 'Comprobante Interno', 9, self::LIGHT_GRAY, 'R', style: '');
        $this->cell($pdf, 16, 1.5, 4, 0.8, 'S14', 24, self::ORANGE, 'R', 'Courier');

        $this->rectangle($pdf, 0, 3.8, 21.6, 2.2, self::GOLD);
        $this->cell($pdf, 1, 4.1, 5, 0.4, 'MONTO TRANSFERIDO', 10);
        $this->cell($pdf, 1, 4.6, 14, 0.8, '$ ' . $amount, 28, font: 'Courier');
        $this->rectangle($pdf, 16, 4.2, 4.5, 1, self::DARK);
        $this->cell($pdf, 16, 4.55, 4.5, 0.4, 'SPEI MISMO DIA', 11, self::ORANGE, 'C');
    }

    private function bankDetails(FPDF $pdf, string $bank): void
    {
        $this->cell($pdf, 1, 6.5, 10, 0.5, 'INFORMACION BANCARIA', 11, self::ORANGE);
        $pdf->SetDrawColor(...self::ORANGE);
        $pdf->Line(1, 7, 14, 7);

        $this->rectangle($pdf, 1, 7.3, 13, 2, [249, 249, 249]);
        $pdf->SetDrawColor(238);
        $pdf->Rect(1, 7.3, 13, 2);
        $this->rectangle($pdf, 1, 7.3, 0.1, 2, self::ORANGE);
        $this->cell($pdf, 2, 7.6, 3, 0.4, 'BANCO ORIGEN', 9, self::GRAY, 'C');
        $this->cell($pdf, 2, 8.1, 3, 0.5, 'STP', 16, align: 'C');

        $this->rectangle($pdf, 6, 8, 0.8, 0.8, self::ORANGE);
        $this->cell($pdf, 6, 8.15, 0.8, 0.5, '>', 14, align: 'C');
        $this->cell($pdf, 8, 7.6, 5, 0.4, 'BANCO DESTINO', 9, self::GRAY, 'C');
        $this->cell($pdf, 8, 8.1, 5, 0.5, $bank, 16, align: 'C', fit: true);
    }

    /** @param array<string, mixed> $withdrawal */
    private function transactionDetails(FPDF $pdf, array $withdrawal, string $date, string $time): void
    {
        $this->cell($pdf, 1, 10, 10, 0.5, 'DATOS DE LA TRANSACCION', 11, self::ORANGE);
        $pdf->SetDrawColor(238);
        $pdf->Line(1, 10.5, 14, 10.5);

        $rows = [
            ['BENEFICIARIO', mb_strtoupper((string) $withdrawal['nombre'], 'UTF-8'), 12, self::ORANGE, 'Arial'],
            ['CUENTA DESTINO', (string) ($withdrawal['tarjeta'] ?: $withdrawal['clabe']), 11, self::DARK, 'Courier'],
            ['REFERENCIA', (string) $withdrawal['folio'], 11, self::DARK, 'Courier'],
            ['ID TRANSACCION', (string) $withdrawal['id_stp'], 11, self::DARK, 'Courier'],
            ['FECHA DE OPERACION', $date, 11, self::DARK, 'Arial'],
            ['HORA DE EJECUCION', $time !== '' ? $time . ' hrs' : '', 11, self::DARK, 'Arial'],
        ];
        foreach ($rows as $index => [$label, $value, $fontSize, $color, $font]) {
            $y = 10.8 + 0.8 * $index;
            $this->cell($pdf, 1, $y, 4, 0.4, $label, 9, self::GRAY);
            $this->cell($pdf, 5, $y, 9, 0.4, $value, $fontSize, $color, 'R', $font, fit: true);
        }

        $this->rectangle($pdf, 1, 15.8, 13, 1.2, [255, 248, 230]);
        $this->rectangle($pdf, 1, 15.8, 0.1, 1.2, self::ORANGE);
        $this->cell($pdf, 1.3, 15.95, 3, 0.3, 'CONCEPTO DE PAGO', 8, [153, 102, 0]);
        $this->cell($pdf, 1.3, 16.3, 12, 0.5, mb_strtoupper((string) $withdrawal['concepto'], 'UTF-8'), 13, fit: true);
    }

    private function verification(FPDF $pdf, ?string $url, string $stpId): void
    {
        $this->cell($pdf, 15, 6.5, 5, 0.4, 'ESCANEA PARA VERIFICAR', 9, self::GRAY, 'C');
        if ($url === null) {
            $this->cell($pdf, 15, 9.3, 5, 0.4, 'Banxico pendiente', 9, self::GRAY, 'C');
        } else {
            [$matrix, $logoModules] = $this->verificationMatrix($url);
            $size = $matrix->size();
            $module = 5 / $size;
            $pdf->SetFillColor(0);
            for ($row = 0; $row < $size; $row++) {
                $start = null;
                for ($column = 0; $column <= $size; $column++) {
                    if ($column < $size && $matrix->check($column, $row)) {
                        $start ??= $column;
                    } elseif ($start !== null) {
                        // Evita líneas claras entre módulos por el redondeo de coordenadas de FPDF.
                        $pdf->Rect(15 + $start * $module, 7 + $row * $module, ($column - $start) * $module, $module + 0.001, 'F');
                        $start = null;
                    }
                }
            }
            if ($logoModules > 0) {
                $logoSize = ($logoModules - 2) * $module;
                $inset = (5 - $logoSize) / 2;
                $pdf->Image(dirname(__DIR__, 2) . '/public/assets/banca14-logo-qr.png', 15 + $inset, 7 + $inset, $logoSize, $logoSize, 'PNG');
            }
        }

        $this->rectangle($pdf, 15, 12.2, 5, 1.2, self::DARK);
        $this->cell($pdf, 15, 12.4, 5, 0.3, 'ID DE TRANSACCION', 8, self::ORANGE, 'C');
        $this->cell($pdf, 15, 12.8, 5, 0.4, $stpId, 11, self::WHITE, 'C', 'Courier', fit: true);
    }

    /** @return array{QRMatrix, int} */
    private function verificationMatrix(string $url): array
    {
        // En una caja de 5 cm, reserva el escudo para matrices con módulos de tamaño suficiente.
        $maxBrandedVersion = 20;
        $options = new QROptions(['eccLevel' => EccLevel::H, 'versionMin' => 4, 'versionMax' => $maxBrandedVersion]);
        try {
            $matrix = (new QRCode($options))->addByteSegment($url)->getQRMatrix();
        } catch (QRCodeDataException) {
            // Conserva el enlace completo si excede la capacidad de un QR con corrección H.
            return [(new QRCode())->addByteSegment($url)->getQRMatrix(), 0];
        }

        $minimum = $matrix->getVersion()->getVersionNumber();
        for ($number = $minimum; $number <= $maxBrandedVersion; $number++) {
            $version = new Version($number);
            $dimension = $version->getDimension();
            $center = intdiv($dimension, 2);
            $halfLogo = (int) floor($dimension * 0.085);
            foreach ($version->getAlignmentPattern() as $position) {
                // El patrón de alineación ocupa cinco módulos y debe quedar intacto.
                if (abs($position - $center) <= $halfLogo + 2) {
                    continue 2;
                }
            }
            if ($number !== $minimum) {
                $options->version = $number;
                $matrix = (new QRCode($options))->addByteSegment($url)->getQRMatrix();
            }
            $logoModules = 2 * $halfLogo + 1;
            return [$matrix->setLogoSpace($logoModules), $logoModules];
        }

        return [(new QRCode())->addByteSegment($url)->getQRMatrix(), 0];
    }

    private function footer(FPDF $pdf, string $date, string $time): void
    {
        $this->rectangle($pdf, 0, 24, 21.6, 4, self::DARK);
        $this->rectangle($pdf, 0, 24, 21.6, 0.2, self::ORANGE);
        $this->cell($pdf, 1, 24.6, 9, 0.4, 'INFORMACION IMPORTANTE', 10, self::ORANGE);
        $this->cell($pdf, 11, 24.6, 9, 0.4, 'COMPROBANTE ELECTRONICO DE PAGO (CEP)', 10, self::ORANGE);

        $pdf->SetFont('Arial', '', 9);
        $pdf->SetTextColor(...self::LIGHT_GRAY);
        $pdf->SetXY(1, 25.1);
        $pdf->MultiCell(9, 0.4, 'El envio de los fondos en la cuenta del beneficiario quedara efectuado en el transcurso del dia. El traspaso se encuentra en proceso de validacion y aplicacion.', 0, 'L');
        $pdf->SetXY(11, 25.1);
        $pdf->MultiCell(9, 0.4, 'Puede obtener su CEP oficial en la pagina del Banco de Mexico para validar esta transaccion.', 0, 'L');

        $pdf->SetDrawColor(51);
        $pdf->Line(1, 26.5, 20.6, 26.5);
        foreach ([['FECHA CREACION', $date], ['HORA CREACION', $time], ['HORA EJECUCION', $time]] as $index => [$label, $value]) {
            $x = 1 + 6.5 * $index;
            $this->cell($pdf, $x, 26.8, 6.5, 0.3, $label, 8, self::GRAY, 'C');
            $this->cell($pdf, $x, 27.2, 6.5, 0.4, $value, 10, self::ORANGE, 'C', 'Courier');
        }
    }

    /** @param array{int, int, int} $color */
    private function rectangle(FPDF $pdf, float $x, float $y, float $width, float $height, array $color): void
    {
        $pdf->SetFillColor(...$color);
        $pdf->Rect($x, $y, $width, $height, 'F');
    }

    /** @param array{int, int, int} $color */
    private function cell(
        FPDF $pdf, float $x, float $y, float $width, float $height, string $text, int $size,
        array $color = self::DARK, string $align = 'L', string $font = 'Arial', string $style = 'B', bool $fit = false,
    ): void {
        $text = mb_convert_encoding(str_replace(["\r", "\n", "\0"], ' ', $text), 'Windows-1252', 'UTF-8');
        $pdf->SetFont($font, $style, $size);
        if ($fit && $pdf->GetStringWidth($text) > $width - 0.2) {
            $pdf->SetFontSize($size * ($width - 0.2) / $pdf->GetStringWidth($text));
        }
        $pdf->SetTextColor(...$color);
        $pdf->SetXY($x, $y);
        $pdf->Cell($width, $height, $text, 0, 0, $align);
    }
}
