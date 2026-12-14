<?php use Banca\Core\Http; use Banca\Core\View; ?>
<section class="panel">
    <div class="panel-head statement-head">
        <div><h2>Estado de cuenta</h2><p>Últimos 300 movimientos de la cartera. El Excel incluye los movimientos STP del mes en curso.</p></div>
        <a class="secondary button" href="<?= View::e(Http::url('/movements/statement')) ?>">Descargar estado</a>
    </div>
    <?php require __DIR__ . '/partials-movements.php'; ?>
</section>

