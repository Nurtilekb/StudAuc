<?php

declare(strict_types=1);
ob_start();

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

$user = requireLogin();
if (($user['role'] ?? 'client') !== 'client') {
    http_response_code(403);
    exit(t('Эта страница доступна только студентам.'));
}

$pdo = getDb();
$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfRequire();

    if ((int) ($user['is_verified'] ?? 0) === 1) {
        $error = t('Проверка уже пройдена.');
    } else {
        $newCardPath = null;
        try {
            $newCardPath = saveStudentCard($_FILES['student_card'] ?? []);
            $stmt = $pdo->prepare("
                UPDATE users
                SET student_card_path = :student_card_path,
                    verification_status = 'pending',
                    student_verification_note = NULL
                WHERE id = :id AND role = 'client' AND is_verified = 0
            ");
            $stmt->execute([
                'student_card_path' => $newCardPath,
                'id' => (int) $user['id'],
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(t('Не удалось отправить билет на проверку.'));
            }
        } catch (RuntimeException $e) {
            if ($newCardPath !== null) {
                deleteStudentCard($newCardPath);
            }
            $error = $e->getMessage();
        }

        if ($error === null) {
            if (!empty($user['student_card_path'])) {
                try {
                    deleteStudentCard((string) $user['student_card_path']);
                } catch (RuntimeException $e) {
                    $error = $e->getMessage();
                }
            }
            $message = t('Фото студенческого билета отправлено на проверку.');
            $user = currentUser() ?? $user;
        }
    }
}

$status = (string) ($user['verification_status'] ?? 'not_submitted');
$statusLabels = [
    'not_submitted' => 'Билет ещё не отправлен',
    'pending' => 'Ожидает проверки администратора',
    'approved' => 'Студенческий билет подтверждён',
    'rejected' => 'Билет отклонён — загрузи другое фото',
];
$statusLabel = $statusLabels[$status] ?? $statusLabels['not_submitted'];
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Проверка студента — StudAUC'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <div class="top-nav">
        <a href="index.php">← <?= htmlspecialchars(t('На главную'), ENT_QUOTES, 'UTF-8') ?></a>
        <a class="btn btn-sec" href="logout.php"><?= htmlspecialchars(t('Выйти'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>

    <h1><?= htmlspecialchars(t('Проверка студенческого билета'), ENT_QUOTES, 'UTF-8') ?></h1>

    <?php if (!empty($_GET['registered'])): ?>
        <div class="ok"><?= htmlspecialchars(t('Аккаунт создан. После проверки билета администратор откроет доступ к функциям сайта.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (!empty($_GET['required'])): ?>
        <div class="warn"><?= htmlspecialchars(t('Для участия в торгах дождись подтверждения студенческого билета.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($message): ?>
        <div class="ok"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <section class="card">
        <p><strong><?= htmlspecialchars(t('Статус:'), ENT_QUOTES, 'UTF-8') ?></strong> <?= htmlspecialchars(t($statusLabel), ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($status === 'rejected' && !empty($user['student_verification_note'])): ?>
            <p class="warn"><?= htmlspecialchars((string) $user['student_verification_note'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <?php if ($status !== 'approved'): ?>
            <p><?= htmlspecialchars(t('Пока администратор не подтвердит билет, ставки, создание лотов и личные функции будут закрыты.'), ENT_QUOTES, 'UTF-8') ?></p>
            <form class="form-stack" method="POST" enctype="multipart/form-data">
                <?= csrfField() ?>
                <label for="student_card"><?= htmlspecialchars(t('Загрузи чёткое фото билета, где видны имя и срок действия. JPG, PNG или WEBP, до 5 МБ.'), ENT_QUOTES, 'UTF-8') ?></label>
                <input id="student_card" type="file" name="student_card" accept="image/jpeg,image/png,image/webp" required>
                <button class="btn" type="submit"><?= htmlspecialchars(t($status === 'pending' ? 'Заменить фото билета' : 'Отправить на проверку'), ENT_QUOTES, 'UTF-8') ?></button>
            </form>
        <?php endif; ?>
        <p><?= htmlspecialchars(t('Документ хранится вне публичной папки сайта и удаляется после решения администратора.'), ENT_QUOTES, 'UTF-8') ?></p>
        <p><a class="btn btn-sec" href="profile.php"><?= htmlspecialchars(t('Перейти к профилю и подтверждению Email'), ENT_QUOTES, 'UTF-8') ?></a></p>
    </section>

    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>
