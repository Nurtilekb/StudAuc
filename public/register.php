<?php

declare(strict_types=1);
ob_start();

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

if (currentUser()) {
    header('Location: profile.php');
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim($_POST['full_name'] ?? '');
    $email = mb_strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $passwordConfirm = $_POST['password_confirm'] ?? '';
    $honeypot = trim($_POST['website'] ?? '');
    if ($honeypot !== '') {
        $error = 'Подозрительная отправка формы. Попробуй ещё раз.';
    } elseif (mb_strlen($fullName) < 2) {
        $error = 'Укажи имя или никнейм (минимум 2 символа).';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Введи корректный Email.';
    } elseif (mb_strlen($password) < 6) {
        $error = 'Пароль должен быть не короче 6 символов.';
    } elseif ($password !== $passwordConfirm) {
        $error = 'Пароли не совпадают.';
    } elseif (empty($_FILES['avatar']) || ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $error = 'Загрузи своё фото (для проверки, что ты реальный студент).';
    } else {
        try {
            $pdo = getDb();
            $check = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $check->execute(['email' => $email]);

            if ($check->fetch()) {
                $error = 'Пользователь с таким Email уже зарегистрирован.';
            } else {
                $avatarPath = saveUploadedImage($_FILES['avatar'], 'avatars');
                $code = (string) random_int(100000, 999999);
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare('
                    INSERT INTO users (
                        full_name, email, password_hash, avatar_url, university, campus_zone,
                        email_verified, verify_code, profile_completed
                    ) VALUES (
                        :full_name, :email, :password_hash, :avatar_url, "", "",
                        0, :verify_code, 0
                    )
                ');
                $stmt->execute([
                    'full_name'     => $fullName,
                    'email'         => $email,
                    'password_hash' => $hash,
                    'avatar_url'    => $avatarPath,
                    'verify_code'   => $code,
                ]);

                $_SESSION['user_id'] = (int) $pdo->lastInsertId();
                $_SESSION['dev_verify_code'] = $code;

                session_write_close();
                header('Location: profile.php?registered=1');
                exit;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Регистрация — Кампусный аукцион</title>
        <link rel="stylesheet" href="assets.css">
</head>
<body>
    <p><a href="index.php">← На главную</a></p>
    <h1>Регистрация студента</h1>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <input class="hp" type="text" name="website" tabindex="-1" autocomplete="off">

        <input type="text" name="full_name" placeholder="Имя и фамилия (например, Азамат)" value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>" required>
        <input type="email" name="email" placeholder="Email (например, student@gmail.com)" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
        <input type="password" name="password" placeholder="Пароль (от 6 символов)" required>
        <input type="password" name="password_confirm" placeholder="Повтори пароль" required>

        <label class="file-box">
            <strong>Твоё фото (обязательно для проверки личности):</strong><br><br>
            <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" required>
        </label>

        <button type="submit">Создать аккаунт и перейти в профиль</button>
    </form>

    <p>Уже есть аккаунт? <a href="login.php">Войти</a></p>
</body>
</html>