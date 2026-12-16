<?php
use Banca\Core\Csrf;
use Banca\Core\Http;
use Banca\Service\BatchTemplateService;
?>
<?php if ($speiMode !== 'local_queue'): ?>
<div class="alert warning">Puedes validar la plantilla. Para autorizar sus retiros se requiere la cola SPEI local.</div>
<?php endif; ?>

<section class="panel batch-panel">
    <div class="batch-intro">
        <div>
            <p class="step">Retiro por plantilla</p>
            <h2>Carga la plantilla oficial</h2>
            <p>Al seleccionar el archivo se leerán los retiros y se determinará automáticamente el banco. Para tarjetas de 16 dígitos se consulta el servicio original de Sistema 14.</p>
        </div>
        <a class="secondary button template-download" href="<?= Http::url('/batch/template') ?>" download="plantilla.xls">Descargar plantilla XLS</a>
    </div>

    <form method="post" action="<?= Http::url('/batch') ?>" enctype="multipart/form-data" class="batch-form" data-batch-form data-preview-url="<?= Http::url('/batch/preview') ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="operation" value="">
        <label class="file-drop" for="batch-file">
            <span class="file-drop-title">Seleccionar plantilla.xls</span>
            <span class="file-drop-copy" data-file-label>Archivo XLS original · máximo <?= BatchTemplateService::MAX_ROWS ?> retiros</span>
            <input id="batch-file" type="file" name="file" accept=".xls,application/vnd.ms-excel" required>
        </label>

        <div class="batch-status operation-feedback" data-batch-status role="status">
            <span class="operation-shield" aria-hidden="true"><img src="assets/banca14-logo.png" width="18" height="21" alt=""></span>
            <span data-status-text>Selecciona el archivo para cargar su información.</span>
        </div>

        <div class="batch-preview" data-batch-preview hidden>
            <div class="batch-summary" aria-label="Resumen de la plantilla">
                <article><span>Saldo previo</span><strong data-summary-balance>$0.00</strong></article>
                <article><span>Saldo posterior</span><strong data-summary-after>$0.00</strong></article>
                <article><span>Total a retirar</span><strong data-summary-total>$0.00</strong></article>
                <article><span>Retiros cargados</span><strong data-summary-count>0</strong></article>
            </div>

            <div class="table-wrap batch-table-wrap" tabindex="0" role="region" aria-label="Detalle de los retiros por plantilla">
                <table>
                    <thead><tr><th>#</th><th>Beneficiario</th><th>Tarjeta / CLABE</th><th>Banco</th><th>Teléfono</th><th class="number">Monto</th><th>Validación</th></tr></thead>
                    <tbody data-batch-rows></tbody>
                </table>
            </div>
        </div>

        <div class="batch-authorize">
            <label class="batch-alternate-email">Correo alterno de envío (opcional)
                <input type="email" name="email_alterno" maxlength="200" autocomplete="email" aria-describedby="batch-alternate-email-hint" disabled>
                <small id="batch-alternate-email-hint">Se aplica a todos los retiros de la plantilla.</small>
            </label>
            <label>Código 2FA
                <input name="totp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required disabled data-batch-totp>
            </label>
            <button class="primary" type="submit" disabled data-batch-submit>Procesar retiros</button>
            <div class="operation-feedback operation-submit-status" data-batch-submit-status role="status">
                <span class="operation-shield" aria-hidden="true"><img src="assets/banca14-logo.png" width="18" height="21" alt=""></span><span data-status-text></span>
            </div>
        </div>
    </form>
</section>

