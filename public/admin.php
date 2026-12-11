<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

$admin = requireAdmin();
csrfRequire();

$message = null;
$error = null;

$pdo = getDb();

$action = $_POST['action'] ?? '';

if ($action === 'create_ad') {
    $title = trim((string) ($_POST['ad_title'] ?? ''));
    $description = trim((string) ($_POST['ad_description'] ?? ''));
    $targetUrl = trim((string) ($_POST['target_url'] ?? ''));
    $targetScheme = strtolower((string) parse_url($targetUrl, PHP_URL_SCHEME));

    if ($title === '' || mb_strlen($title) > 120 || $description === '' || mb_strlen($description) > 2000) {
        $error = 'Заполни корректный заголовок и текст рекламы.';
    } elseif ($targetUrl !== '' && (
        mb_strlen($targetUrl) > 2048
        || filter_var($targetUrl, FILTER_VALIDATE_URL) === false
        || !in_array($targetScheme, ['http', 'https'], true)
    )) {
        $error = 'Ссылка должна быть абсолютной ссылкой HTTP или HTTPS.';
    } else {
        $imagePath = null;
        if (isset($_FILES['ad_image']) && $_FILES['ad_image']['error'] !== UPLOAD_ERR_NO_FILE) {
            try {
                $imagePath = saveUploadedImage($_FILES['ad_image'], 'ads');
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        if ($error === null) {
            try {
                $stmt = $pdo->prepare('
                    INSERT INTO advertisements (title, description, image_path, target_url, created_by)
                    VALUES (:title, :description, :image_path, :target_url, :created_by)
                ');
                $stmt->execute([
                    'title' => $title,
                    'description' => $description,
                    'image_path' => $imagePath,
                    'target_url' => $targetUrl !== '' ? $targetUrl : null,
                    'created_by' => (int) $admin['id'],
                ]);
                $message = 'Реклама добавлена.';
            } catch (Throwable $e) {
                if ($imagePath !== null) {
                    $imageFullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $imagePath);
                    if (is_file($imageFullPath) && !unlink($imageFullPath)) {
                        throw new RuntimeException('Не удалось удалить загруженный файл рекламы.', 0, $e);
                    }
                }
                throw $e;
            }
        }
    }
} elseif ($action === 'toggle_ad') {
    $adId = filter_var($_POST['ad_id'] ?? null, FILTER_VALIDATE_INT);
    $active = filter_var($_POST['is_active'] ?? null, FILTER_VALIDATE_INT);

    if (!$adId || $adId < 1 || !in_array($active, [0, 1], true)) {
        $error = 'Не удалось изменить объявление.';
    } else {
        $stmt = $pdo->prepare('UPDATE advertisements SET is_active = :is_active WHERE id = :id');
        $stmt->execute(['is_active' => $active, 'id' => $adId]);
        $check = $pdo->prepare('SELECT is_active FROM advertisements WHERE id = :id');
        $check->execute(['id' => $adId]);
        $currentStatus = $check->fetchColumn();

        if ($currentStatus === false) {
            $error = 'Объявление не найдено.';
        } else {
            $message = (int) $currentStatus === 1 ? 'Объявление включено.' : 'Объявление скрыто.';
        }
    }
} elseif ($action === 'delete_ad') {
    $adId = filter_var($_POST['ad_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$adId || $adId < 1) {
        $error = 'Не удалось удалить объявление.';
    } else {
        $findAd = $pdo->prepare('SELECT image_path FROM advertisements WHERE id = :id');
        $findAd->execute(['id' => $adId]);
        $imagePath = $findAd->fetchColumn();

        if ($imagePath === false) {
            $error = 'Объявление не найдено.';
        } else {
            $pdo->prepare('DELETE FROM advertisements WHERE id = :id')->execute(['id' => $adId]);
            if (is_string($imagePath) && preg_match('~^uploads/ads/[a-f0-9]{24}\\.(jpg|png|webp)$~', $imagePath)) {
                $imageFullPath = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'ads' . DIRECTORY_SEPARATOR . basename($imagePath);
                if (is_file($imageFullPath) && !unlink($imageFullPath)) {
                    $error = 'Не удалось удалить файл рекламы.';
                }
            }
            if ($error === null) {
                $message = 'Объявление удалено.';
            }
        }
    }
} elseif ($action === 'approve_student' || $action === 'reject_student') {
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$studentId || $studentId < 1) {
        $error = 'Не удалось определить участника.';
    } else {
        $studentStmt = $pdo->prepare("
            SELECT student_card_path
            FROM users
            WHERE id = :id
              AND role = 'client'
              AND verification_status = 'pending'
              AND is_verified = 0
        ");
        $studentStmt->execute(['id' => $studentId]);
        $studentCardPath = $studentStmt->fetchColumn();

        if (!is_string($studentCardPath) || $studentCardPath === '') {
            $error = 'Заявка не найдена или в ней нет студенческого билета.';
        } else {
            $decisionNote = trim((string) ($_POST['verification_note'] ?? ''));
            if ($action === 'reject_student' && mb_strlen($decisionNote) > 255) {
                $error = 'Причина отклонения должна содержать не более 255 символов.';
            } else {
                $approved = $action === 'approve_student';
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET is_verified = :is_verified,
                        verification_status = :verification_status,
                        student_verification_note = :student_verification_note
                    WHERE id = :id
                      AND role = 'client'
                      AND verification_status = 'pending'
                      AND is_verified = 0
                ");
                $stmt->execute([
                    'is_verified' => $approved ? 1 : 0,
                    'verification_status' => $approved ? 'approved' : 'rejected',
                    'student_verification_note' => $approved || $decisionNote === '' ? null : $decisionNote,
                    'id' => $studentId,
                ]);

                if ($stmt->rowCount() !== 1) {
                    $error = 'Заявка уже обработана или больше не доступна.';
                } else {
                    try {
                        deleteStudentCard($studentCardPath);
                        $pdo->prepare('UPDATE users SET student_card_path = NULL WHERE id = :id')
                            ->execute(['id' => $studentId]);
                        $message = $approved
                            ? 'Студент подтверждён, доступ открыт.'
                            : 'Заявка отклонена. Студент сможет отправить другое фото.';
                    } catch (RuntimeException $e) {
                        $error = $approved
                            ? 'Студент подтверждён, но приватную копию билета удалить не удалось.'
                            : 'Заявка отклонена, но приватную копию билета удалить не удалось.';
                    }
                }
            }
        }
    }
} elseif (($_POST['action'] ?? '') === 'set_client_access') {
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
    $activeInput = $_POST['is_active'] ?? null;
    $active = filter_var($activeInput, FILTER_VALIDATE_INT);
    $currentStatus = null;

    if (!$studentId || $studentId < 1 || !in_array($active, [0, 1], true)) {
        $error = 'Не удалось изменить доступ к аккаунту.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE users
            SET is_active = :is_active
            WHERE id = :id AND role = 'client'
        ");
        $stmt->execute(['is_active' => $active, 'id' => $studentId]);

        $check = $pdo->prepare("SELECT is_active FROM users WHERE id = :id AND role = 'client'");
        $check->execute(['id' => $studentId]);
        $currentStatus = $check->fetchColumn();

        if ($currentStatus === false) {
            $error = 'Клиент не найден.';
        } elseif ((int) $currentStatus === $active) {
            $currentStatus = (int) $currentStatus;
            $message = $active === 1 ? 'Доступ к аккаунту включён.' : 'Доступ к аккаунту заблокирован.';
        } else {
            $error = 'Не удалось сохранить статус аккаунта.';
        }
    }

    if (($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        if ($error !== null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => t($error)], JSON_UNESCAPED_UNICODE);
        } else {
            $isActive = $currentStatus === 1;
            echo json_encode([
                'ok' => true,
                'is_active' => $isActive,
                'status_label' => t($isActive ? 'Доступ открыт' : 'Доступ закрыт'),
                'button_label' => t($isActive ? 'Заблокировать' : 'Разблокировать'),
                'message' => t((string) $message),
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
}

$searchInput = $_GET['q'] ?? '';
$search = is_string($searchInput) ? trim($searchInput) : '';
$clientSql = "
    SELECT id, full_name, email, university, campus_zone,
           profile_completed, email_verified, is_verified, is_active, created_at,
           verification_status, student_card_path, student_verification_note
    FROM users
    WHERE role = 'client'
";
$clientParams = [];

if ($search !== '') {
    $clientSql .= "
      AND (
          full_name LIKE :name
          OR email LIKE :email
          OR university LIKE :university
      )
    ";
    $searchValue = '%' . $search . '%';
    $clientParams = [
        'name' => $searchValue,
        'email' => $searchValue,
        'university' => $searchValue,
    ];
}

$clientSql .= " ORDER BY CASE WHEN verification_status = 'pending' THEN 0 ELSE 1 END, created_at DESC LIMIT 100";
$clientsStmt = $pdo->prepare($clientSql);
$clientsStmt->execute($clientParams);
$clients = $clientsStmt->fetchAll();

$stats = [
    'clients' => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'client'")->fetchColumn(),
    'pending' => (int) $pdo->query("
        SELECT COUNT(*)
        FROM users
        WHERE role = 'client'
          AND verification_status = 'pending'
          AND student_card_path IS NOT NULL
          AND is_verified = 0
    ")->fetchColumn(),
    'blocked' => (int) $pdo->query("
        SELECT COUNT(*) FROM users WHERE role = 'client' AND is_active = 0
    ")->fetchColumn(),
    'active_lots' => (int) $pdo->query("
        SELECT COUNT(*) FROM lots WHERE status = 'active' AND ends_at > NOW()
    ")->fetchColumn(),
];

$advertisements = $pdo->query('
    SELECT id, title, description, image_path, target_url, is_active, created_at
    FROM advertisements
    ORDER BY created_at DESC, id DESC
    LIMIT 50
')->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Панель администратора — StudAUC'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css?v=admin-ad-collapse">
</head>
<body>
    <div class="top-nav">
        <a href="index.php">← <?= htmlspecialchars(t('На сайт'), ENT_QUOTES, 'UTF-8') ?></a>
        <a class="btn btn-sec" href="logout.php"><?= htmlspecialchars(t('Выйти'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
    <h1><?= htmlspecialchars(t('Панель администратора'), ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= htmlspecialchars(t('Здравствуйте,'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $admin['full_name'], ENT_QUOTES, 'UTF-8') ?>.</p>

    <?php if ($message): ?>
        <div class="ok"><?= htmlspecialchars(t($message), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="err"><?= htmlspecialchars(t($error), ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <section class="admin-stats" aria-label="<?= htmlspecialchars(t('Сводка проекта'), ENT_QUOTES, 'UTF-8') ?>">
        <div class="admin-stat"><span><?= htmlspecialchars(t('Клиенты'), ENT_QUOTES, 'UTF-8') ?></span><strong><?= $stats['clients'] ?></strong></div>
        <div class="admin-stat"><span><?= htmlspecialchars(t('Проверка студентов'), ENT_QUOTES, 'UTF-8') ?></span><strong><?= $stats['pending'] ?></strong></div>
        <div class="admin-stat"><span><?= htmlspecialchars(t('Заблокированы'), ENT_QUOTES, 'UTF-8') ?></span><strong data-stat="blocked"><?= $stats['blocked'] ?></strong></div>
        <div class="admin-stat"><span><?= htmlspecialchars(t('Активные лоты'), ENT_QUOTES, 'UTF-8') ?></span><strong><?= $stats['active_lots'] ?></strong></div>
    </section>

    <section class="card admin-advertisements">
        <h2><?= htmlspecialchars(t('Реклама'), ENT_QUOTES, 'UTF-8') ?></h2>
        <details class="admin-ad-create" <?= $action === 'create_ad' && $error !== null ? 'open' : '' ?>>
            <summary class="btn"><?= htmlspecialchars(t('Добавить рекламу'), ENT_QUOTES, 'UTF-8') ?></summary>
            <form class="admin-ad-form" method="POST" enctype="multipart/form-data">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_ad">
                <label>
                    <?= htmlspecialchars(t('Заголовок объявления'), ENT_QUOTES, 'UTF-8') ?>
                    <input type="text" name="ad_title" maxlength="120" required>
                </label>
                <label>
                    <?= htmlspecialchars(t('Текст объявления'), ENT_QUOTES, 'UTF-8') ?>
                    <textarea name="ad_description" rows="3" maxlength="2000" required></textarea>
                </label>
                <label>
                    <?= htmlspecialchars(t('Ссылка (необязательно)'), ENT_QUOTES, 'UTF-8') ?>
                    <input type="url" name="target_url" maxlength="2048" placeholder="https://example.com">
                </label>
                <label>
                    <?= htmlspecialchars(t('Изображение баннера (необязательно; JPG, PNG или WEBP)'), ENT_QUOTES, 'UTF-8') ?>
                    <input type="file" name="ad_image" accept="image/jpeg,image/png,image/webp">
                </label>
                <button type="submit"><?= htmlspecialchars(t('Сохранить объявление'), ENT_QUOTES, 'UTF-8') ?></button>
            </form>
        </details>

        <?php if ($advertisements === []): ?>
            <p><?= htmlspecialchars(t('Пока нет объявлений.'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
            <?php foreach ($advertisements as $advertisement): ?>
                <div class="admin-ad-row">
                    <?php if (!empty($advertisement['image_path'])): ?>
                        <img src="<?= htmlspecialchars($advertisement['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="">
                    <?php endif; ?>
                    <div class="admin-ad-info">
                        <strong><?= htmlspecialchars($advertisement['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <p><?= htmlspecialchars($advertisement['description'], ENT_QUOTES, 'UTF-8') ?></p>
                        <span class="badge <?= (int) $advertisement['is_active'] === 1 ? 'badge-ok' : 'badge-danger' ?>">
                            <?= htmlspecialchars(t((int) $advertisement['is_active'] === 1 ? 'Активно' : 'Неактивно'), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <div class="admin-actions">
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_ad">
                            <input type="hidden" name="ad_id" value="<?= (int) $advertisement['id'] ?>">
                            <input type="hidden" name="is_active" value="<?= (int) $advertisement['is_active'] === 1 ? '0' : '1' ?>">
                            <button class="<?= (int) $advertisement['is_active'] === 1 ? 'btn-sec' : 'btn-green' ?>" type="submit">
                                <?= htmlspecialchars(t((int) $advertisement['is_active'] === 1 ? 'Выключить' : 'Включить'), ENT_QUOTES, 'UTF-8') ?>
                            </button>
                        </form>
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="delete_ad">
                            <input type="hidden" name="ad_id" value="<?= (int) $advertisement['id'] ?>">
                            <button class="btn-danger" type="submit"><?= htmlspecialchars(t('Удалить'), ENT_QUOTES, 'UTF-8') ?></button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2><?= htmlspecialchars(t('Клиенты и доступ'), ENT_QUOTES, 'UTF-8') ?></h2>
        <form class="admin-search" method="GET">
            <label for="q"><?= htmlspecialchars(t('Поиск по имени, email или ВУЗу'), ENT_QUOTES, 'UTF-8') ?></label>
            <div class="admin-search-row">
                <input id="q" name="q" type="search" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= htmlspecialchars(t('Введите запрос'), ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit"><?= htmlspecialchars(t('Найти'), ENT_QUOTES, 'UTF-8') ?></button>
                <?php if ($search !== ''): ?>
                    <a class="btn btn-sec" href="admin.php"><?= htmlspecialchars(t('Сбросить'), ENT_QUOTES, 'UTF-8') ?></a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($clients === []): ?>
            <p><?= htmlspecialchars(t('Клиенты по этому запросу не найдены.'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
            <?php foreach ($clients as $student): ?>
                <div class="admin-user-row">
                    <div class="admin-user-info">
                        <strong><?= htmlspecialchars($student['full_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <p>
                            <?= htmlspecialchars($student['email'], ENT_QUOTES, 'UTF-8') ?> ·
                            <?= htmlspecialchars($student['university'] ?: t('ВУЗ не указан'), ENT_QUOTES, 'UTF-8') ?> ·
                            <?= htmlspecialchars($student['campus_zone'] ?: t('Локация не указана'), ENT_QUOTES, 'UTF-8') ?>
                        </p>
                        <div class="admin-statuses">
                            <span class="badge client-access-status <?= (int) $student['is_active'] === 1 ? 'badge-ok' : 'badge-danger' ?>">
                                <?= htmlspecialchars(t((int) $student['is_active'] === 1 ? 'Доступ открыт' : 'Доступ закрыт'), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <?php
                            $verificationLabels = [
                                'not_submitted' => 'Билет не загружен',
                                'pending' => 'Ожидает проверки',
                                'approved' => 'Студент подтверждён',
                                'rejected' => 'Заявка отклонена',
                            ];
                            $verificationStatus = (string) ($student['verification_status'] ?? 'not_submitted');
                            ?>
                            <span class="badge <?= $verificationStatus === 'approved' ? 'badge-ok' : ($verificationStatus === 'rejected' ? 'badge-danger' : 'badge-info') ?>">
                                <?= htmlspecialchars(t($verificationLabels[$verificationStatus] ?? 'Билет не загружен'), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <?php if (!empty($student['student_verification_note'])): ?>
                                <span><?= htmlspecialchars((string) $student['student_verification_note'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="admin-actions">
                        <?php if (!empty($student['student_card_path'])): ?>
                            <a class="btn btn-sec" href="student_card.php?id=<?= (int) $student['id'] ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t('Посмотреть билет'), ENT_QUOTES, 'UTF-8') ?></a>
                        <?php endif; ?>
                        <?php if ($verificationStatus === 'pending' && !empty($student['student_card_path'])): ?>
                            <form method="POST">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="approve_student">
                                <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                <button class="btn-green" type="submit"><?= htmlspecialchars(t('Подтвердить и открыть доступ'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                            <form method="POST">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reject_student">
                                <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                <input type="text" name="verification_note" maxlength="255" placeholder="<?= htmlspecialchars(t('Причина отклонения (необязательно)'), ENT_QUOTES, 'UTF-8') ?>">
                                <button class="btn-danger" type="submit"><?= htmlspecialchars(t('Отклонить билет'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        <?php endif; ?>
                        <form class="client-access-form" method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="set_client_access">
                            <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                            <input type="hidden" name="is_active" value="<?= (int) $student['is_active'] === 1 ? '0' : '1' ?>">
                            <button class="<?= (int) $student['is_active'] === 1 ? 'btn-danger' : 'btn-green' ?>" type="submit">
                                <?= htmlspecialchars(t((int) $student['is_active'] === 1 ? 'Заблокировать' : 'Разблокировать'), ENT_QUOTES, 'UTF-8') ?>
                            </button>
                        </form>
                        <span class="client-access-feedback" role="status" aria-live="polite"></span>
                    </div>
                </div>
            <?php endforeach; ?>
            <p class="admin-list-note"><?= htmlspecialchars(t('Показаны последние 100 клиентов. Блокировка запрещает вход в аккаунт, но не удаляет его данные.'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
    </section>

    <script>
        document.querySelectorAll('.client-access-form').forEach((form) => {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();

                const button = form.querySelector('button[type="submit"]');
                const row = form.closest('.admin-user-row');
                const status = row.querySelector('.client-access-status');
                const feedback = row.querySelector('.client-access-feedback');
                const previouslyActive = status.classList.contains('badge-ok');
                button.disabled = true;
                feedback.textContent = '';
                feedback.className = 'client-access-feedback';

                try {
                    const formData = new FormData(form);
                    formData.set('ajax', '1');
                    const response = await fetch(window.location.href, {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        body: formData
                    });
                    const result = await response.json();

                    if (!response.ok || !result.ok) {
                        throw new Error(result.error || 'Не удалось изменить доступ к аккаунту.');
                    }

                    status.textContent = result.status_label;
                    status.classList.toggle('badge-ok', result.is_active);
                    status.classList.toggle('badge-danger', !result.is_active);
                    button.textContent = result.button_label;
                    button.classList.toggle('btn-danger', result.is_active);
                    button.classList.toggle('btn-green', !result.is_active);
                    form.querySelector('input[name="is_active"]').value = result.is_active ? '0' : '1';

                    const blockedCount = document.querySelector('[data-stat="blocked"]');
                    if (blockedCount && previouslyActive !== result.is_active) {
                        const change = result.is_active ? -1 : 1;
                        blockedCount.textContent = String(Math.max(0, Number(blockedCount.textContent) + change));
                    }

                    feedback.textContent = result.message;
                    feedback.classList.add('is-success');
                } catch (error) {
                    feedback.textContent = error instanceof Error ? error.message : 'Не удалось изменить доступ к аккаунту.';
                    feedback.classList.add('is-error');
                } finally {
                    button.disabled = false;
                }
            });
        });
    </script>

    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>
