<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

if (currentUser()) {
    header('Location: index.php');
    exit;
}

$error = null;
$pdo = getDb();

// Вход по Email и паролю
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email_login') {
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    if (!$user || empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
        $error = 'Неверный Email или пароль.';
    } else {
        $_SESSION['user_id'] = (int) $user['id'];
        if ((int) $user['profile_completed'] === 1) {
            header('Location: index.php');
        } else {
            header('Location: profile.php');
        }
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Вход — Кампусный аукцион</title>
        <link rel="stylesheet" href="assets.css">
</head>
<body>
    <p><a href="index.php">← На главную</a></p>
    <h1>Вход в аккаунт</h1>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form class="box" method="POST">
        <input type="hidden" name="action" value="email_login">
        <strong>Вход по Email и паролю</strong>
        <input type="email" name="email" placeholder="Email" required>
        <input type="password" name="password" placeholder="Пароль" required>
        <button class="btn-primary" type="submit">Войти</button>
    </form>

    <p>Нет аккаунта? <a href="register.php">Зарегистрироваться</a></p>
</body>
</html>