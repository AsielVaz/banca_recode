<?php use Banca\Core\View; ?>
<section class="panel receipts-panel">
    <div class="panel-head">
        <div><h2>Transferencias SPEI</h2><p>Seguimiento, estado y comprobante CEP.</p></div>
    </div>
    <div class="table-wrap">
        <table class="receipts-table" role="table" aria-label="Retiros SPEI">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">Folio / fecha y hora</th>
                    <th scope="col" role="columnheader">Beneficiario / cuenta</th>
                    <th scope="col" role="columnheader">Concepto</th>
                    <th scope="col" role="columnheader">Estado</th>
                    <th scope="col" role="columnheader" class="number">Monto</th>
                    <th scope="col" role="columnheader">Comprobantes</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                <?php foreach ($withdrawals as $withdrawal):
                    $account = $withdrawal['clabe'] ?: $withdrawal['tarjeta'];
                    $status = $withdrawal['estado'] ?: $withdrawal['status'];
                    $statusStyle = match (strtoupper(trim((string) $status))) {
                        'LQ' => 'receipt-status-settled',
                        'D', 'DEVUELTO' => 'receipt-status-returned',
                        default => 'receipt-status-neutral',
                    };
                    ?>
                    <tr role="row">
                        <td class="receipt-reference" role="cell">
                            <code><?= View::e($withdrawal['folio'] ?: $withdrawal['id']) ?></code>
                            <small><?= View::e(View::date($withdrawal['fecha_creacion'], withTime: true)) ?></small>
                        </td>
                        <td class="receipt-beneficiary" role="cell">
                            <strong><?= View::e($withdrawal['nombre']) ?></strong>
                            <small>•••• <?= View::e(substr((string) $account, -4)) ?> · <?= View::e($withdrawal['banco'] ?: $withdrawal['institucion']) ?></small>
                        </td>
                        <td class="receipt-concept" role="cell"><?= View::e($withdrawal['concepto']) ?></td>
                        <td class="receipt-state" role="cell">
                            <span class="badge <?= $statusStyle ?>"><?= View::e($status) ?></span>
                            <?php if ($withdrawal['causa_devolucion']): ?>
                                <small class="negative"><?= View::e($withdrawal['causa_devolucion']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="number">$<?= number_format(abs((float) $withdrawal['monto']), 2) ?></td>
                        <td class="receipt-documents" role="cell">
                            <div class="receipt-actions">
                                <?php if ($withdrawal['cep']): ?>
                                    <a class="secondary button" href="<?= View::e($withdrawal['cep']) ?>" target="_blank" rel="noopener noreferrer">Abrir en Banxico</a>
                                <?php else: ?>
                                    <span class="receipt-pending">Banxico pendiente</span>
                                <?php endif; ?>
                                <a class="secondary button receipt-pdf" href="<?= View::e($withdrawal['pdf_url']) ?>" target="_blank" rel="noopener noreferrer">Abrir PDF</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($withdrawals === []): ?>
                    <tr class="receipt-empty-row" role="row"><td colspan="6" class="empty" role="cell">Aún no hay retiros.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
