<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/auction.php';

$pdo = getDb();
$authUser = currentUser();
$authUserId = $authUser ? (int) $authUser['id'] : 0;
$lotId = isset($_GET['id']) ? (int) $_GET['id'] : 0;

if ($lotId <= 0) {
    http_response_code(404);
    exit('Лот не найден');
}

// Закрываем лот, если его таймер уже истёк
closeExpiredLots();

$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'place_bid';

    if ($action === 'confirm_handover') {
        $actor = requireLogin();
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
                throw new RuntimeException('Лот не найден.');
            }

            if ((int) $lotRow['seller_id'] === $bidderId) {
                throw new RuntimeException('Нельзя ставить на свой собственный лот.');
            }

            $now = new DateTimeImmutable();
            $endsAt = new DateTimeImmutable($lotRow['ends_at']);

            if ($lotRow['status'] !== 'active' || $now >= $endsAt) {
                throw new RuntimeException('Время аукциона по этому лоту уже вышло.');
            }

            $minRequired = $lotRow['winner_id'] === null
                ? (float) $lotRow['current_price']
                : (float) $lotRow['current_price'] + (float) $lotRow['min_step'];

            if ($amount < $minRequired) {
                throw new RuntimeException("Минимальная ставка сейчас: {$minRequired} сом.");
            }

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
                    throw new RuntimeException('Слишком частые ставки. Подожди пару секунд.');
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

            $pdo->commit();
            $message = $antiSnipeTriggered
                ? "Ставка {$amount} сом принята! Сработал анти-снайпер: время продлено на 2 минуты."
                : "Ставка {$amount} сом принята! Ты сейчас лидер.";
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
    exit('Лот не найден');
}

$isOwner = $authUserId > 0 && (int) $lot['seller_id'] === $authUserId;
$isWinner = $authUserId > 0 && $lot['winner_id'] !== null && (int) $lot['winner_id'] === $authUserId;

