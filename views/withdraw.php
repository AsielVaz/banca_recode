<?php use Banca\Core\Csrf; use Banca\Core\Http; use Banca\Core\View; ?>
<?php if ($speiMode === 'disabled'): ?><div class="alert warning">El adaptador SPEI está deshabilitado. La captura funciona, pero no se enviará hasta configurar <code>SPEI_MODE</code>.</div><?php endif; ?>
<section class="narrow panel"><div class="step">Transferencia SPEI</div><h2>Datos del retiro</h2><p>Verifica cuidadosamente la cuenta y el beneficiario; el servidor volverá a validar saldo y 2FA.</p>
<form method="post" action="<?= Http::url('/withdraw') ?>" class="form-grid" data-withdraw-form data-bank-resolve-url="<?= Http::url('/bank/resolve') ?>">
<?= Csrf::field() ?>
<input type="hidden" name="operation" value="<?= View::e($operationToken) ?>">
<?php if ($contacts): ?>
<div class="select-field full">
    <label id="contact-picker-label" for="contact-picker">Usar contacto</label>
    <select id="contact-picker" data-search-select data-search-placeholder="Buscar por nombre o últimos 4 dígitos">
        <option value="">Capturar manualmente</option>
        <?php foreach ($contacts as $contact): ?>
        <option value="<?= (int) $contact['id'] ?>" data-name="<?= View::e($contact['nombre']) ?>" data-account="<?= View::e($contact['numero']) ?>" data-email="<?= View::e($contact['correo']) ?>" data-phone="<?= View::e($contact['telefono']) ?>" data-concept="<?= View::e($contact['concepto_pre']) ?>"><?= View::e($contact['nombre']) ?> · •••• <?= View::e(substr((string) $contact['numero'], -4)) ?></option>
        <?php endforeach; ?>
    </select>
</div>
<?php endif; ?>
<label class="full">Beneficiario<input name="name" maxlength="40" required></label>
<label class="full">Tarjeta (16) o CLABE (18)<input name="account" inputmode="numeric" minlength="16" maxlength="18" autocomplete="off" required><span class="optional">El banco se determina automáticamente y no puede seleccionarse manualmente.</span></label>
<label>Banco<input type="text" data-bank-display placeholder="Esperando tarjeta o CLABE" readonly required aria-describedby="bank-status"><span class="field-status operation-feedback" id="bank-status" data-bank-status role="status"><span class="operation-shield" aria-hidden="true"><img src="assets/banca14-logo.png" width="18" height="21" alt=""></span><span data-status-text>Ingresa los 16 o 18 dígitos para identificar el banco.</span></span></label>
<label><span id="withdraw-amount-label">Monto MXN</span><input name="amount" inputmode="decimal" placeholder="0.00" autocomplete="off" data-money-input data-money-max-cents="<?= $maximumAmountCents ?>" aria-labelledby="withdraw-amount-label" aria-describedby="withdraw-amount-limit" required><span class="field-status" data-money-limit-status role="status"></span></label>
<label class="full">Concepto <span class="optional">Opcional</span><input name="concept" maxlength="50" value="Deposito"><span class="optional">Puedes dejarlo vacío; se registrará automáticamente como Deposito. Sólo se conserva un valor distinto cuando contiene únicamente números.</span></label>
<label>Correo de aviso<input type="email" name="email"></label><label>Teléfono de aviso<input name="phone" maxlength="20"></label>
<label class="full">Código 2FA<input name="totp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
<div class="summary-line full" id="withdraw-amount-limit"><span>Monto máximo por retiro</span><strong>$<?= number_format($maximumAmountCents / 100, 2) ?></strong></div>
<div class="full withdraw-actions">
    <div class="operation-feedback operation-submit-status" data-withdraw-status role="status"><span class="operation-shield" aria-hidden="true"><img src="assets/banca14-logo.png" width="18" height="21" alt=""></span><span data-status-text></span></div>
    <button class="primary wide" type="submit">Autorizar retiro</button>
</div>
</form></section>

