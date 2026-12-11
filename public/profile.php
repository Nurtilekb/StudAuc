<?php

declare(strict_types=1);
ob_start();

require_once __DIR__ . '/../config/auth.php';

$user = requireLogin();
$pdo = getDb();

$message = null;
$error = null;
$devCode = $_SESSION['dev_verify_code'] ?? ($user['verify_code'] ?? null);
$isEditing = isset($_GET['edit']) || isset($_POST['open_edit']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save_profile';

    if ($action === 'save_profile') {
        $isEditing = true;
        $fullName = trim($_POST['full_name'] ?? '');
        $university = trim($_POST['university'] ?? '');
        $campusZone = trim($_POST['campus_zone'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $verifyNote = trim($_POST['verify_note'] ?? '');

        $cleanPhone = preg_replace('/[\s\-\(\)]+/', '', $phone);
        $validPhone = (bool) preg_match('/^(\+996\d{9}|0\d{9})$/', $cleanPhone);

        if (mb_strlen($fullName) < 2 || $university === '' || $campusZone === '') {
            $error = t('Заполни имя, ВУЗ и кампус/район передачи вещей.');
        } elseif (!$validPhone) {
            $error = t('Укажи реальный номер телефона в формате +996700123456 или 0700123456.');
        } else {
            $wasCompleted = ((int) $user['profile_completed'] === 1);
            $isVerified = (int) $user['is_verified'];

            $stmt = $pdo->prepare('
                UPDATE users
                SET full_name = :full_name,
                    university = :university,
                    campus_zone = :campus_zone,
                    phone = :phone,
                    verify_note = :verify_note,
                    is_verified = :is_verified,
                    profile_completed = 1
                WHERE id = :id
            ');
            $stmt->execute([
                'full_name'   => $fullName,
                'university'  => $university,
                'campus_zone' => $campusZone,
                'phone'       => $cleanPhone,
                'verify_note' => $verifyNote,
                'is_verified' => $isVerified,
                'id'          => $user['id'],
            ]);

            $user = currentUser();
            $isEditing = false;

            if ((int) $user['email_verified'] === 1) {
                session_write_close();
                header('Location: ' . (isUserVerified($user) ? 'index.php?welcome=1' : 'student_verification.php'));
                exit;
            }

            $message = $wasCompleted
                ? t('Новые данные сохранены!')
                : t('Анкета сохранена! Теперь введи код и подтверди Email.');
        }
    } elseif ($action === 'verify_email') {
        $inputCode = trim($_POST['code'] ?? '');
        $expectedCode = (string) ($user['verify_code'] ?? ($_SESSION['dev_verify_code'] ?? ''));

        if ($inputCode !== '' && $expectedCode !== '' && hash_equals($expectedCode, $inputCode)) {
            $pdo->prepare('UPDATE users SET email_verified = 1, verify_code = NULL WHERE id = :id')
                ->execute(['id' => $user['id']]);
            unset($_SESSION['dev_verify_code']);

            $user = currentUser();

            if ((int) $user['profile_completed'] !== 1) {
                $message = t('Email подтверждён! Теперь заполни анкету ниже.');
                $isEditing = true;
            } else {
                session_write_close();
                header('Location: ' . (isUserVerified($user) ? 'index.php?welcome=1' : 'student_verification.php'));
                exit;
            }
        } else {
            $error = t('Неверный код подтверждения. Проверь цифры и попробуй снова.');
        }
    }
}

$profileDone = ((int) $user['profile_completed'] === 1);
$emailDone = ((int) $user['email_verified'] === 1);
$showForm = !$profileDone || $isEditing;
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Профиль — Кампусный аукцион'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <div class="top-nav">
        <a href="index.php">← <?= htmlspecialchars(t('На главную'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>

    <h1><?= htmlspecialchars(t('Профиль участника'), ENT_QUOTES, 'UTF-8') ?></h1>

    <?php if (!empty($_GET['registered'])): ?>
        <div class="ok"><?= htmlspecialchars(t('Аккаунт создан! Заполни анкету, а затем подтверди Email.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if (!empty($_GET['need_complete'])): ?>
        <div class="warn"><?= htmlspecialchars(t('Чтобы делать ставки или выставлять лоты, заверши заполнение анкеты и подтверди Email.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($message): ?>
        <div class="ok"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="profile-top">
            <?php if (!empty($user['avatar_url'])): ?>
                <img class="avatar" src="<?= htmlspecialchars($user['avatar_url']) ?>" alt="<?= htmlspecialchars(t('Фото профиля'), ENT_QUOTES, 'UTF-8') ?>">
            <?php else: ?>
                <div class="avatar-placeholder"><?= htmlspecialchars(mb_strtoupper(mb_substr($user['full_name'], 0, 1))) ?></div>
            <?php endif; ?>

            <div>
                <div style="font-size:20px; font-weight:700;"><?= htmlspecialchars($user['full_name']) ?></div>
                <div style="color:#64748b; font-size:14px; margin-top:2px;"><?= htmlspecialchars($user['email']) ?></div>
                <div class="badges">
                    <span class="badge <?= $profileDone ? 'badge-ok' : '' ?>">
                        <?= htmlspecialchars(t($profileDone ? 'Анкета заполнена' : 'Анкета не заполнена'), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <span class="badge <?= $emailDone ? 'badge-ok' : '' ?>">
                        <?= htmlspecialchars(t($emailDone ? 'Email подтверждён' : 'Email не подтверждён'), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <?php if ((int) $user['is_verified'] === 1): ?>
                        <span class="badge badge-info"><?= htmlspecialchars(t('Проверка пройдена'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-item">
                <div class="info-label"><?= htmlspecialchars(t('ВУЗ'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="info-value"><?= htmlspecialchars($user['university'] ?: t('Не указан'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label"><?= htmlspecialchars(t('Кампус / локация'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="info-value"><?= htmlspecialchars($user['campus_zone'] ?: t('Не указана'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label"><?= htmlspecialchars(t('Телефон'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="info-value"><?= htmlspecialchars($user['phone'] ?: t('Не указан'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label"><?= htmlspecialchars(t('Заметка для проверки'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="info-value"><?= htmlspecialchars($user['verify_note'] ?: t('Не указана'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>

        <?php if (($user['role'] ?? 'client') === 'client'): ?>
            <?php
            $verificationStatus = (string) ($user['verification_status'] ?? 'not_submitted');
            $verificationLabels = [
                'not_submitted' => 'Билет ещё не отправлен',
                'pending' => 'Студенческий билет ожидает проверки',
                'approved' => 'Студенческий билет подтверждён',
                'rejected' => 'Студенческий билет отклонён',
            ];
            ?>
            <div class="warn">
                <?= htmlspecialchars(t($verificationLabels[$verificationStatus] ?? 'Билет ещё не отправлен'), ENT_QUOTES, 'UTF-8') ?>
                <?php if ($verificationStatus !== 'approved'): ?>
                    <a href="student_verification.php"><?= htmlspecialchars(t('Проверить статус или отправить билет'), ENT_QUOTES, 'UTF-8') ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="profile-actions">
            <?php if ($profileDone && !$showForm): ?>
                <a class="btn btn-outline" href="profile.php?edit=1"><?= htmlspecialchars(t('Изменить данные'), ENT_QUOTES, 'UTF-8') ?></a>
            <?php endif; ?>
            <a class="btn btn-danger" href="logout.php"><?= htmlspecialchars(t('Выйти'), ENT_QUOTES, 'UTF-8') ?></a>
        </div>
    </div>

    <?php if ($showForm): ?>
        <form class="card form-stack" method="POST">
            <input type="hidden" name="action" value="save_profile">
            <h3><?= htmlspecialchars(t($profileDone ? 'Редактирование данных' : '1. Заполнение анкеты участника'), ENT_QUOTES, 'UTF-8') ?></h3>

            <input type="text" name="full_name" value="<?= htmlspecialchars($user['full_name'] ?? '') ?>" placeholder="<?= htmlspecialchars(t('Имя и фамилия'), ENT_QUOTES, 'UTF-8') ?>" required>
            <input type="text" name="university" value="<?= htmlspecialchars($user['university'] ?? '') ?>" placeholder="<?= htmlspecialchars(t('ВУЗ (например: КГТУ, КНУ, АУЦА)'), ENT_QUOTES, 'UTF-8') ?>" required>
            <input type="text" name="campus_zone" value="<?= htmlspecialchars($user['campus_zone'] ?? '') ?>" placeholder="<?= htmlspecialchars(t('Кампус или район (например: Политех, Джал, Центр)'), ENT_QUOTES, 'UTF-8') ?>" required>
            <input type="text" name="phone" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" placeholder="<?= htmlspecialchars(t('Телефон (+996700123456)'), ENT_QUOTES, 'UTF-8') ?>" required>
            <input type="text" name="verify_note" value="<?= htmlspecialchars($user['verify_note'] ?? '') ?>" placeholder="<?= htmlspecialchars(t('Telegram @username или заметка для проверки'), ENT_QUOTES, 'UTF-8') ?>">

            <button class="btn" type="submit">
                <?php if ($profileDone): ?>
                    <?= htmlspecialchars(t('Сохранить новые данные'), ENT_QUOTES, 'UTF-8') ?>
                <?php elseif (!$emailDone): ?>
                    <?= htmlspecialchars(t('Сохранить анкету и перейти к подтверждению Email'), ENT_QUOTES, 'UTF-8') ?>
                <?php else: ?>
                    <?= htmlspecialchars(t('Сохранить данные'), ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </button>
        </form>
    <?php endif; ?>

    <?php if (!$emailDone): ?>
        <form class="card form-stack" method="POST">
            <input type="hidden" name="action" value="verify_email">
            <h3><?= htmlspecialchars(t('2. Подтверждение Email'), ENT_QUOTES, 'UTF-8') ?></h3>
            <?php if ($devCode): ?>
                <div class="warn" style="margin-bottom:0;">
                    <?= htmlspecialchars(t('Тестовый код подтверждения (для локального сервера):'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) $devCode) ?></strong>
                </div>
            <?php endif; ?>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <input type="text" name="code" placeholder="<?= htmlspecialchars(t('Введи 6-значный код'), ENT_QUOTES, 'UTF-8') ?>" required style="flex:1; min-width:180px;">
                <button class="btn btn-green" type="submit"><?= htmlspecialchars(t('Подтвердить и войти на сайт'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </form>
    <?php endif; ?>

    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>