$imagesStmt = $pdo->prepare('
    SELECT file_path
    FROM lot_images
    WHERE lot_id = :lot_id
    ORDER BY sort_order ASC, id ASC
');
$imagesStmt->execute(['lot_id' => $lotId]);
$lotImages = $imagesStmt->fetchAll(PDO::FETCH_COLUMN);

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
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($lot['title']) ?> — Кампусный аукцион</title>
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
    <p><a href="index.php">← Назад ко всем лотам</a></p>

    <?php if ($message): ?><div class="ok"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="card">
        <div class="gallery">
            <div class="main-photo-box">
                <?php if (!empty($lotImages)): ?>
                    <img id="mainLotPhoto" src="<?= htmlspecialchars((string) $lotImages[0]) ?>" alt="<?= htmlspecialchars($lot['title']) ?>">
                <?php else: ?>
                    <span>Фотографии не загружены</span>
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
                            <img src="<?= htmlspecialchars((string) $imgPath) ?>" alt="Фото <?= $idx + 1 ?>">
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
                    Продавец: <strong><?= $isOwner ? 'Вы (Участник #' . (int) $lot['seller_id'] . ')' : 'Участник #' . (int) $lot['seller_id'] ?></strong>
                    (<?= htmlspecialchars($lot['seller_uni'] ?: 'ВУЗ не указан') ?>)
                    <?= (int) $lot['seller_verified'] === 1 ? '<span class="badge">Проверен</span>' : '' ?>
                    · Локация: <strong><?= htmlspecialchars($lot['campus_zone']) ?></strong>
                </span>
            </div>

            <div class="lot-price-panel">
                <div>
                    <span class="lot-price-label">Текущая цена</span>
                    <strong class="lot-price"><?= number_format((float) $lot['current_price'], 0, '.', ' ') ?> сом</strong>
                </div>
                <span class="step-label">Шаг от <?= (float) $lot['min_step'] ?> сом</span>
            </div>

            <p class="lot-leader">
                Текущий лидер:
                <strong>
                    <?php if ($lot['winner_id'] === null): ?>
                        Пока нет ставок
                    <?php elseif ($isWinner): ?>
                        Вы (Участник #<?= (int) $lot['winner_id'] ?>)
                    <?php else: ?>
                        Участник #<?= (int) $lot['winner_id'] ?>
                    <?php endif; ?>
                </strong>
            </p>

            <div class="timer-row">
                До конца аукциона <span id="countdown" class="timer">загрузка...</span>
            </div>

            <?php if ($isExpired): ?>
                <p class="expired">Аукцион завершён.</p>

                <?php if ($canSeeContacts): ?>
                    <?php
                        $partnerData = $isWinner
                            ? ['name' => $lot['seller_name'], 'phone' => $lot['seller_phone'], 'verify_note' => $lot['seller_note']]
                            : ['name' => $lot['winner_name'], 'phone' => $lot['winner_phone'], 'verify_note' => $lot['winner_note']];
                        $chatLinks = getDealChatLinks($partnerData, $lot['title']);
                    ?>
                    <div class="deal-box">
                        <div style="font-weight:700; color:#166534;">
                            <?= $isWinner ? 'Вы выиграли лот! Контакты продавца для связи:' : 'Лот продан! Контакты победителя для передачи:' ?>
                        </div>
                        <div style="margin-top:6px; font-size:14px;">
                            Имя: <strong><?= htmlspecialchars((string) $partnerData['name']) ?></strong> ·
                            Телефон: <strong><?= htmlspecialchars((string) ($partnerData['phone'] ?: 'не указан')) ?></strong>
                            <?php if (!empty($partnerData['verify_note'])): ?>
                                · Telegram/заметка: <strong><?= htmlspecialchars((string) $partnerData['verify_note']) ?></strong>
                            <?php endif; ?>
                        </div>

                        <div class="chat-row">
                            <?php if ($chatLinks['whatsapp']): ?>
                                <a class="chat-wa" href="<?= htmlspecialchars($chatLinks['whatsapp']) ?>" target="_blank" rel="noopener">Перейти в WhatsApp</a>
                            <?php endif; ?>
                            <?php if ($chatLinks['telegram']): ?>
                                <a class="chat-tg" href="<?= htmlspecialchars($chatLinks['telegram']) ?>" target="_blank" rel="noopener">Перейти в Telegram</a>
                            <?php endif; ?>
                        </div>

                        <div style="margin-top:10px; font-size:13px; color:#334155;">
                            Передача вещи: <strong><?= $dealCompleted ? 'Сделка завершена' : 'Ожидает подтверждения' ?></strong>
                        </div>

                        <?php if (!$dealCompleted && !$userAlreadyConfirmed): ?>
                            <form method="POST">
                                <input type="hidden" name="action" value="confirm_handover">
                                <button type="submit" class="confirm-btn">Вещь передана / сделка завершена</button>
                            </form>
                        <?php elseif ($userAlreadyConfirmed && !$dealCompleted): ?>
                            <div style="margin-top:6px; font-size:12px; color:#475569;">Вы подтвердили передачу — ждём вторую сторону.</div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($isOwner): ?>
                <div class="owner-notice">
                    <strong>Это ваш лот</strong>
                    <span>Вы не можете делать ставку на собственный товар. Контакты победителя откроются после завершения торгов.</span>
                </div>
            <?php elseif (!$authUser): ?>
                <p class="auth-hint">
                    <a href="login.php">Войди</a> или <a href="register.php">зарегистрируйся</a>, чтобы сделать ставку.
                </p>
            <?php else: ?>
                <form class="bid-form" method="POST">
                    <input id="bidInput" type="number" name="amount" min="<?= (int) $suggestedBid ?>" step="1" value="<?= (int) $suggestedBid ?>" required>
                    <button class="quick-btn" type="button" onclick="addBid(50)">+50</button>
                    <button class="quick-btn" type="button" onclick="addBid(100)">+100</button>
                    <button class="bid-btn" type="submit">Сделать ставку</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0;">История ставок</h3>
        <?php if (empty($bids)): ?>
            <p style="margin:0; color:#64748b;">Ставок пока нет — будь первым.</p>
        <?php else: ?>
            <ul style="margin:0; padding-left:20px; line-height:1.7;">
                <?php foreach ($bids as $b): ?>
                    <?php $isMyBid = ($authUserId > 0 && (int) $b['bidder_id'] === $authUserId); ?>
                    <li>
                        <strong><?= number_format((float) $b['amount'], 0, '.', ' ') ?> сом</strong> —
                        <?= $isMyBid ? '<strong>Вы (Участник #' . (int) $b['bidder_id'] . ')</strong>' : 'Участник #' . (int) $b['bidder_id'] ?>
                        (<?= htmlspecialchars($b['university'] ?: 'ВУЗ не указан') ?>)
                        <?= (int) $b['is_verified'] === 1 ? '<span class="badge">Проверен</span>' : '' ?>
                        <?= (int) $b['is_winning'] === 1 ? '<strong>(лидер)</strong>' : '' ?>
                        <small style="color:#64748b;">(<?= htmlspecialchars($b['created_at']) ?>)</small>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <script>
        const endsAtMs = <?= $endsTimestamp ?>;
        const countdownEl = document.getElementById('countdown');
        let reloadedOnExpire = false;

        function updateTimer() {
            const diff = endsAtMs - Date.now();
            if (diff <= 0) {
                countdownEl.textContent = 'Время вышло';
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
                String(h).padStart(2, '0') + 'ч ' +
                String(m).padStart(2, '0') + 'м ' +
                String(s).padStart(2, '0') + 'с';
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
</body>
</html>