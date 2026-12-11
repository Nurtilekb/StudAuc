<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm_logout'] ?? '') === '1') {
    csrfRequire();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: index.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Выход — Кампусный аукцион'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <form class="box logout-dialog" method="POST">
        <?= csrfField() ?>
        <div class="logout-icon" aria-hidden="true">↗</div>
        <h1><?= htmlspecialchars(t('Выйти из аккаунта?'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(t('Активные ставки и открытые страницы будут недоступны до следующего входа.'), ENT_QUOTES, 'UTF-8') ?></p>
        <div class="dialog-actions">
            <a class="btn btn-sec" href="index.php"><?= htmlspecialchars(t('Остаться'), ENT_QUOTES, 'UTF-8') ?></a>
            <button class="btn btn-danger" type="submit" name="confirm_logout" value="1"><?= htmlspecialchars(t('Выйти'), ENT_QUOTES, 'UTF-8') ?></button>
        </div>
    </form>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>