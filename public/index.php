<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';

$pdo = getDb();
$authUser = currentUser();
$canUseClientFeatures = $authUser
    && (($authUser['role'] ?? 'client') === 'admin' || isUserVerified($authUser));
$unreadNotifications = 0;
if ($canUseClientFeatures && ($authUser['role'] ?? 'client') === 'client') {
    $unreadStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND read_at IS NULL');
    $unreadStmt->execute(['user_id' => (int) $authUser['id']]);
    $unreadNotifications = (int) $unreadStmt->fetchColumn();
}

$categoryLabels = [
    'electronics' => t('Электроника'),
    'books' => t('Книги'),
    'furniture' => t('Мебель'),
    'clothing' => t('Одежда'),
    'sports' => t('Спорт'),
    'other' => t('Другое'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_favorite') {
    csrfRequire();

    if (!$authUser || ($authUser['role'] ?? 'client') === 'client' && !isUserVerified($authUser)) {
        $redirect = $authUser ? 'student_verification.php?required=1' : 'login.php';
        if (($_POST['ajax'] ?? '') === '1') {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code(401);
            echo json_encode(['ok' => false, 'redirect' => $redirect]);
            exit;
        }
        header('Location: ' . $redirect);
        exit;
    }

    $isFavorite = false;
    $lotId = (int) ($_POST['lot_id'] ?? 0);
    if ($lotId > 0) {
        $checkStmt = $pdo->prepare('SELECT 1 FROM favorites WHERE user_id = :user_id AND lot_id = :lot_id');
        $checkStmt->execute(['user_id' => (int) $authUser['id'], 'lot_id' => $lotId]);

        if ($checkStmt->fetchColumn()) {
            $pdo->prepare('DELETE FROM favorites WHERE user_id = :user_id AND lot_id = :lot_id')
                ->execute(['user_id' => (int) $authUser['id'], 'lot_id' => $lotId]);
        } else {
            $pdo->prepare('INSERT IGNORE INTO favorites (user_id, lot_id) VALUES (:user_id, :lot_id)')
                ->execute(['user_id' => (int) $authUser['id'], 'lot_id' => $lotId]);
            $isFavorite = true;
        }
    }

    if (($_POST['ajax'] ?? '') === '1') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => true,
            'is_favorite' => $isFavorite,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $redirectQuery = $_POST['redirect_query'] ?? '';
    header('Location: index.php' . ($redirectQuery !== '' ? '?' . $redirectQuery : ''));
    exit;
}

$zoneFilter = trim($_GET['zone'] ?? '');
$categoryFilter = trim($_GET['category'] ?? '');
$searchQuery = trim($_GET['q'] ?? '');
$sort = trim($_GET['sort'] ?? 'ending');
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 12;
$onlyFavorites = $canUseClientFeatures && ($_GET['favorites'] ?? '') === '1';

$zonesStmt = $pdo->query("
    SELECT DISTINCT campus_zone
    FROM lots
    WHERE status = 'active' AND ends_at > NOW() AND campus_zone != ''
    ORDER BY campus_zone ASC
");
$zones = $zonesStmt->fetchAll(PDO::FETCH_COLUMN);
$advertisements = $pdo->query('
    SELECT title, description, image_path, target_url
    FROM advertisements
    WHERE is_active = 1
    ORDER BY created_at DESC, id DESC
    LIMIT 3
')->fetchAll();

$where = "
    l.status = 'active' AND l.ends_at > NOW()
";
$params = [];

if ($zoneFilter !== '') {
    $where .= " AND l.campus_zone = :zone";
    $params['zone'] = $zoneFilter;
}
if ($categoryFilter !== '' && array_key_exists($categoryFilter, $categoryLabels)) {
    $where .= " AND l.category = :category";
    $params['category'] = $categoryFilter;
}
if ($searchQuery !== '') {
    $where .= " AND (l.title LIKE :search_title OR l.description LIKE :search_description)";
    $params['search_title'] = '%' . $searchQuery . '%';
    $params['search_description'] = '%' . $searchQuery . '%';
}
if ($onlyFavorites) {
    $where .= " AND EXISTS (SELECT 1 FROM favorites f WHERE f.lot_id = l.id AND f.user_id = :favorite_user)";
    $params['favorite_user'] = (int) $authUser['id'];
}

$sortSql = 'l.ends_at ASC';
if ($sort === 'new') {
    $sortSql = 'l.created_at DESC';
} elseif ($sort === 'price_asc') {
    $sortSql = 'l.current_price ASC';
} elseif ($sort === 'price_desc') {
    $sortSql = 'l.current_price DESC';
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM lots l WHERE {$where}");
$countStmt->execute($params);
$totalLots = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalLots / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$favoriteSelect = $authUser
    ? "EXISTS (SELECT 1 FROM favorites uf WHERE uf.lot_id = l.id AND uf.user_id = " . (int) $authUser['id'] . ") AS is_favorite"
    : "0 AS is_favorite";
$myBidSelect = "(SELECT COUNT(*) FROM bids mb WHERE mb.lot_id = l.id AND mb.bidder_id = "
    . ($authUser ? (int) $authUser['id'] : 0)
    . ") AS my_bid_count";

$sql = "
    SELECT l.*, u.university, u.is_verified,
           (SELECT COUNT(*) FROM bids b WHERE b.lot_id = l.id) AS bids_count,
           {$myBidSelect},
           {$favoriteSelect},
           (
               SELECT li.file_path
               FROM lot_images li
               WHERE li.lot_id = l.id
               ORDER BY li.sort_order ASC, li.id ASC
               LIMIT 1
           ) AS cover_image
    FROM lots l
    JOIN users u ON u.id = l.seller_id
    WHERE {$where}
";
$sql .= " ORDER BY {$sortSql} LIMIT " . $perPage . " OFFSET " . $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$lots = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Кампусный аукцион'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css?v=catalog-live-search">
</head>
<body>
    <div class="top-bar catalog-header">
        <h1>StudAUC — <?= htmlspecialchars(t('студенческий аукцион'), ENT_QUOTES, 'UTF-8') ?></h1>
        <div class="nav-links">
            <?php if ($authUser): ?>
                <?php if (($authUser['role'] ?? 'client') === 'admin'): ?>
                    <a class="btn btn-sec" href="admin.php"><?= htmlspecialchars(t('Панель администратора'), ENT_QUOTES, 'UTF-8') ?></a>
                <?php elseif (isUserVerified($authUser)): ?>
                    <a class="btn btn-sec" href="my_auctions.php"><?= htmlspecialchars(t('Мои торги'), ENT_QUOTES, 'UTF-8') ?></a>
                    <a class="btn btn-sec" href="notifications.php">
                        <?= htmlspecialchars(t('Уведомления'), ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($unreadNotifications > 0): ?><span class="notification-count"><?= $unreadNotifications ?></span><?php endif; ?>
                    </a>
                <?php else: ?>
                    <a class="btn btn-sec" href="student_verification.php"><?= htmlspecialchars(t('Проверка студента'), ENT_QUOTES, 'UTF-8') ?></a>
                <?php endif; ?>
                <?php if (($authUser['role'] ?? 'client') === 'client' && isUserVerified($authUser)): ?>
                    <a class="btn btn-sec favorites-nav-link" href="index.php?favorites=1">
                        <span class="nav-favorite-star" aria-hidden="true">★︎</span>
                        <?= htmlspecialchars(t('Избранное'), ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endif; ?>
                <a class="profile-badge" href="profile.php" title="<?= htmlspecialchars(t('Открыть профиль'), ENT_QUOTES, 'UTF-8') ?>">
                    <?php if (!empty($authUser['avatar_url'])): ?>
                        <img src="<?= htmlspecialchars($authUser['avatar_url']) ?>" alt="<?= htmlspecialchars(t('Профиль'), ENT_QUOTES, 'UTF-8') ?>">
                    <?php else: ?>
                        <span class="profile-initials"><?= htmlspecialchars(mb_strtoupper(mb_substr($authUser['full_name'], 0, 1))) ?></span>
                    <?php endif; ?>
                    <span class="profile-name"><?= htmlspecialchars($authUser['full_name']) ?></span>
                </a>
            <?php else: ?>
                <a class="btn btn-sec" href="login.php"><?= htmlspecialchars(t('Войти'), ENT_QUOTES, 'UTF-8') ?></a>
                <a class="btn" href="register.php"><?= htmlspecialchars(t('Регистрация'), ENT_QUOTES, 'UTF-8') ?></a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($_GET['welcome']) && (!$authUser || isUserVerified($authUser))): ?>
        <div class="welcome-banner">
            <?= htmlspecialchars(t('Отлично! Профиль заполнен и Email подтверждён — можно выставлять лоты и делать ставки.'), ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <?php if ($authUser && ($authUser['role'] ?? 'client') === 'client' && !isUserVerified($authUser)): ?>
        <div class="warn">
            <?= htmlspecialchars(t('Пока администратор не подтвердит студенческий билет, личные функции сайта закрыты.'), ENT_QUOTES, 'UTF-8') ?>
            <a href="student_verification.php"><?= htmlspecialchars(t('Проверить статус заявки'), ENT_QUOTES, 'UTF-8') ?></a>
        </div>
    <?php endif; ?>

    <form class="filter-bar catalog-controls" id="catalog-search-form" method="GET">
        <input type="search" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="<?= htmlspecialchars(t('Поиск лотов'), ENT_QUOTES, 'UTF-8') ?>">
        <select name="category" aria-label="<?= htmlspecialchars(t('Категория'), ENT_QUOTES, 'UTF-8') ?>">
            <option value=""><?= htmlspecialchars(t('Все категории'), ENT_QUOTES, 'UTF-8') ?></option>
            <?php foreach ($categoryLabels as $categoryValue => $categoryLabel): ?>
                <option value="<?= htmlspecialchars($categoryValue) ?>" <?= $categoryFilter === $categoryValue ? 'selected' : '' ?>>
                    <?= htmlspecialchars($categoryLabel) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <label for="zone"><?= htmlspecialchars(t('Кампус / локация:'), ENT_QUOTES, 'UTF-8') ?></label>
        <select id="zone" name="zone">
            <option value=""><?= htmlspecialchars(t('Все локации'), ENT_QUOTES, 'UTF-8') ?></option>
            <?php foreach ($zones as $z): ?>
                <option value="<?= htmlspecialchars((string) $z) ?>" <?= $zoneFilter === (string) $z ? 'selected' : '' ?>>
                    <?= htmlspecialchars((string) $z) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="sort" aria-label="<?= htmlspecialchars(t('Сортировка'), ENT_QUOTES, 'UTF-8') ?>">
            <option value="ending" <?= $sort === 'ending' ? 'selected' : '' ?>><?= htmlspecialchars(t('Скоро завершатся'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="new" <?= $sort === 'new' ? 'selected' : '' ?>><?= htmlspecialchars(t('Новые'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>><?= htmlspecialchars(t('Сначала дешёвые'), ENT_QUOTES, 'UTF-8') ?></option>
            <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>><?= htmlspecialchars(t('Сначала дорогие'), ENT_QUOTES, 'UTF-8') ?></option>
        </select>
        <?php if ($canUseClientFeatures): ?>
            <label class="favorite-filter">
                <input type="checkbox" name="favorites" value="1" <?= $onlyFavorites ? 'checked' : '' ?>>
                <?= htmlspecialchars(t('Избранное'), ENT_QUOTES, 'UTF-8') ?>
            </label>
        <?php endif; ?>
        <button class="btn btn-apply" type="submit"><?= htmlspecialchars(t('Применить'), ENT_QUOTES, 'UTF-8') ?></button>
        <?php if ($zoneFilter !== '' || $categoryFilter !== '' || $searchQuery !== '' || $sort !== 'ending' || $onlyFavorites): ?>
            <a href="index.php" style="font-size:14px; color:#2563eb; text-decoration:none; font-weight:500;"><?= htmlspecialchars(t('Сбросить'), ENT_QUOTES, 'UTF-8') ?></a>
        <?php endif; ?>
    </form>

    <p id="catalog-search-error" class="err" role="status" aria-live="polite" hidden></p>
    <div id="catalog-results" aria-live="polite">
    <?php if (empty($lots)): ?>
        <div class="card lot-card">
            <div class="lot-body"><?= htmlspecialchars(t('Активных лотов пока нет. Выстави первый!'), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    <?php endif; ?>

    <?php if (!empty($lots)): ?>
    <div class="lot-grid">
    <?php foreach ($lots as $lot): ?>
        <div class="card lot-card">
            <div class="lot-thumb">
                <?php if (!empty($lot['cover_image'])): ?>
                    <img src="<?= htmlspecialchars($lot['cover_image']) ?>" alt="<?= htmlspecialchars($lot['title']) ?>">
                <?php else: ?>
                    <span><?= htmlspecialchars(t('Без фото'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
            </div>

            <div class="lot-body">
                <h2><?= htmlspecialchars($lot['title']) ?></h2>
                <p class="lot-desc"><?= nl2br(htmlspecialchars($lot['description'])) ?></p>
                <div class="lot-category-row">
                    <span class="badge"><?= htmlspecialchars($categoryLabels[$lot['category']] ?? t('Другое'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bids-count"><?= (int) $lot['bids_count'] ?> <?= htmlspecialchars(t('ставок'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if ($canUseClientFeatures && ($authUser['role'] ?? 'client') === 'client' && (int) $lot['seller_id'] !== (int) $authUser['id']): ?>
                        <?php if ((int) $lot['winner_id'] === (int) $authUser['id']): ?>
                            <span class="badge badge-ok"><?= htmlspecialchars(t('Вы лидер'), ENT_QUOTES, 'UTF-8') ?></span>
                        <?php elseif ((int) $lot['my_bid_count'] > 0): ?>
                            <span class="badge badge-danger"><?= htmlspecialchars(t('Вас перебили'), ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($canUseClientFeatures): ?>
                        <form method="POST" class="favorite-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_favorite">
                            <input type="hidden" name="lot_id" value="<?= (int) $lot['id'] ?>">
                            <input type="hidden" name="ajax" value="1">
                            <?php
                            $redirectParams = $_GET;
                            unset($redirectParams['lang']);
                            $redirectParams['page'] = $page;
                            ?>
                            <input type="hidden" name="redirect_query" value="<?= htmlspecialchars(http_build_query($redirectParams), ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="favorite-btn <?= (int) $lot['is_favorite'] === 1 ? 'active' : '' ?>" title="<?= htmlspecialchars(t((int) $lot['is_favorite'] === 1 ? 'Убрать из избранного' : 'Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(t((int) $lot['is_favorite'] === 1 ? 'Убрать из избранного' : 'Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>">
                                <?= (int) $lot['is_favorite'] === 1 ? '★︎' : '☆︎' ?>
                            </button>
                        </form>
                    <?php elseif ($authUser && ($authUser['role'] ?? 'client') === 'client'): ?>
                        <a class="favorite-btn" href="student_verification.php" title="<?= htmlspecialchars(t('Подтверди студенческий билет, чтобы добавить в избранное.'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(t('Подтверди студенческий билет, чтобы добавить в избранное.'), ENT_QUOTES, 'UTF-8') ?>">☆︎</a>
                    <?php else: ?>
                        <a class="favorite-btn" href="login.php" title="<?= htmlspecialchars(t('Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>" aria-label="<?= htmlspecialchars(t('Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>">☆︎</a>
                    <?php endif; ?>
                </div>
                <div class="meta">
                    <?= htmlspecialchars(t('Локация:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($lot['campus_zone']) ?></strong> ·
                    <?= htmlspecialchars(t('Продавец:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars(t('Участник #'), ENT_QUOTES, 'UTF-8') ?><?= (int) $lot['seller_id'] ?></strong>
                    <?= (int) $lot['is_verified'] === 1 ? '<span class="badge">' . htmlspecialchars(t('Проверен'), ENT_QUOTES, 'UTF-8') . '</span>' : '' ?>
                    (<?= htmlspecialchars($lot['university'] ?: t('ВУЗ не указан'), ENT_QUOTES, 'UTF-8') ?>)<br>
                    <?= htmlspecialchars(t('Окончание:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($lot['ends_at']) ?></strong>
                </div>
                <div class="lot-timer-row">
                    <?= htmlspecialchars(t('Осталось:'), ENT_QUOTES, 'UTF-8') ?>
                    <span class="card-countdown" data-ends-at="<?= new DateTimeImmutable($lot['ends_at'])->getTimestamp() * 1000 ?>"></span>
                </div>
                <div class="lot-footer">
                    <div class="price"><?= number_format((float) $lot['current_price'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></div>
                    <a class="btn" href="lot.php?id=<?= (int) $lot['id'] ?>"><?= htmlspecialchars(t('Открыть лот'), ENT_QUOTES, 'UTF-8') ?></a>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($totalPages > 1): ?>
        <nav class="pagination" aria-label="<?= htmlspecialchars(t('Страницы каталога'), ENT_QUOTES, 'UTF-8') ?>">
            <?php
            $baseParams = $_GET;
            unset($baseParams['page']);
            ?>
            <?php if ($page > 1): ?>
                <?php $prevParams = $baseParams + ['page' => $page - 1]; ?>
                <a href="index.php?<?= htmlspecialchars(http_build_query($prevParams), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(t('Назад'), ENT_QUOTES, 'UTF-8') ?></a>
            <?php endif; ?>
            <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                <?php $pageParams = $baseParams + ['page' => $p]; ?>
                <a class="<?= $p === $page ? 'active' : '' ?>" href="index.php?<?= htmlspecialchars(http_build_query($pageParams), ENT_QUOTES, 'UTF-8') ?>"><?= $p ?></a>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <?php $nextParams = $baseParams + ['page' => $page + 1]; ?>
                <a href="index.php?<?= htmlspecialchars(http_build_query($nextParams), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(t('Вперёд'), ENT_QUOTES, 'UTF-8') ?></a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
    </div>

    <?php if ($authUser && ($authUser['role'] ?? 'client') === 'client'): ?>
        <a class="floating-create-btn" href="create_lot.php" aria-label="<?= htmlspecialchars(t('Выставить лот'), ENT_QUOTES, 'UTF-8') ?>">
            <span aria-hidden="true">+</span>
            <span><?= htmlspecialchars(t('Выставить лот'), ENT_QUOTES, 'UTF-8') ?></span>
        </a>
    <?php endif; ?>

    <?php if ($advertisements !== []): ?>
        <section class="advertisement-section" aria-label="<?= htmlspecialchars(t('Реклама'), ENT_QUOTES, 'UTF-8') ?>">
            <div class="advertisement-heading">
                <span aria-hidden="true">AD</span>
                <h2><?= htmlspecialchars(t('Реклама'), ENT_QUOTES, 'UTF-8') ?></h2>
            </div>
            <div class="advertisement-grid">
                <?php foreach ($advertisements as $advertisement): ?>
                    <article class="advertisement-card <?= !empty($advertisement['image_path']) ? 'with-image' : 'text-only' ?>">
                        <?php if (!empty($advertisement['image_path'])): ?>
                            <img class="advertisement-image" src="<?= htmlspecialchars($advertisement['image_path'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($advertisement['title'], ENT_QUOTES, 'UTF-8') ?>">
                        <?php endif; ?>
                        <div class="advertisement-copy">
                            <h3><?= htmlspecialchars($advertisement['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                            <p><?= nl2br(htmlspecialchars($advertisement['description'], ENT_QUOTES, 'UTF-8')) ?></p>
                            <?php if (!empty($advertisement['target_url'])): ?>
                                <a class="btn btn-sec" href="<?= htmlspecialchars($advertisement['target_url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                                    <?= htmlspecialchars(t('Подробнее'), ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php require __DIR__ . '/../src/views/footer.php'; ?>

    <script>
        const catalogTimerText = <?= json_encode([
            'expired' => t('Время вышло'),
            'days' => t('д'),
            'hours' => t('ч'),
            'minutes' => t('м'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

        function updateCatalogTimers() {
            document.querySelectorAll('.card-countdown').forEach((timer) => {
                const remainingMs = Number(timer.dataset.endsAt) - Date.now();
                if (remainingMs <= 0) {
                    timer.textContent = catalogTimerText.expired;
                    timer.classList.add('expired');
                    return;
                }

                const totalMinutes = Math.floor(remainingMs / 60000);
                const days = Math.floor(totalMinutes / 1440);
                const hours = Math.floor((totalMinutes % 1440) / 60);
                const minutes = totalMinutes % 60;
                timer.textContent = days > 0
                    ? `${days}${catalogTimerText.days} ${hours}${catalogTimerText.hours}`
                    : `${hours}${catalogTimerText.hours} ${minutes}${catalogTimerText.minutes}`;
            });
        }

        updateCatalogTimers();
        window.setInterval(updateCatalogTimers, 30000);

        function bindFavoriteForms(root = document) {
            root.querySelectorAll('.favorite-form:not([data-bound])').forEach((form) => {
                form.dataset.bound = '1';
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();

                    const button = form.querySelector('.favorite-btn');
                    if (!button) return;

                    button.disabled = true;
                    try {
                        const response = await fetch('index.php', {
                            method: 'POST',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: new FormData(form)
                        });
                        const data = await response.json();

                        if (!response.ok || !data.ok) {
                            if (data.redirect) {
                                window.location.href = data.redirect;
                            }
                            return;
                        }

                        button.classList.toggle('active', Boolean(data.is_favorite));
                        button.textContent = data.is_favorite ? '★\uFE0E' : '☆\uFE0E';
                        button.setAttribute(
                            'title',
                            data.is_favorite ? '<?= htmlspecialchars(t('Убрать из избранного'), ENT_QUOTES, 'UTF-8') ?>' : '<?= htmlspecialchars(t('Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>'
                        );
                        button.setAttribute(
                            'aria-label',
                            data.is_favorite ? '<?= htmlspecialchars(t('Убрать из избранного'), ENT_QUOTES, 'UTF-8') ?>' : '<?= htmlspecialchars(t('Добавить в избранное'), ENT_QUOTES, 'UTF-8') ?>'
                        );

                        if (!data.is_favorite && <?= $onlyFavorites ? 'true' : 'false' ?>) {
                            const card = form.closest('.lot-card');
                            if (card) card.remove();
                        }
                    } catch (error) {
                        console.error(error);
                    } finally {
                        button.disabled = false;
                    }
                });
            });
        }

        bindFavoriteForms();

        const searchForm = document.querySelector('#catalog-search-form');
        const searchInput = searchForm.querySelector('input[name="q"]');
        const searchError = document.querySelector('#catalog-search-error');
        let searchTimer = null;
        let searchController = null;
        let searchRequestId = 0;

        async function updateCatalogResults() {
            if (searchController) searchController.abort();

            const controller = new AbortController();
            searchController = controller;
            const requestId = ++searchRequestId;
            const currentUrl = new URL(window.location.href);
            const params = new URLSearchParams(new FormData(searchForm));

            if (currentUrl.searchParams.has('lang') && !params.has('lang')) {
                params.set('lang', currentUrl.searchParams.get('lang'));
            }
            params.set('page', '1');

            const requestUrl = new URL(searchForm.action || currentUrl.href);
            requestUrl.search = params.toString();
            const currentResults = document.querySelector('#catalog-results');
            currentResults.setAttribute('aria-busy', 'true');
            searchError.hidden = true;

            try {
                const response = await fetch(requestUrl, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    signal: controller.signal
                });
                if (!response.ok) {
                    throw new Error('Search request failed.');
                }

                const responseHtml = await response.text();
                const responseDocument = new DOMParser().parseFromString(responseHtml, 'text/html');
                const updatedResults = responseDocument.querySelector('#catalog-results');
                if (!updatedResults) {
                    throw new Error('Search results were not returned.');
                }
                if (requestId !== searchRequestId) return;

                currentResults.replaceWith(updatedResults);
                history.replaceState(null, '', requestUrl);
                updateCatalogTimers();
                bindFavoriteForms(updatedResults);
            } catch (error) {
                if (error.name !== 'AbortError' && requestId === searchRequestId) {
                    searchError.textContent = 'Не удалось обновить результаты. Проверь соединение и попробуй снова.';
                    searchError.hidden = false;
                    console.error(error);
                }
            } finally {
                if (requestId === searchRequestId) {
                    const results = document.querySelector('#catalog-results');
                    if (results) results.setAttribute('aria-busy', 'false');
                }
            }
        }

        searchForm.addEventListener('submit', (event) => {
            event.preventDefault();
            window.clearTimeout(searchTimer);
            updateCatalogResults();
        });

        searchInput.addEventListener('input', () => {
            window.clearTimeout(searchTimer);
            searchTimer = window.setTimeout(updateCatalogResults, 350);
        });
    </script>
</body>
</html>