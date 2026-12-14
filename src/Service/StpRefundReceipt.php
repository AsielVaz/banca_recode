<?php
declare(strict_types=1);

namespace Banca\Service;

use Banca\Core\Env;
use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;

final class StpRefundReceipt
{
    /** @param array<string, mixed> $refund */
    public function send(array $refund): bool
    {
        $recipient = trim((string) ($refund['correo'] ?? ''));
        $from = (string) Env::get('SECURITY_MAIL_FROM', 'no-reply@sistema14.com');
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $id = (int) $refund['withdrawal_id'];
        $amount = '$' . number_format((float) $refund['amount'], 2) . ' MXN';
        $mailer = new PHPMailer(true);
        $mailer->isMail();
        $mailer->UseSendmailOptions = false;
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($from, 'Banca 14');
        $mailer->addAddress($recipient);
        $mailer->MessageID = '<banca14-stp-refund-' . $id . '@' . substr(strrchr($from, '@'), 1) . '>';
        $mailer->Subject = 'Comprobante de devolución SPEI';
        $mailer->Body = "Se devolvieron {$amount} al saldo de tu cartera por un retiro SPEI que no se completó.\n\n"
            . "Folio del retiro {$refund['folio']}\n"
            . "Causa de la devolución\n{$refund['reason']}\n\nAdjuntamos el comprobante del abono.";
        $mailer->addStringAttachment($this->pdf($refund, $amount), "devolucion-stp-{$id}.pdf", PHPMailer::ENCODING_BASE64, 'application/pdf');
        return $mailer->send();
    }

    /** @param array<string, mixed> $refund */
    private function pdf(array $refund, string $amount): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $folio = $escape($refund['folio']);
        $wallet = $escape($refund['client_id']);
        $payment = $escape($refund['payment_id']);
        $date = $escape($refund['refunded_at']);
        $reason = nl2br($escape($refund['reason']));
        $amount = $escape($amount);
        $html = <<<HTML
        <!doctype html><html lang="es"><head><meta charset="utf-8"><style>
        body { font-family: "DejaVu Sans"; font-size: 11pt; color: #24211f; }
        h1 { font-size: 19pt; border-bottom: 2px solid #d65400; padding-bottom: 10pt; }
        th { text-align: left; padding: 6pt 10pt 6pt 0; }
        td { padding: 6pt; }
        p { word-wrap: break-word; }
        </style></head><body>
        <h1>Banca 14 · Comprobante de devolución SPEI</h1>
        <p>El importe del retiro se devolvió al saldo de la cartera.</p>
        <table>
        <tr><th>Importe abonado</th><td>{$amount}</td></tr>
        <tr><th>Folio del retiro</th><td>{$folio}</td></tr>
        <tr><th>Cartera</th><td>{$wallet}</td></tr>
        <tr><th>Movimiento del abono</th><td>{$payment}</td></tr>
        <tr><th>Fecha del abono (Ciudad de México)</th><td>{$date}</td></tr>
        </table>
        <h2>Causa de la devolución</h2><p>{$reason}</p>
        </body></html>
        HTML;

        $pdf = new Dompdf(new Options([
            'defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
        ]));
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('letter');
        $pdf->render();
        return $pdf->output();
    }
}
