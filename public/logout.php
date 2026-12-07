<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm_logout'] ?? '') === '1') {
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
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Выход — Кампусный аукцион</title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <form class="box logout-dialog" method="POST">
        <div class="logout-icon" aria-hidden="true">↗</div>
        <h1>Выйти из аккаунта?</h1>
        <p>Активные ставки и открытые страницы будут недоступны до следующего входа.</p>
        <div class="dialog-actions">
            <a class="btn btn-sec" href="index.php">Остаться</a>
            <button class="btn btn-danger" type="submit" name="confirm_logout" value="1">Выйти</button>
        </div>
    </form>
</body>
</html>