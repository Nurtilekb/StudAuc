<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../src/auction.php';

$user = requireClient();
$userId = (int) $user['id'];
$pdo = getDb();

// Закрываем лоты, у которых истекло время, чтобы свежие сделки сразу появились в кабинете
closeExpiredLots();

$dealMessage = null;
$dealError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_handover') {
    $targetLotId = (int) ($_POST['lot_id'] ?? 0);
    $openChatAfter = !empty($_POST['open_chat']);

    try {
        $dealMessage = confirmDealHandover($targetLotId, $userId);

        if ($openChatAfter) {
            $infoStmt = $pdo->prepare('
                SELECT l.title, l.seller_id,
                       s.phone AS seller_phone, s.verify_note AS seller_note,
                       w.phone AS buyer_phone, w.verify_note AS buyer_note
                FROM lots l
                JOIN users s ON s.id = l.seller_id
                JOIN users w ON w.id = l.winner_id
                WHERE l.id = :id
            ');
            $infoStmt->execute(['id' => $targetLotId]);
            $info = $infoStmt->fetch();

            if ($info) {
                $partner = ((int) $info['seller_id'] === $userId)
                    ? ['phone' => $info['buyer_phone'], 'verify_note' => $info['buyer_note']]
                    : ['phone' => $info['seller_phone'], 'verify_note' => $info['seller_note']];
                $links = getDealChatLinks($partner, (string) $info['title']);

                if (!empty($links['primary'])) {
                    header('Location: ' . $links['primary']);
                    exit;
                }
            }
        }
    } catch (Throwable $e) {
        $dealError = $e->getMessage();
    }
}

