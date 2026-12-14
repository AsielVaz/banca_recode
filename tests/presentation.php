<?php
declare(strict_types=1);

use Banca\Core\View;

require dirname(__DIR__) . '/src/bootstrap.php';

$cases = [
    '2026-11-19' => 'Jueves 19 de Noviembre del 2026',
    '2025-01-01 13:45:20' => 'Miércoles 1 de Enero del 2025',
    '2024-02-29' => 'Jueves 29 de Febrero del 2024',
    '' => 'Sin fecha',
    '0000-00-00' => 'Sin fecha',
];

foreach ($cases as $input => $expected) {
    if (View::date($input) !== $expected) {
        throw new RuntimeException("Formato de fecha incorrecto para {$input}.");
    }
}

$withdrawView = file_get_contents(dirname(__DIR__) . '/views/withdraw.php') ?: '';
if (preg_match('/<input(?=[^>]*name="concept")(?![^>]*\srequired(?:\s|>|=))[^>]*>/i', $withdrawView) !== 1) {
    throw new RuntimeException('El concepto del retiro continúa siendo obligatorio en el navegador.');
}

$withdrawal = [
    'folio' => 'PRUEBA-STP', 'fecha_creacion' => '2026-11-19', 'nombre' => 'Beneficiario de prueba',
    'banco' => 'Banco de prueba', 'clabe' => '012345678901234567', 'tarjeta' => '',
    'concepto' => 'Deposito', 'estado' => 'LQ', 'causa_devolucion' => '', 'cep' => '', 'pdf_url' => '#',
];
foreach (['partials-withdrawals', 'receipts'] as $template) {
    ob_start();
    View::render($template, ['withdrawals' => [
        ['monto' => '0.40'] + $withdrawal,
        ['monto' => '-0.40'] + $withdrawal,
    ]], false);
    $html = (string) ob_get_clean();
    if (substr_count($html, '<td class="number">$0.40</td>') !== 2) {
        throw new RuntimeException("El monto STP debe mostrarse sin signo ni color en {$template}.");
    }
}

ob_start();
View::render('totp-setup', ['pendingSecret' => 'CLAVEDEPRUEBA', 'qrImage' => null], false);
$setup = (string) ob_get_clean();
if (str_contains($setup, 'alt="QR para agregar') || !str_contains($setup, '<details open>')
    || !str_contains($setup, '<code>CLAVEDEPRUEBA</code>')) {
    throw new RuntimeException('El alta 2FA debe mostrar la clave manual cuando el QR no está disponible.');
}

echo "Presentación correcta: fechas en español, concepto SPEI opcional y montos STP neutros.\n";
