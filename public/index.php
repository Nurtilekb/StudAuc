<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

$pdo = getDb();
$authUser = currentUser();

$zoneFilter = trim($_GET['zone'] ?? '');

$zonesStmt = $pdo->query("
    SELECT DISTINCT campus_zone
    FROM lots
    WHERE status = 'active' AND ends_at > NOW() AND campus_zone != ''
    ORDER BY campus_zone ASC
");
$zones = $zonesStmt->fetchAll(PDO::FETCH_COLUMN);

$sql = "
    SELECT l.*, u.university, u.is_verified,
           (
               SELECT li.file_path
               FROM lot_images li
               WHERE li.lot_id = l.id
               ORDER BY li.sort_order ASC, li.id ASC
               LIMIT 1
           ) AS cover_image
    FROM lots l
    JOIN users u ON u.id = l.seller_id
    WHERE l.status = 'active' AND l.ends_at > NOW()
";
$params = [];

if ($zoneFilter !== '') {
    $sql .= " AND l.campus_zone = :zone";
    $params['zone'] = $zoneFilter;
}

$sql .= " ORDER BY l.ends_at ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$lots = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Кампусный аукцион</title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <div class="top-bar">
        <h1>Студенческий аукцион</h1>
        <div class="nav-links">
            <?php if ($authUser): ?>
                <a class="btn btn-sec" href="my_auctions.php">Мои торги</a>
                <a class="profile-badge" href="profile.php" title="Открыть профиль">
                    <?php if (!empty($authUser['avatar_url'])): ?>
                        <img src="<?= htmlspecialchars($authUser['avatar_url']) ?>" alt="Профиль">
                    <?php else: ?>
                        <span class="profile-initials"><?= htmlspecialchars(mb_strtoupper(mb_substr($authUser['full_name'], 0, 1))) ?></span>
                    <?php endif; ?>
                    <span><?= htmlspecialchars($authUser['full_name']) ?></span>
                </a>
                <a class="btn btn-sec" href="logout.php">Выйти</a>
            <?php else: ?>
                <a class="btn btn-sec" href="login.php">Войти</a>
                <a class="btn" href="register.php">Регистрация</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($_GET['welcome'])): ?>
        <div class="welcome-banner">
            Отлично! Профиль заполнен и Email подтверждён — можно выставлять лоты и делать ставки.
        </div>
    <?php endif; ?>

    <form class="filter-bar" method="GET">
        <label for="zone">Кампус / локация:</label>
        <select id="zone" name="zone">
            <option value="">Все локации</option>
            <?php foreach ($zones as $z): ?>
                <option value="<?= htmlspecialchars((string) $z) ?>" <?= $zoneFilter === (string) $z ? 'selected' : '' ?>>
                    <?= htmlspecialchars((string) $z) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-apply" type="submit">Применить</button>
        <?php if ($zoneFilter !== ''): ?>
            <a href="index.php" style="font-size:14px; color:#2563eb; text-decoration:none; font-weight:500;">Сбросить</a>
        <?php endif; ?>
    </form>

    <?php if (empty($lots)): ?>
        <div class="card lot-card">
            <div class="lot-body">Активных лотов пока нет. Выстави первый!</div>
        </div>
    <?php endif; ?>

    <?php foreach ($lots as $lot): ?>
        <div class="card lot-card">
            <div class="lot-thumb">
                <?php if (!empty($lot['cover_image'])): ?>
                    <img src="<?= htmlspecialchars($lot['cover_image']) ?>" alt="<?= htmlspecialchars($lot['title']) ?>">
                <?php else: ?>
                    <span>Без фото</span>
                <?php endif; ?>
            </div>

            <div class="lot-body">
                <h2><?= htmlspecialchars($lot['title']) ?></h2>
                <p class="lot-desc"><?= nl2br(htmlspecialchars($lot['description'])) ?></p>
                <div class="meta">
                    Локация: <strong><?= htmlspecialchars($lot['campus_zone']) ?></strong> ·
                    Продавец: <strong>Участник #<?= (int) $lot['seller_id'] ?></strong>
                    <?= (int) $lot['is_verified'] === 1 ? '<span class="badge">Проверен</span>' : '' ?>
                    (<?= htmlspecialchars($lot['university'] ?: 'ВУЗ не указан') ?>)<br>
                    Окончание: <strong><?= htmlspecialchars($lot['ends_at']) ?></strong>
                </div>
                <div class="lot-footer">
                    <div class="price"><?= number_format((float) $lot['current_price'], 0, '.', ' ') ?> сом</div>
                    <a class="btn" href="lot.php?id=<?= (int) $lot['id'] ?>">Открыть лот</a>
                </div>
            </div>
        </div>
    <?php endforeach; ?>

    <?php if ($authUser): ?>
        <a class="floating-create-btn" href="create_lot.php" aria-label="Выставить лот">
            <span aria-hidden="true">+</span>
            <span>Выставить лот</span>
        </a>
    <?php endif; ?>
</body>
</html>