// 1. Завершённые сделки (я продавец с победителем ИЛИ я победитель)
$dealsStmt = $pdo->prepare("
    SELECT l.*,
           d.status AS deal_status, d.seller_confirmed, d.buyer_confirmed,
           (SELECT li.file_path FROM lot_images li WHERE li.lot_id = l.id ORDER BY li.sort_order ASC, li.id ASC LIMIT 1) AS cover_image,
           s.full_name AS seller_name, s.phone AS seller_phone, s.university AS seller_uni,
           s.campus_zone AS seller_zone, s.verify_note AS seller_note,
           w.full_name AS buyer_name, w.phone AS buyer_phone, w.university AS buyer_uni,
           w.campus_zone AS buyer_zone, w.verify_note AS buyer_note
    FROM lots l
    JOIN users s ON s.id = l.seller_id
    JOIN users w ON w.id = l.winner_id
    LEFT JOIN deals d ON d.lot_id = l.id
    WHERE l.status = 'finished'
      AND (l.seller_id = :uid_seller OR l.winner_id = :uid_buyer)
    ORDER BY l.ends_at DESC
");
$dealsStmt->execute([
    'uid_seller' => $userId,
    'uid_buyer'  => $userId,
]);
$deals = $dealsStmt->fetchAll();

// 2. Активные лоты, в которых студент делал ставки
$myBidsStmt = $pdo->prepare("
    SELECT l.id, l.title, l.current_price, l.min_step, l.winner_id, l.ends_at, l.campus_zone,
           (SELECT li.file_path FROM lot_images li WHERE li.lot_id = l.id ORDER BY li.sort_order ASC, li.id ASC LIMIT 1) AS cover_image,
           MAX(b.amount) AS my_max_bid
    FROM bids b
    JOIN lots l ON l.id = b.lot_id
    WHERE b.bidder_id = :uid
      AND l.status = 'active'
      AND l.ends_at > NOW()
    GROUP BY l.id, l.title, l.current_price, l.min_step, l.winner_id, l.ends_at, l.campus_zone
    ORDER BY l.ends_at ASC
");
$myBidsStmt->execute(['uid' => $userId]);
$activeBids = $myBidsStmt->fetchAll();

// 3. Все лоты, выставленные самим пользователем
$myLotsStmt = $pdo->prepare("
    SELECT l.*,
           (SELECT li.file_path FROM lot_images li WHERE li.lot_id = l.id ORDER BY li.sort_order ASC, li.id ASC LIMIT 1) AS cover_image,
           w.full_name AS winner_name,
           (SELECT COUNT(*) FROM bids b WHERE b.lot_id = l.id) AS bids_count
    FROM lots l
    LEFT JOIN users w ON w.id = l.winner_id
    WHERE l.seller_id = :uid
    ORDER BY l.id DESC
");
$myLotsStmt->execute(['uid' => $userId]);
$myLots = $myLotsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('Мои лоты и ставки — Кампусный аукцион'), ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
            max-width: 900px;
            margin: 28px auto;
            padding: 0 16px;
            background: #f4f6fb;
            color: #0f172a;
        }
        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 22px;
            padding-bottom: 14px;
            border-bottom: 1px solid #e2e8f0;
        }
        .top-bar h1 { margin: 0; font-size: 24px; }
        .nav-links { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 14px;
            background: #2563eb;
            color: #fff;
            text-decoration: none;
            border: none;
            border-radius: 9px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn:hover { background: #1d4ed8; }
        .btn-sec {
            background: #fff;
            color: #1e293b;
            border: 1px solid #cbd5e1;
            font-weight: 500;
        }
        .btn-wa { background: #16a34a; }
        .btn-wa:hover { background: #15803d; }
        .btn-tg { background: #0284c7; }
        .btn-tg:hover { background: #0369a1; }
        .btn-dark { background: #0f172a; }
        .btn-dark:hover { background: #1e293b; }
        .ok { background: #dcfce7; color: #166534; padding: 12px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 14px; }
        .err { background: #fee2e2; color: #991b1b; padding: 12px 14px; border-radius: 10px; margin-bottom: 14px; font-size: 14px; }
        .section-title {
            margin: 26px 0 12px;
            font-size: 19px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .count-pill {
            background: #e2e8f0;
            color: #334155;
            font-size: 13px;
            padding: 2px 9px;
            border-radius: 999px;
        }
        .card {
            background: #fff;
            padding: 16px;
            border-radius: 14px;
            margin-bottom: 12px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05);
            display: flex;
            gap: 16px;
            align-items: flex-start;
        }
        .thumb {
            width: 112px;
            height: 112px;
            border-radius: 10px;
            overflow: hidden;
            background: #eef2f6;
            border: 1px solid #e2e8f0;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #64748b;
            font-size: 12px;
        }
        .thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .body { flex: 1; min-width: 0; }
        .body h3 { margin: 0 0 6px; font-size: 17px; }
        .meta { color: #475569; font-size: 13px; line-height: 1.5; margin-bottom: 8px; }
        .badge {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
        }
        .badge-lead { background: #dcfce7; color: #166534; }
        .badge-outbid { background: #fee2e2; color: #991b1b; }
        .badge-role { background: #e0f2fe; color: #0369a1; }
        .badge-muted { background: #f1f5f9; color: #475569; }
        .contact-box {
            background: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 12px 14px;
            margin-top: 8px;
            font-size: 14px;
            line-height: 1.5;
        }
        .action-row {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 10px;
        }
        .empty-box {
            background: #fff;
            padding: 16px;
            border-radius: 12px;
            color: #64748b;
            font-size: 14px;
        }
        @media (max-width: 600px) {
            .card { flex-direction: column; }
            .thumb { width: 100%; height: 180px; }
        }
    </style>
</head>
<body>
    <div class="top-bar">
        <h1><?= htmlspecialchars(t('Мои лоты и ставки'), ENT_QUOTES, 'UTF-8') ?></h1>
        <div class="nav-links">
            <a class="btn btn-sec" href="index.php"><?= htmlspecialchars(t('← Каталог'), ENT_QUOTES, 'UTF-8') ?></a>
            <a class="btn btn-sec" href="profile.php"><?= htmlspecialchars(t('Профиль'), ENT_QUOTES, 'UTF-8') ?></a>
            <a class="btn" href="create_lot.php"><?= htmlspecialchars(t('+ Выставить лот'), ENT_QUOTES, 'UTF-8') ?></a>
        </div>
    </div>

    <?php if ($dealMessage): ?><div class="ok"><?= htmlspecialchars(t($dealMessage), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($dealError): ?><div class="err"><?= htmlspecialchars(t($dealError), ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>

    <!-- 1. ЗАВЕРШЁННЫЕ СДЕЛКИ И КОНТАКТЫ -->
    <h2 class="section-title">
        <?= htmlspecialchars(t('Завершённые сделки и контакты'), ENT_QUOTES, 'UTF-8') ?>
        <span class="count-pill"><?= count($deals) ?></span>
    </h2>

    <?php if (empty($deals)): ?>
        <div class="empty-box"><?= htmlspecialchars(t('Пока нет завершённых сделок. Как только таймер выигранного или проданного лота закончится, здесь появятся контакты и кнопки перехода в чат.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
        <?php foreach ($deals as $deal): ?>
            <?php
                $isSeller = ((int) $deal['seller_id'] === $userId);
                $partnerData = $isSeller
                    ? [
                        'name'        => $deal['buyer_name'],
                        'phone'       => $deal['buyer_phone'],
                        'uni'         => $deal['buyer_uni'],
                        'zone'        => $deal['buyer_zone'],
                        'verify_note' => $deal['buyer_note'],
                    ]
                    : [
                        'name'        => $deal['seller_name'],
                        'phone'       => $deal['seller_phone'],
                        'uni'         => $deal['seller_uni'],
                        'zone'        => $deal['seller_zone'],
                        'verify_note' => $deal['seller_note'],
                    ];

                $chatLinks = getDealChatLinks($partnerData, (string) $deal['title']);
                $finalPrice = (float) $deal['current_price'];
                $fee = round($finalPrice * 0.05, 0);

                $isDealDone = (($deal['deal_status'] ?? '') === 'completed');
                $alreadyConfirmed = ($isSeller && (int) ($deal['seller_confirmed'] ?? 0) === 1)
                    || (!$isSeller && (int) ($deal['buyer_confirmed'] ?? 0) === 1);
            ?>
            <div class="card">
                <div class="thumb">
                    <?php if (!empty($deal['cover_image'])): ?>
                        <img src="<?= htmlspecialchars($deal['cover_image']) ?>" alt="">
                    <?php else: ?>
                        <span><?= htmlspecialchars(t('Без фото'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
                <div class="body">
                    <div style="margin-bottom:6px; display:flex; gap:8px; flex-wrap:wrap;">
                        <span class="badge badge-role"><?= htmlspecialchars(t($isSeller ? 'Ты продал лот' : 'Ты выиграл лот'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="badge <?= $isDealDone ? 'badge-lead' : 'badge-muted' ?>">
                            <?= htmlspecialchars(t($isDealDone ? 'Сделка завершена' : 'Ожидает передачи вещи'), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <h3><a href="lot.php?id=<?= (int) $deal['id'] ?>" style="color:#0f172a; text-decoration:none;"><?= htmlspecialchars($deal['title']) ?></a></h3>
                    <div class="meta">
                        <?= htmlspecialchars(t('Итоговая цена:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= number_format($finalPrice, 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ($isSeller): ?>
                            · <?= htmlspecialchars(t('Комиссия платформы (5%):'), ENT_QUOTES, 'UTF-8') ?> <strong><?= number_format($fee, 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php endif; ?>
                        · <?= htmlspecialchars(t('Локация передачи:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($deal['campus_zone']) ?></strong>
                    </div>

                    <div class="contact-box">
                        <strong><?= htmlspecialchars(t($isSeller ? 'Контакты покупателя:' : 'Контакты продавца:'), ENT_QUOTES, 'UTF-8') ?></strong><br>
                        <?= htmlspecialchars(t('Имя:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) $partnerData['name']) ?></strong>
                        (<?= htmlspecialchars((string) ($partnerData['uni'] ?: t('ВУЗ не указан'))) ?>, <?= htmlspecialchars((string) ($partnerData['zone'] ?: t('район не указан'))) ?>)<br>
                        <?= htmlspecialchars(t('Телефон:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) ($partnerData['phone'] ?: t('не указан'))) ?></strong>
                        <?php if (!empty($partnerData['verify_note'])): ?>
                            <br><?= htmlspecialchars(t('Telegram / заметка:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars((string) $partnerData['verify_note']) ?></strong>
                        <?php endif; ?>

                        <div class="action-row">
                            <?php if ($chatLinks['whatsapp']): ?>
                                <a class="btn btn-wa" href="<?= htmlspecialchars($chatLinks['whatsapp']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t('Чат в WhatsApp'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                            <?php if ($chatLinks['telegram']): ?>
                                <a class="btn btn-tg" href="<?= htmlspecialchars($chatLinks['telegram']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(t('Чат в Telegram'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                        </div>

                        <?php if (!$isDealDone && !$alreadyConfirmed): ?>
                            <form method="POST" class="action-row">
                                <input type="hidden" name="action" value="confirm_handover">
                                <input type="hidden" name="lot_id" value="<?= (int) $deal['id'] ?>">
                                <button type="submit" class="btn btn-dark"><?= htmlspecialchars(t('Вещь передана / сделка завершена'), ENT_QUOTES, 'UTF-8') ?></button>
                                <?php if (!empty($chatLinks['primary'])): ?>
                                    <button type="submit" name="open_chat" value="1" class="btn btn-wa"><?= htmlspecialchars(t('Подтвердить и перейти в чат →'), ENT_QUOTES, 'UTF-8') ?></button>
                                <?php endif; ?>
                            </form>
                        <?php elseif ($alreadyConfirmed && !$isDealDone): ?>
                            <div style="margin-top:8px; font-size:12px; color:#64748b;"><?= htmlspecialchars(t('Ты подтвердил передачу вещи — ждём подтверждение второй стороны.'), ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <!-- 2. МОИ АКТИВНЫЕ СТАВКИ -->
    <h2 class="section-title">
        <?= htmlspecialchars(t('Мои активные ставки'), ENT_QUOTES, 'UTF-8') ?>
        <span class="count-pill"><?= count($activeBids) ?></span>
    </h2>

    <?php if (empty($activeBids)): ?>
        <div class="empty-box"><?= htmlspecialchars(t('Сейчас у тебя нет ставок в активных аукционах.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
        <?php foreach ($activeBids as $bidLot): ?>
            <?php $isLeading = ((int) $bidLot['winner_id'] === $userId); ?>
            <div class="card">
                <div class="thumb">
                    <?php if (!empty($bidLot['cover_image'])): ?>
                        <img src="<?= htmlspecialchars($bidLot['cover_image']) ?>" alt="">
                    <?php else: ?>
                        <span><?= htmlspecialchars(t('Без фото'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
                <div class="body">
                    <div style="margin-bottom:6px;">
                        <?php if ($isLeading): ?>
                            <span class="badge badge-lead"><?= htmlspecialchars(t('Ты лидируешь'), ENT_QUOTES, 'UTF-8') ?></span>
                        <?php else: ?>
                            <span class="badge badge-outbid"><?= htmlspecialchars(t('Ставка перебита'), ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                    </div>
                    <h3><?= htmlspecialchars($bidLot['title']) ?></h3>
                    <div class="meta">
                        <?= htmlspecialchars(t('Твоя ставка:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= number_format((float) $bidLot['my_max_bid'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong> ·
                        <?= htmlspecialchars(t('Текущая цена:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= number_format((float) $bidLot['current_price'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong><br>
                        <?= htmlspecialchars(t('До конца:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($bidLot['ends_at']) ?></strong> · <?= htmlspecialchars(t('Локация:'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars($bidLot['campus_zone']) ?>
                    </div>
                    <a class="btn" href="lot.php?id=<?= (int) $bidLot['id'] ?>">
                        <?= htmlspecialchars(t($isLeading ? 'Открыть лот' : 'Перебить ставку'), ENT_QUOTES, 'UTF-8') ?>
                    </a>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <!-- 3. МОИ ВЫСТАВЛЕННЫЕ ЛОТЫ -->
    <h2 class="section-title">
        <?= htmlspecialchars(t('Мои выставленные лоты'), ENT_QUOTES, 'UTF-8') ?>
        <span class="count-pill"><?= count($myLots) ?></span>
    </h2>

    <?php if (empty($myLots)): ?>
        <div class="empty-box"><?= htmlspecialchars(t('Ты ещё не выставлял ни одного лота.'), ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
        <?php foreach ($myLots as $myLot): ?>
            <?php
                $statusLabel = match ($myLot['status']) {
                    'active'   => [t('Идёт торг'), 'badge-role'],
                    'finished' => [t('Продан'), 'badge-lead'],
                    default    => [t('Завершён без ставок'), 'badge-muted'],
                };
            ?>
            <div class="card">
                <div class="thumb">
                    <?php if (!empty($myLot['cover_image'])): ?>
                        <img src="<?= htmlspecialchars($myLot['cover_image']) ?>" alt="">
                    <?php else: ?>
                        <span><?= htmlspecialchars(t('Без фото'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                </div>
                <div class="body">
                    <div style="margin-bottom:6px;">
                        <span class="badge <?= $statusLabel[1] ?>"><?= $statusLabel[0] ?></span>
                    </div>
                    <h3><?= htmlspecialchars($myLot['title']) ?></h3>
                    <div class="meta">
                        <?= htmlspecialchars(t('Цена:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= number_format((float) $myLot['current_price'], 0, '.', ' ') ?> <?= htmlspecialchars(t('сом'), ENT_QUOTES, 'UTF-8') ?></strong> ·
                        <?= htmlspecialchars(t('Ставок:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= (int) $myLot['bids_count'] ?></strong>
                        <?php if (!empty($myLot['winner_name'])): ?>
                            · <?= htmlspecialchars(t('Лидер/покупатель:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($myLot['winner_name']) ?></strong>
                        <?php endif; ?>
                        <br><?= htmlspecialchars(t('Окончание:'), ENT_QUOTES, 'UTF-8') ?> <strong><?= htmlspecialchars($myLot['ends_at']) ?></strong>
                    </div>
                    <a class="btn btn-sec" href="lot.php?id=<?= (int) $myLot['id'] ?>"><?= htmlspecialchars(t('Перейти к лоту'), ENT_QUOTES, 'UTF-8') ?></a>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>