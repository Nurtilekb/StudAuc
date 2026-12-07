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
            $error = 'Заполни имя, ВУЗ и кампус/район передачи вещей.';
        } elseif (!$validPhone) {
            $error = 'Укажи реальный номер телефона в формате +996700123456 или 0700123456.';
        } else {
            $wasCompleted = ((int) $user['profile_completed'] === 1);
            $isVerified = ((int) $user['is_verified'] === 1 || mb_strlen($verifyNote) >= 4) ? 1 : 0;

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
                header('Location: index.php?welcome=1');
                exit;
            }

            $message = $wasCompleted
                ? 'Новые данные сохранены!'
                : 'Анкета сохранена! Теперь введи код и подтверди Email.';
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
                $message = 'Email подтверждён! Теперь заполни анкету ниже.';
                $isEditing = true;
            } else {
                session_write_close();
                header('Location: index.php?welcome=1');
                exit;
            }
        } else {
            $error = 'Неверный код подтверждения. Проверь цифры и попробуй снова.';
        }
    }
}

$profileDone = ((int) $user['profile_completed'] === 1);
$emailDone = ((int) $user['email_verified'] === 1);
$showForm = !$profileDone || $isEditing;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Профиль — Кампусный аукцион</title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <div class="top-nav">
        <a href="index.php">← На главную</a>
        <a class="logout-link" href="logout.php">Выйти</a>
    </div>

    <h1>Профиль участника</h1>

    <?php if (!empty($_GET['registered'])): ?>
        <div class="ok">Аккаунт создан! Заполни анкету, а затем подтверди Email.</div>
    <?php endif; ?>

    <?php if (!empty($_GET['need_complete'])): ?>
        <div class="warn">Чтобы делать ставки или выставлять лоты, заверши заполнение анкеты и подтверди Email.</div>
    <?php endif; ?>

    <?php if ($message): ?>
        <div class="ok"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="profile-top">
            <?php if (!empty($user['avatar_url'])): ?>
                <img class="avatar" src="<?= htmlspecialchars($user['avatar_url']) ?>" alt="Фото профиля">
            <?php else: ?>
                <div class="avatar-placeholder"><?= htmlspecialchars(mb_strtoupper(mb_substr($user['full_name'], 0, 1))) ?></div>
            <?php endif; ?>

            <div>
                <div style="font-size:20px; font-weight:700;"><?= htmlspecialchars($user['full_name']) ?></div>
                <div style="color:#64748b; font-size:14px; margin-top:2px;"><?= htmlspecialchars($user['email']) ?></div>
                <div class="badges">
                    <span class="badge <?= $profileDone ? 'badge-ok' : '' ?>">
                        <?= $profileDone ? 'Анкета заполнена' : 'Анкета не заполнена' ?>
                    </span>
                    <span class="badge <?= $emailDone ? 'badge-ok' : '' ?>">
                        <?= $emailDone ? 'Email подтверждён' : 'Email не подтверждён' ?>
                    </span>
                    <?php if ((int) $user['is_verified'] === 1): ?>
                        <span class="badge badge-info">Проверка пройдена</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="info-grid">
            <div class="info-item">
                <div class="info-label">ВУЗ</div>
                <div class="info-value"><?= htmlspecialchars($user['university'] ?: 'Не указан') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Кампус / локация</div>
                <div class="info-value"><?= htmlspecialchars($user['campus_zone'] ?: 'Не указана') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Телефон</div>
                <div class="info-value"><?= htmlspecialchars($user['phone'] ?: 'Не указан') ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Заметка для проверки</div>
                <div class="info-value"><?= htmlspecialchars($user['verify_note'] ?: 'Не указана') ?></div>
            </div>
        </div>

        <?php if ($profileDone && !$showForm): ?>
            <div style="margin-top:16px;">
                <a class="btn btn-outline" href="profile.php?edit=1">Изменить данные</a>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($showForm): ?>
        <form class="card form-stack" method="POST">
            <input type="hidden" name="action" value="save_profile">
            <h3><?= $profileDone ? 'Редактирование данных' : '1. Заполнение анкеты участника' ?></h3>

            <input type="text" name="full_name" value="<?= htmlspecialchars($user['full_name'] ?? '') ?>" placeholder="Имя и фамилия" required>
            <input type="text" name="university" value="<?= htmlspecialchars($user['university'] ?? '') ?>" placeholder="ВУЗ (например: КГТУ, КНУ, АУЦА)" required>
            <input type="text" name="campus_zone" value="<?= htmlspecialchars($user['campus_zone'] ?? '') ?>" placeholder="Кампус или район (например: Политех, Джал, Центр)" required>
            <input type="text" name="phone" value="<?= htmlspecialchars($user['phone'] ?? '') ?>" placeholder="Телефон (+996700123456)" required>
            <input type="text" name="verify_note" value="<?= htmlspecialchars($user['verify_note'] ?? '') ?>" placeholder="Telegram @username или заметка для проверки">

            <button class="btn" type="submit">
                <?php if ($profileDone): ?>
                    Сохранить новые данные
                <?php elseif (!$emailDone): ?>
                    Сохранить анкету и перейти к подтверждению Email
                <?php else: ?>
                    Сохранить данные
                <?php endif; ?>
            </button>
        </form>
    <?php endif; ?>

    <?php if (!$emailDone): ?>
        <form class="card form-stack" method="POST">
            <input type="hidden" name="action" value="verify_email">
            <h3>2. Подтверждение Email</h3>
            <?php if ($devCode): ?>
                <div class="warn" style="margin-bottom:0;">
                    Тестовый код подтверждения (для локального сервера): <strong><?= htmlspecialchars((string) $devCode) ?></strong>
                </div>
            <?php endif; ?>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <input type="text" name="code" placeholder="Введи 6-значный код" required style="flex:1; min-width:180px;">
                <button class="btn btn-green" type="submit">Подтвердить и войти на сайт</button>
            </div>
        </form>
    <?php endif; ?>
</body>
</html>