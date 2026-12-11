<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../src/auction.php';
require_once __DIR__ . '/../config/settings.php';

$pdo = getDb();
$authUser = currentUser();
$authUserId = $authUser ? (int) $authUser['id'] : 0;
$lotId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($lotId <= 0) {
    http_response_code(404);
    exit(t('Лот не найден'));
}

// Закрываем лот, если его таймер уже истёк
closeExpiredLots();

$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'place_bid';

    if ($action === 'confirm_handover') {
        $actor = requireClient();
        try {
            $message = confirmDealHandover($lotId, (int) $actor['id']);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } else {
        $bidder = requireCompletedProfile();
        $bidderId = (int) $bidder['id'];
        $amount = (float) ($_POST['amount'] ?? 0);

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('
                SELECT id, seller_id, current_price, min_step, winner_id, status, ends_at
                FROM lots
                WHERE id = :id
                FOR UPDATE
            ');
            $stmt->execute(['id' => $lotId]);
            $lotRow = $stmt->fetch();

            if (!$lotRow) {
                throw new RuntimeException(t('Лот не найден.'));
            }

            if ((int) $lotRow['seller_id'] === $bidderId) {
                throw new RuntimeException(t('Нельзя ставить на свой собственный лот.'));
            }

            $now = new DateTimeImmutable();
            $endsAt = new DateTimeImmutable($lotRow['ends_at']);

            if ($lotRow['status'] !== 'active' || $now >= $endsAt) {
                throw new RuntimeException(t('Время аукциона по этому лоту уже вышло.'));
            }

            $minRequired = $lotRow['winner_id'] === null
                ? (float) $lotRow['current_price']
                : (float) $lotRow['current_price'] + (float) $lotRow['min_step'];

            if ($amount < $minRequired) {
                throw new RuntimeException(t('Минимальная ставка сейчас: %s сом.', $minRequired));
            }

            $previousWinnerId = $lotRow['winner_id'] === null ? null : (int) $lotRow['winner_id'];

            $lastBidStmt = $pdo->prepare('
                SELECT created_at FROM bids
                WHERE lot_id = :lot_id AND bidder_id = :bidder_id
                ORDER BY id DESC LIMIT 1
            ');
            $lastBidStmt->execute([
                'lot_id'    => $lotId,
                'bidder_id' => $bidderId,
            ]);
            $lastBid = $lastBidStmt->fetch();
            if ($lastBid) {
                $lastTime = new DateTimeImmutable($lastBid['created_at']);
                if (($now->getTimestamp() - $lastTime->getTimestamp()) < 3) {
                    throw new RuntimeException(t('Слишком частые ставки. Подожди пару секунд.'));
                }
            }

            $pdo->prepare('UPDATE bids SET is_winning = 0 WHERE lot_id = :lot_id')
                ->execute(['lot_id' => $lotId]);

            $pdo->prepare('
                INSERT INTO bids (lot_id, bidder_id, amount, is_winning, created_at)
                VALUES (:lot_id, :bidder_id, :amount, 1, :created_at)
            ')->execute([
                'lot_id'     => $lotId,
                'bidder_id'  => $bidderId,
                'amount'     => $amount,
                'created_at' => $now->format('Y-m-d H:i:s.v'),
            ]);

            $secondsLeft = $endsAt->getTimestamp() - $now->getTimestamp();
            $antiSnipeTriggered = false;
            if ($secondsLeft <= 120) {
                $newEndsAt = $now->modify('+120 seconds');
                $antiSnipeTriggered = true;
            } else {
                $newEndsAt = $endsAt;
            }

            $pdo->prepare('
                UPDATE lots
                SET current_price = :price,
                    winner_id = :winner_id,
                    ends_at = :ends_at
                WHERE id = :id
            ')->execute([
                'price'     => $amount,
                'winner_id' => $bidderId,
                'ends_at'   => $newEndsAt->format('Y-m-d H:i:s'),
                'id'        => $lotId,
            ]);

            addAuctionNotification($pdo, (int) $lotRow['seller_id'], $lotId, 'new_bid', $amount);
            if ($previousWinnerId !== null && $previousWinnerId !== $bidderId) {
                addAuctionNotification($pdo, $previousWinnerId, $lotId, 'outbid', $amount);
            }

            $pdo->commit();
            $message = $antiSnipeTriggered
                ? t('Ставка %s сом принята! Сработал анти-снайпер: время продлено на 2 минуты.', $amount)
                : t('Ставка %s сом принята! Ты сейчас лидер.', $amount);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$stmt = $pdo->prepare('
    SELECT l.*,
           u.full_name AS seller_name, u.university AS seller_uni, u.phone AS seller_phone,
           u.verify_note AS seller_note, u.is_verified AS seller_verified,
           w.full_name AS winner_name, w.phone AS winner_phone, w.verify_note AS winner_note
    FROM lots l
    JOIN users u ON u.id = l.seller_id
    LEFT JOIN users w ON w.id = l.winner_id
    WHERE l.id = :id
');
$stmt->execute(['id' => $lotId]);
$lot = $stmt->fetch();

if (!$lot) {
    http_response_code(404);
    exit(t('Лот не найден'));
}

$isAuctionClient = $authUser && ($authUser['role'] ?? 'client') === 'client';
$isOwner = $isAuctionClient && (int) $lot['seller_id'] === $authUserId;
$isWinner = $isAuctionClient && $lot['winner_id'] !== null && (int) $lot['winner_id'] === $authUserId;

$imagesStmt = $pdo->prepare('
    SELECT file_path
    FROM lot_images
    WHERE lot_id = :lot_id
    ORDER BY sort_order ASC, id ASC
');
$imagesStmt->execute(['lot_id' => $lotId]);
$lotImages = $imagesStmt->fetchAll(PDO::FETCH_COLUMN);
$appUrl = rtrim((string) settings()['app_url'], '/');
if ($appUrl === '') {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = preg_replace('/[^a-zA-Z0-9.\\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $scriptDirectory = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/lot.php')));
    $scriptDirectory = $scriptDirectory === '/' ? '' : '/' . trim($scriptDirectory, '/');
    $appUrl = $scheme . '://' . ($host !== '' ? $host : 'localhost') . $scriptDirectory;
}
$lotUrl = $appUrl . '/lot.php?id=' . $lotId;
$ogImageUrl = !empty($lotImages[0])
    ? $appUrl . '/' . ltrim((string) $lotImages[0], '/')
    : '';
$ogDescription = trim(preg_replace('/\\s+/', ' ', strip_tags((string) $lot['description'])));
$ogDescription = mb_substr($ogDescription, 0, 200);

$bidsStmt = $pdo->prepare('
    SELECT b.bidder_id, b.amount, b.is_winning, b.created_at, u.university, u.is_verified
    FROM bids b
    JOIN users u ON u.id = b.bidder_id
    WHERE b.lot_id = :lot_id
    ORDER BY b.amount DESC, b.id DESC
');
$bidsStmt->execute(['lot_id' => $lotId]);
$bids = $bidsStmt->fetchAll();

$suggestedBid = $lot['winner_id'] === null
    ? (float) $lot['current_price']
    : (float) $lot['current_price'] + (float) $lot['min_step'];

$endsTimestamp = (new DateTimeImmutable($lot['ends_at']))->getTimestamp() * 1000;
$isExpired = ($lot['status'] !== 'active') || (time() >= (new DateTimeImmutable($lot['ends_at']))->getTimestamp());

$canSeeContacts = ($isExpired && $lot['winner_id'] !== null && ($isOwner || $isWinner));
$deal = getDealForLot($lotId);
$dealCompleted = ($deal && $deal['status'] === 'completed');
$userAlreadyConfirmed = false;
if ($deal && $authUserId > 0) {
    $userAlreadyConfirmed = ($isOwner && (int) $deal['seller_confirmed'] === 1)
        || ($isWinner && (int) $deal['buyer_confirmed'] === 1);
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($lot['title']) ?> — <?= htmlspecialchars(t('Кампусный аукцион'), ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="description" content="<?= htmlspecialchars($ogDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:type" content="product">
    <meta property="og:title" content="<?= htmlspecialchars($lot['title'], ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($ogDescription, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= htmlspecialchars($lotUrl, ENT_QUOTES, 'UTF-8') ?>">
    <?php if ($ogImageUrl !== ''): ?>
        <meta property="og:image" content="<?= htmlspecialchars($ogImageUrl, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <meta name="twitter:card" content="<?= $ogImageUrl !== '' ? 'summary_large_image' : 'summary' ?>">
    <link rel="stylesheet" href="assets.css">
    <style>
        .deal-box { margin-top: 14px; padding: 14px; border-radius: 10px; background: #f0fdf4; border: 1px solid #86efac; }
        .chat-row { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px; }
        .chat-wa { background: #16a34a; color: #fff; text-decoration: none; padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 14px; }
        .chat-tg { background: #0284c7; color: #fff; text-decoration: none; padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 14px; }
        .confirm-btn { margin-top: 10px; background: #0f172a; color: #fff; border: none; padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 14px; cursor: pointer; }
    </style>
</head>
<body>
    <p><a href="index.php"><?= htmlspecialchars(t('← Назад ко всем лотам'), ENT_QUOTES, 'UTF-8') ?></a></p>

    <?php if ($message): ?><div class="ok"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="card">
        <div class="gallery">
            <div class="main-photo-box">
                <?php if (!empty($lotImages)): ?>
                    <img id="mainLotPhoto" src="<?= htmlspecialchars((string) $lotImages[0]) ?>" alt="<?= htmlspecialchars($lot['title']) ?>">
                <?php else: ?>
                    <span><?= htmlspecialchars(t('Фотографии не загружены'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
            </div>

            <?php if (count($lotImages) > 1): ?>
                <div class="thumbs">
                    <?php foreach ($lotImages as $idx => $imgPath): ?>
                        <button
                            type="button"
                            class="thumb-btn <?= $idx === 0 ? 'active' : '' ?>"
                            onclick="switchPhoto('<?= htmlspecialchars((string) $imgPath, ENT_QUOTES) ?>', this)"
                        >
                            <img src="<?= htmlspecialchars((string) $imgPath) ?>" alt="<?= htmlspecialchars(t('Фото %s', $idx + 1), ENT_QUOTES, 'UTF-8') ?>">
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="lot-details">
            <h1><?= htmlspecialchars($lot['title']) ?></h1>
            <p class="lot-description"><?= nl2br(htmlspecialchars($lot['description'])) ?></p>

            <div class="seller-row">
                <span>
                    <?= htmlspecialchars(t('Продавец:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= $isOwner ? htmlspecialchars(t('Вы (Участник #%s)', (int) $lot['seller_id']), ENT_QUOTES, 'UTF-8') : htmlspecialchars(t('Участник #'), ENT_QUOTES, 'UTF-8') . (int) $lot['seller_id'] ?></strong>
                    (<?= htmlspecialchars($lot['seller_uni'] ?: t('ВУЗ не указан'), ENT_QUOTES, 'UTF-8') ?>)
                    <?= (int) $lot['seller_verified'] === 1 ? '<span class="badge">' . htmlspecialchars(t('Проверен'), ENT_QUOTES, 'UTF-8') . '</span>' : '' ?>
                    · <?= htmlspecialchars(t('Локация:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($lot['campus_zone']) ?></strong>
                </span>
            </div>

            <div class="lot-price-panel">
                <div>
                    <span class="lot-price-label"><?= htmlspecialchars(t('Текущая цена'), ENT_QUOTES, 'UTF-8') ?></span>
                    <strong class="lot-price"><?= number_format((float) $lot['current_price'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong>
                </div>
                <span class="step-label"><?= htmlspecialchars(t('Шаг от'), ENT_QUOTES, 'UTF-8') ?> <?= (float) $lot['min_step'] ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></span>
            </div>

            <p class="lot-leader">
                <?= htmlspecialchars(t('Текущий лидер:'), ENT_QUOTES, 'UTF-8') ?>
                <strong>
                    <?php if ($lot['winner_id'] === null): ?>
                        <?= htmlspecialchars(t('Пока нет ставок'), ENT_QUOTES, 'UTF-8') ?>
                    <?php elseif ($isWinner): ?>
                        <?= htmlspecialchars(t('Вы (Участник #%s)', (int) $lot['winner_id']), ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        <?= htmlspecialchars(t('Участник #'), ENT_QUOTES, 'UTF-8') ?><?= (int) $lot['winner_id'] ?>
                    <?php endif; ?>
                </strong>
            </p>

            <div class="timer-row">
                <?= htmlspecialchars(t('До конца аукциона'), ENT_QUOTES, 'UTF-8') ?> <span id="countdown" class="timer"><?= htmlspecialchars(t('загрузка...'), ENT_QUOTES, 'UTF-8') ?></span>
            </div>

            <?php if ($isExpired): ?>
                <p class="expired"><?= htmlspecialchars(t('Аукцион завершён.'), ENT_QUOTES, 'UTF-8') ?></p>

                <?php if ($canSeeContacts): ?>
                    <?php
                        $partnerData = $isWinner
                            ? ['name' => $lot['seller_name'], 'phone' => $lot['seller_phone'], 'verify_note' => $lot['seller_note']]
                            : ['name' => $lot['winner_name'], 'phone' => $lot['winner_phone'], 'verify_note' => $lot['winner_note']];
                        $chatLinks = getDealChatLinks($partnerData, $lot['title']);
                    ?>
                    <div class="deal-box">
                        <div style="font-weight:700; color:#166534;">
                            <?= htmlspecialchars(t($isWinner ? 'Вы выиграли лот! Контакты продавца для связи:' : 'Лот продан! Контакты победителя для передачи:'), ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <div style="margin-top:6px; font-size:14px;">
                            <?= htmlspecialchars(t('Имя:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) $partnerData['name']) ?></strong> ·
                            <?= htmlspecialchars(t('Телефон:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) ($partnerData['phone'] ?: t('не указан'))) ?></strong>
                            <?php if (!empty($partnerData['verify_note'])): ?>
                                · <?= htmlspecialchars(t('Telegram/заметка:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) $partnerData['verify_note']) ?></strong>
                            <?php endif; ?>
                        </div>

                        <div class="chat-row">
                            <?php if ($chatLinks['whatsapp']): ?>
                                <a class="chat-wa" href="<?= htmlspecialchars($chatLinks['whatsapp']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t('Перейти в WhatsApp'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                            <?php if ($chatLinks['telegram']): ?>
                                <a class="chat-tg" href="<?= htmlspecialchars($chatLinks['telegram']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t('Перейти в Telegram'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                        </div>

                        <div style="margin-top:10px; font-size:13px; color:#334155;">
                            <?= htmlspecialchars(t('Передача вещи:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars(t($dealCompleted ? 'Сделка завершена' : 'Ожидает подтверждения'), ENT_QUOTES, 'UTF-8') ?></strong>
                        </div>

                        <?php if (!$dealCompleted && !$userAlreadyConfirmed): ?>
                            <form method="POST">
                                <input type="hidden" name="action" value="confirm_handover">
                                <button type="submit" class="confirm-btn"><?= htmlspecialchars(t('Вещь передана / сделка завершена'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        <?php elseif ($userAlreadyConfirmed && !$dealCompleted): ?>
                            <div style="margin-top:6px; font-size:12px; color:#475569;"><?= htmlspecialchars(t('Вы подтвердили передачу — ждём вторую сторону.'), ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($authUser && ($authUser['role'] ?? 'client') === 'admin'): ?>
                <div class="owner-notice">
                    <strong><?= htmlspecialchars(t('Администраторский аккаунт'), ENT_QUOTES, 'UTF-8') ?></strong>
                    <span><?= htmlspecialchars(t('Администраторы управляют сайтом и не участвуют в торгах.'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php elseif ($isOwner): ?>
                <div class="owner-notice">
                    <strong><?= htmlspecialchars(t('Это ваш лот'), ENT_QUOTES, 'UTF-8') ?></strong>
                    <span><?= htmlspecialchars(t('Вы не можете делать ставку на собственный товар. Контакты победителя откроются после завершения торгов.'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            <?php elseif (!$authUser): ?>
                <p class="auth-hint">
                    <a href="login.php"><?= htmlspecialchars(t('Войди'), ENT_QUOTES, 'UTF-8') ?></a> <?= htmlspecialchars(t('или'), ENT_QUOTES, 'UTF-8') ?> <a href="register.php"><?= htmlspecialchars(t('зарегистрируйся'), ENT_QUOTES, 'UTF-8') ?></a>, <?= htmlspecialchars(t('чтобы сделать ставку.'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            <?php else: ?>
                <form class="bid-form" method="POST">
                    <input id="bidInput" type="number" name="amount" min="<?= (int) $suggestedBid ?>" step="1" value="<?= (int) $suggestedBid ?>" required>
                    <button class="quick-btn" type="button" onclick="addBid(50)">+50</button>
                    <button class="quick-btn" type="button" onclick="addBid(100)">+100</button>
                    <button class="bid-btn" type="submit"><?= htmlspecialchars(t('Сделать ставку'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0;"><?= htmlspecialchars(t('История ставок'), ENT_QUOTES, 'UTF-8') ?></h3>
        <?php if (empty($bids)): ?>
            <p style="margin:0; color:#64748b;"><?= htmlspecialchars(t('Ставок пока нет — будь первым.'), ENT_QUOTES, 'UTF-8') ?></p>
        <?php else: ?>
            <ul style="margin:0; padding-left:20px; line-height:1.7;">
                <?php foreach ($bids as $b): ?>
                    <?php $isMyBid = ($authUserId > 0 && (int) $b['bidder_id'] === $authUserId); ?>
                    <li>
                        <strong><?= number_format((float) $b['amount'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong> —
                        <?= $isMyBid ? '<strong>' . htmlspecialchars(t('Вы (Участник #%s)', (int) $b['bidder_id']), ENT_QUOTES, 'UTF-8') . '</strong>' : htmlspecialchars(t('Участник #'), ENT_QUOTES, 'UTF-8') . (int) $b['bidder_id'] ?>
                        (<?= htmlspecialchars($b['university'] ?: t('ВУЗ не указан'), ENT_QUOTES, 'UTF-8') ?>)
                        <?= (int) $b['is_verified'] === 1 ? '<span class="badge">' . htmlspecialchars(t('Проверен'), ENT_QUOTES, 'UTF-8') . '</span>' : '' ?>
                        <?= (int) $b['is_winning'] === 1 ? '<strong>(' . htmlspecialchars(t('лидер'), ENT_QUOTES, 'UTF-8') . ')</strong>' : '' ?>
                        <small style="color:#64748b;">(<?= htmlspecialchars($b['created_at']) ?>)</small>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <script>
        const endsAtMs = <?= $endsTimestamp ?>;
        const timerText = <?= json_encode([
            'expired' => t('Время вышло'),
            'hours' => t('ч'),
            'minutes' => t('м'),
            'seconds' => t('сек'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
        const countdownEl = document.getElementById('countdown');
        let reloadedOnExpire = false;

        function updateTimer() {
            const diff = endsAtMs - Date.now();
            if (diff <= 0) {
                countdownEl.textContent = timerText.expired;
                if (!reloadedOnExpire && <?= $isExpired ? 'false' : 'true' ?>) {
                    reloadedOnExpire = true;
                    setTimeout(() => window.location.reload(), 1000);
                }
                return;
            }
            const totalSec = Math.floor(diff / 1000);
            const h = Math.floor(totalSec / 3600);
            const m = Math.floor((totalSec % 3600) / 60);
            const s = totalSec % 60;
            countdownEl.textContent =
                String(h).padStart(2, '0') + timerText.hours + ' ' +
                String(m).padStart(2, '0') + timerText.minutes + ' ' +
                String(s).padStart(2, '0') + timerText.seconds;
        }

        function addBid(delta) {
            const input = document.getElementById('bidInput');
            if (!input) return;
            input.value = Number(input.value || 0) + delta;
        }

        function switchPhoto(src, btnEl) {
            const mainImg = document.getElementById('mainLotPhoto');
            if (mainImg) {
                mainImg.src = src;
            }
            document.querySelectorAll('.thumb-btn').forEach(btn => btn.classList.remove('active'));
            if (btnEl) {
                btnEl.classList.add('active');
            }
        }

        updateTimer();
        setInterval(updateTimer, 1000);
    </script>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>