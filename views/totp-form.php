<?php use Banca\Core\Csrf; use Banca\Core\Http; use Banca\Core\View; ?>
<div class="totp-qr">
    <?php if ($qrImage !== null): ?>
        <p>Escanea el QR con tu aplicación de autenticación. El código QR vence en cinco minutos.</p>
        <img src="<?= View::e($qrImage) ?>" alt="QR para agregar Banca 14 a tu aplicación de autenticación" width="192" height="192">
    <?php else: ?>
        <p>El QR no está disponible. Ingresa la clave manualmente en tu aplicación de autenticación.</p>
    <?php endif; ?>
    <details<?= $qrImage === null ? ' open' : '' ?>>
        <summary>Ingresar la clave manualmente</summary>
        <code><?= View::e($pendingSecret) ?></code>
    </details>
</div>
<form method="post" action="<?= View::e(Http::url('/security/totp/enable')) ?>" class="stack">
    <?= Csrf::field() ?>
    <label>Código de tu aplicación<input name="totp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>
    <label>Contraseña de tu cuenta<input type="password" name="current_password" autocomplete="current-password" required></label>
    <button class="primary" type="submit">Confirmar y activar 2FA</button>
</form>
