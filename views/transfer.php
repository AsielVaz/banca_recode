<?php use Banca\Core\Csrf; use Banca\Core\Http; use Banca\Core\View; ?>
<?php if (!$canTransfer): ?>
<div class="alert warning">Sólo una cartera líder asignada a un grupo puede realizar traspasos.</div>
<?php else: ?>
<section class="narrow panel"><div class="step">Traspaso interno</div><h2>Mover saldo a otra cartera</h2><p>El cargo y el abono se registran juntos en una sola transacción.</p>
<form method="post" action="<?= Http::url('/transfer') ?>" class="stack" data-lock-submit>
<?= Csrf::field() ?>
<div class="select-field">
    <label id="transfer-destination-label" for="transfer-destination">Cartera destino</label>
    <select id="transfer-destination" name="destination" required data-search-select data-search-placeholder="Buscar cartera por nombre">
        <option value="">Selecciona una cartera del grupo</option>
        <?php foreach ($clients as $client): ?>
        <option value="<?= (int) $client['id'] ?>"><?= View::e($client['nombre']) ?></option>
        <?php endforeach; ?>
    </select>
</div>
<label><span id="transfer-amount-label">Monto MXN</span><input name="amount" inputmode="decimal" placeholder="0.00" autocomplete="off" data-money-input data-money-max-cents="<?= $maximumAmountCents ?>" aria-labelledby="transfer-amount-label" aria-describedby="transfer-amount-limit" required><span class="field-status" data-money-limit-status role="status"></span></label>
<label>Concepto <span class="optional">Opcional</span><textarea name="detail" maxlength="500" rows="3" placeholder="Si lo dejas vacío se registrará como Deposito"></textarea></label>
<div class="summary-line" id="transfer-amount-limit"><span>Disponible para traspasar</span><strong>$<?= number_format($maximumAmountCents / 100, 2) ?></strong></div>
<button class="primary wide">Confirmar traspaso</button>
</form></section>
<?php endif; ?>

