<?php use Banca\Core\Csrf; use Banca\Core\Http; use Banca\Core\View; ?>
<div class="totp-qr">
    <p>Escanea el QR con tu aplicación de autenticación. El código QR vence en cinco minutos.</p>
    <img src="<?= View::e(Http::url('/security/totp/qr')) ?>" alt="QR para agregar Banca 14 a tu aplicación de autenticación" width="192" height="192">
    <details>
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
