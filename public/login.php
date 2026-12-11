<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

$authUser = currentUser();
if ($authUser) {
    $destination = ($authUser['role'] ?? 'client') === 'admin'
        ? 'admin.php'
        : ((int) ($authUser['is_verified'] ?? 0) === 1 ? 'index.php' : 'student_verification.php');
    header('Location: ' . $destination);
    exit;
}

$error = null;
$pdo = getDb();
$roleInput = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['role'] ?? 'client')
    : ($_GET['role'] ?? 'client');
$selectedRole = is_string($roleInput) && in_array($roleInput, ['client', 'admin'], true)
    ? $roleInput
    : 'client';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email_login') {
    csrfRequire();

    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $roleInput = $_POST['role'] ?? 'client';
    $email = is_string($emailInput) ? mb_strtolower(trim($emailInput)) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $role = is_string($roleInput) ? $roleInput : '';
    $user = false;

    if (in_array($role, ['client', 'admin'], true) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email AND role = :role LIMIT 1');
        $stmt->execute(['email' => $email, 'role' => $role]);
        $user = $stmt->fetch();
    }

    if (!$user
        || empty($user['password_hash'])
        || (int) ($user['is_active'] ?? 1) !== 1
        || !password_verify($password, $user['password_hash'])) {
        $error = 'Неверный email, пароль или тип аккаунта.';
    } else {
        loginSession((int) $user['id']);
        if ($role === 'admin') {
            header('Location: admin.php');
        } elseif ((int) ($user['is_verified'] ?? 0) !== 1) {
            header('Location: student_verification.php');
        } elseif ((int) $user['profile_completed'] === 1) {
            header('Location: index.php');
        } else {
            header('Location: profile.php');
        }
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Вход в аккаунт'), ENT_QUOTES, 'UTF-8') ?> — StudAUC</title>
        <link rel="stylesheet" href="assets.css">
</head>
<body>
    <p><a href="index.php">← <?= htmlspecialchars(t('На главную'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <h1><?= htmlspecialchars(t('Вход в аккаунт'), ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= htmlspecialchars(t('Войди как клиент или администратор. Тип аккаунта проверяется по данным учётной записи.'), ENT_QUOTES, 'UTF-8') ?></p>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars(t($error), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form class="box" method="POST">
        <input type="hidden" name="action" value="email_login">
        <?= csrfField() ?>
        <strong><?= htmlspecialchars(t('Вход по email и паролю'), ENT_QUOTES, 'UTF-8') ?></strong>
        <label for="role"><?= htmlspecialchars(t('Тип аккаунта:'), ENT_QUOTES, 'UTF-8') ?></label>
        <select id="role" name="role" required>
            <option value="client" <?= $selectedRole === 'client' ? 'selected' : '' ?>><?= htmlspecialchars(t('Клиент'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="admin" <?= $selectedRole === 'admin' ? 'selected' : '' ?>><?= htmlspecialchars(t('Администратор'), ENT_QUOTES, 'UTF-8') ?></option>
        </select>
        <input type="email" name="email" placeholder="<?= htmlspecialchars(t('Email'), ENT_QUOTES, 'UTF-8') ?>" required>
        <input type="password" name="password" placeholder="<?= htmlspecialchars(t('Пароль'), ENT_QUOTES, 'UTF-8') ?>" required>
        <button class="btn-primary" type="submit"><?= htmlspecialchars(t('Войти'), ENT_QUOTES, 'UTF-8') ?></button>
    </form>

    <p><?= htmlspecialchars(t('Нет аккаунта?'), ENT_QUOTES, 'UTF-8') ?> <a href="register.php"><?= htmlspecialchars(t('Зарегистрироваться'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <p><a href="login.php?role=admin"><?= htmlspecialchars(t('Войти в админ-панель'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>