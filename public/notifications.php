<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

$user = requireClient();
$pdo = getDb();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfRequire();
    $action = $_POST['action'] ?? '';

    if ($action === 'mark_read') {
        $stmt = $pdo->prepare('
            UPDATE notifications
            SET read_at = NOW()
            WHERE id = :id AND user_id = :user_id AND read_at IS NULL
        ');
        $stmt->execute([
            'id' => (int) ($_POST['notification_id'] ?? 0),
            'user_id' => $userId,
        ]);
    } elseif ($action === 'mark_all_read') {
        $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = :user_id AND read_at IS NULL')
            ->execute(['user_id' => $userId]);
    }

    header('Location: notifications.php');
    exit;
}

$stmt = $pdo->prepare('
    SELECT n.id, n.type, n.amount, n.read_at, n.created_at, l.id AS lot_id, l.title
    FROM notifications n
    JOIN lots l ON l.id = n.lot_id
    WHERE n.user_id = :user_id
    ORDER BY n.created_at DESC, n.id DESC
    LIMIT 50
');
$stmt->execute(['user_id' => $userId]);
$notifications = $stmt->fetchAll();

$unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND read_at IS NULL');
$unreadStmt->execute(['user_id' => $userId]);
$unreadCount = (int) $unreadStmt->fetchColumn();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Уведомления'), ENT_QUOTES, 'UTF-8') ?> — StudAUC</title>
    <link rel="stylesheet" href="assets.css?v=catalog-enhancements">
</head>
<body>
    <div class="top-nav">
        <a href="index.php">← <?= htmlspecialchars(t('На главную'), ENT_QUOTES, 'UTF-8') ?></a>
        <?php if ($unreadCount > 0): ?>
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-sec"><?= htmlspecialchars(t('Отметить все прочитанными'), ENT_QUOTES, 'UTF-8') ?></button>
            </form>
        <?php endif; ?>
    </div>

    <h1><?= htmlspecialchars(t('Уведомления'), ENT_QUOTES, 'UTF-8') ?></h1>
    <?php if (empty($notifications)): ?>
        <div class="card"><?= htmlspecialchars(t('Уведомлений пока нет.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
        <?php foreach ($notifications as $notification): ?>
            <?php
            $title = (string) $notification['title'];
            $amount = number_format((float) $notification['amount'], 0, '.', ' ');
            if ($notification['type'] === 'new_bid') {
                $message = t('В ваш лот «%s» поступила ставка: %s сом.', $title, $amount);
            } elseif ($notification['type'] === 'outbid') {
                $message = t('Вашу ставку в лоте «%s» перебили. Новая цена: %s сом.', $title, $amount);
            } elseif ($notification['type'] === 'auction_won') {
                $message = t('Вы выиграли аукцион «%s» по цене %s сом.', $title, $amount);
            } else {
                $message = t('Ваш лот «%s» завершился. Финальная цена: %s сом.', $title, $amount);
            }
            ?>
            <article class="card notification-card <?= $notification['read_at'] === null ? 'unread' : '' ?>">
                <div>
                    <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
                    <small><?= htmlspecialchars($notification['created_at'], ENT_QUOTES, 'UTF-8') ?></small>
                </div>
                <div class="notification-actions">
                    <a class="btn btn-sec" href="lot.php?id=<?= (int) $notification['lot_id'] ?>"><?= htmlspecialchars(t('Открыть лот'), ENT_QUOTES, 'UTF-8') ?></a>
                    <?php if ($notification['read_at'] === null): ?>
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="notification_id" value="<?= (int) $notification['id'] ?>">
                            <button type="submit"><?= htmlspecialchars(t('Прочитано'), ENT_QUOTES, 'UTF-8') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>
