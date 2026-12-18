<?php use Banca\Core\View; ?>
<section class="panel">
    <div class="panel-head statement-head">
        <div><h2>Estado de cuenta</h2><p>Últimos 300 movimientos. El Excel incluye todos los registros de la cartera en el rango seleccionado.</p></div>
        <form class="statement-range" method="get" aria-label="Descargar estado de cuenta">
            <input type="hidden" name="route" value="/movements/statement">
            <label>Fecha de inicio
                <input type="date" name="from" value="<?= View::e($statementFrom) ?>" required>
            </label>
            <label>Fecha de fin
                <input type="date" name="to" value="<?= View::e($statementTo) ?>" required>
            </label>
            <button class="secondary" type="submit">Descargar estado</button>
        </form>
    </div>
    <?php require __DIR__ . '/partials-movements.php'; ?>
</section>

