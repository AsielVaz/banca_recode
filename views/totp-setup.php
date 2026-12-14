<?php
use Banca\Core\Csrf;
use Banca\Core\Flash;
use Banca\Core\Http;
use Banca\Core\View;
$flash = Flash::pull();
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#080808">
    <title>Configura el 2FA · Banca 14</title>
    <link rel="icon" href="assets/banca14-logo.png" type="image/png">
    <link rel="stylesheet" href="assets/app.css?v=<?= (int) filemtime(dirname(__DIR__) . '/public/assets/app.css') ?>">
</head>
<body class="login-page">
<main class="login-shell">
    <section class="login-card totp-setup" aria-labelledby="totp-title">
        <img class="login-logo" src="assets/banca14-logo.png" alt="Banca 14">
        <div class="login-heading"><h1 id="totp-title">Configura el 2FA</h1><span>Actívalo para acceder a tu cartera.</span></div>
        <?php if ($flash): ?><div class="alert <?= View::e($flash['type']) ?>" role="status"><?= View::e($flash['message']) ?></div><?php endif; ?>
        <?php require __DIR__ . '/totp-form.php'; ?>
        <div class="totp-actions">
            <form method="post" action="<?= View::e(Http::url('/security/totp/start')) ?>"><?= Csrf::field() ?><button class="secondary" type="submit">Generar otro QR</button></form>
            <form method="post" action="<?= View::e(Http::url('/logout')) ?>"><?= Csrf::field() ?><button class="secondary" type="submit">Cerrar sesión</button></form>
        </div>
    </section>
</main>
</body>
</html>
