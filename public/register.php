<?php

declare(strict_types=1);
ob_start();

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

$authUser = currentUser();
if ($authUser) {
    $destination = ($authUser['role'] ?? 'client') === 'admin'
        ? 'admin.php'
        : ((int) ($authUser['is_verified'] ?? 0) === 1 ? 'profile.php' : 'student_verification.php');
    header('Location: ' . $destination);
    exit;
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfRequire();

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
    } elseif (empty($_FILES['student_card']) || ($_FILES['student_card']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        $error = 'Загрузи фото студенческого билета.';
    } else {
        $studentCardPath = null;
        $avatarPath = null;
        try {
            $pdo = getDb();
            $check = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $check->execute(['email' => $email]);

            if ($check->fetch()) {
                $error = 'Пользователь с таким Email уже зарегистрирован.';
            } else {
                $studentCardPath = saveStudentCard($_FILES['student_card']);
                if (!empty($_FILES['avatar']) && ($_FILES['avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $avatarPath = saveUploadedImage($_FILES['avatar'], 'avatars');
                }
                $code = (string) random_int(100000, 999999);
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare('
                    INSERT INTO users (
                        full_name, email, password_hash, avatar_url, university, campus_zone,
                        email_verified, verify_code, profile_completed, student_card_path,
                        verification_status
                    ) VALUES (
                        :full_name, :email, :password_hash, :avatar_url, "", "",
                        0, :verify_code, 0, :student_card_path, "pending"
                    )
                ');
                $stmt->execute([
                    'full_name'     => $fullName,
                    'email'         => $email,
                    'password_hash' => $hash,
                    'avatar_url'    => $avatarPath,
                    'verify_code'   => $code,
                    'student_card_path' => $studentCardPath,
                ]);

                loginSession((int) $pdo->lastInsertId());
                $_SESSION['dev_verify_code'] = $code;

                session_write_close();
                header('Location: student_verification.php?registered=1');
                exit;
            }
        } catch (Throwable $e) {
            if ($studentCardPath !== null) {
                deleteStudentCard($studentCardPath);
            }
            if ($avatarPath !== null && preg_match('~^uploads/avatars/[a-f0-9]{24}\.(jpg|png|webp)$~', $avatarPath)) {
                $avatarFullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $avatarPath);
                if (is_file($avatarFullPath) && !unlink($avatarFullPath)) {
                    throw new RuntimeException('Не удалось удалить загруженное фото профиля.', 0, $e);
                }
            }
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Регистрация студента'), ENT_QUOTES, 'UTF-8') ?> — StudAUC</title>
        <link rel="stylesheet" href="assets.css">
</head>
<body>
    <p><a href="index.php">← <?= htmlspecialchars(t('На главную'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <h1><?= htmlspecialchars(t('Регистрация студента'), ENT_QUOTES, 'UTF-8') ?></h1>
    <div class="warn">
        <strong><?= htmlspecialchars(t('Регистрация здесь создаёт клиентский аккаунт.'), ENT_QUOTES, 'UTF-8') ?></strong>
        <?= htmlspecialchars(t('Администраторские права нельзя выбрать самостоятельно: после регистрации назначьте нужный email через команду'), ENT_QUOTES, 'UTF-8') ?>
        <code>C:\xampp\php\php.exe scripts\grant_admin.php your-email@example.com</code>.
        <?= htmlspecialchars(t('Затем войдите, выбрав «Администратор».')) ?>
        <a href="login.php?role=admin"><?= htmlspecialchars(t('Перейти ко входу администратора'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars(t($error), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input class="hp" type="text" name="website" tabindex="-1" autocomplete="off">

        <input type="text" name="full_name" placeholder="<?= htmlspecialchars(t('Имя и фамилия (например, Азамат)'), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>" required>
        <input type="email" name="email" placeholder="<?= htmlspecialchars(t('Email (например, student@gmail.com)'), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
        <input type="password" name="password" placeholder="<?= htmlspecialchars(t('Пароль (от 6 символов)'), ENT_QUOTES, 'UTF-8') ?>" required>
        <input type="password" name="password_confirm" placeholder="<?= htmlspecialchars(t('Повтори пароль'), ENT_QUOTES, 'UTF-8') ?>" required>

        <label class="file-box">
            <strong><?= htmlspecialchars(t('Фото студенческого билета (обязательно для ручной проверки):'), ENT_QUOTES, 'UTF-8') ?></strong><br><br>
            <input type="file" name="student_card" accept="image/jpeg,image/png,image/webp" required>
        </label>

        <label class="file-box">
            <strong><?= htmlspecialchars(t('Фото профиля (необязательно):'), ENT_QUOTES, 'UTF-8') ?></strong><br><br>
            <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp">
        </label>

        <p><?= htmlspecialchars(t('Фото билета доступно только администраторам и удаляется после решения о проверке.'), ENT_QUOTES, 'UTF-8') ?></p>
        <button type="submit"><?= htmlspecialchars(t('Создать аккаунт и отправить билет на проверку'), ENT_QUOTES, 'UTF-8') ?></button>
    </form>

    <p><?= htmlspecialchars(t('Уже есть аккаунт?'), ENT_QUOTES, 'UTF-8') ?> <a href="login.php"><?= htmlspecialchars(t('Войти'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>