<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/settings.php';
require_once __DIR__ . '/../config/logger.php';
require_once __DIR__ . '/notifications.php';

/**
 * Домен аукциона: закрытие истёкших лотов, сделки, ссылки на чат.
 * (Раньше этот файл лежал в config/, хотя бизнес-логика к конфигам отношения не имеет.)
 */

/**
 * Таблица deals создаётся миграцией sql/schema.sql — приложению больше не нужны
 * привилегии DDL. Функция оставлена для совместимости со старыми вызовами.
 */
function ensureDealsTable(PDO $pdo): void
{
    // Намеренно пусто: схема БД управляется только через sql/schema.sql / миграции.
}

function getDealForLot(int $lotId): ?array
{
    $stmt = getDb()->prepare('SELECT * FROM deals WHERE lot_id = :lot_id LIMIT 1');
    $stmt->execute(['lot_id' => $lotId]);
    $deal = $stmt->fetch();

    return $deal ?: null;
}

/**
 * Подтверждение передачи вещи продавцом или покупателем.
 * Комиссия берётся из настроек и фиксируется в сделке один раз.
 */
function confirmDealHandover(int $lotId, int $userId): string
{
    $pdo = getDb();
    $commissionRate = (float) settings()['platform_commission_rate'];

    $pdo->beginTransaction();

    try {
        $lotStmt = $pdo->prepare('
            SELECT id, seller_id, winner_id, current_price, status
            FROM lots
            WHERE id = :id
            FOR UPDATE
        ');
        $lotStmt->execute(['id' => $lotId]);
        $lot = $lotStmt->fetch();

        if (!$lot || $lot['status'] !== 'finished' || $lot['winner_id'] === null) {
            throw new RuntimeException(t('Сделка ещё не сформирована или лот не завершён.'));
        }

        $sellerId = (int) $lot['seller_id'];
        $buyerId = (int) $lot['winner_id'];

        if ($userId !== $sellerId && $userId !== $buyerId) {
            throw new RuntimeException(t('Подтвердить передачу вещи могут только продавец или победитель.'));
        }

        $dealStmt = $pdo->prepare('SELECT * FROM deals WHERE lot_id = :lot_id FOR UPDATE');
        $dealStmt->execute(['lot_id' => $lotId]);
        $deal = $dealStmt->fetch();

        if (!$deal) {
            $finalPrice = (float) $lot['current_price'];
            $fee = round($finalPrice * $commissionRate, 2);
            $payout = round($finalPrice - $fee, 2);

            $ins = $pdo->prepare("
                INSERT INTO deals (
                    lot_id, seller_id, buyer_id, final_price, platform_fee, seller_payout, status
                ) VALUES (
                    :lot_id, :seller_id, :buyer_id, :final_price, :platform_fee, :seller_payout, 'pending_meetup'
                )
            ");
            $ins->execute([
                'lot_id'        => $lotId,
                'seller_id'     => $sellerId,
                'buyer_id'      => $buyerId,
                'final_price'   => $finalPrice,
                'platform_fee'  => $fee,
                'seller_payout' => $payout,
            ]);

            $dealStmt->execute(['lot_id' => $lotId]);
            $deal = $dealStmt->fetch();
        }

        $sellerConfirmed = (int) $deal['seller_confirmed'];
        $buyerConfirmed = (int) $deal['buyer_confirmed'];

        if ($userId === $sellerId) {
            $sellerConfirmed = 1;
        }
        if ($userId === $buyerId) {
            $buyerConfirmed = 1;
        }

        $isCompleted = ($sellerConfirmed === 1 && $buyerConfirmed === 1);
        $newStatus = $isCompleted ? 'completed' : 'pending_meetup';
        $completedAt = $isCompleted ? (new DateTimeImmutable())->format('Y-m-d H:i:s') : null;

        $upd = $pdo->prepare('
            UPDATE deals
            SET seller_confirmed = :seller_confirmed,
                buyer_confirmed = :buyer_confirmed,
                status = :status,
                completed_at = COALESCE(:completed_at, completed_at)
            WHERE lot_id = :lot_id
        ');
        $upd->execute([
            'seller_confirmed' => $sellerConfirmed,
            'buyer_confirmed'  => $buyerConfirmed,
            'status'           => $newStatus,
            'completed_at'     => $completedAt,
            'lot_id'           => $lotId,
        ]);

        $pdo->commit();

        if ($isCompleted) {
            return t('Сделка завершена! Оба участника подтвердили передачу вещи.');
        }
        return t('Твоё подтверждение сохранено. Ожидаем подтверждение второй стороны.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Закрывает лоты с истёкшим таймером: finished (есть победитель) или expired.
 * Вызывается из cron и при посещении страниц лота/кабинета.
 */
function closeExpiredLots(int $limit = 50): int
{
    $pdo = getDb();
    $commissionRate = (float) settings()['platform_commission_rate'];

    $stmt = $pdo->prepare('
        SELECT id
        FROM lots
        WHERE status = \'active\' AND ends_at <= NOW()
        LIMIT :limit
    ');
    $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $expiredIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($expiredIds)) {
        return 0;
    }

    $closedCount = 0;

    foreach ($expiredIds as $lotId) {
        try {
            $pdo->beginTransaction();

            $lock = $pdo->prepare('
                SELECT id, seller_id, winner_id, current_price, status
                FROM lots
                WHERE id = :id
                FOR UPDATE
            ');
            $lock->execute(['id' => (int) $lotId]);
            $lot = $lock->fetch();

            if (!$lot || $lot['status'] !== 'active') {
                $pdo->rollBack();
                continue;
            }

            if ($lot['winner_id'] !== null) {
                $pdo->prepare("UPDATE lots SET status = 'finished' WHERE id = :id")
                    ->execute(['id' => $lot['id']]);

                $finalPrice = (float) $lot['current_price'];
                $fee = round($finalPrice * $commissionRate, 2);
                $sellerPayout = round($finalPrice - $fee, 2);

                $insDeal = $pdo->prepare("
                    INSERT IGNORE INTO deals (
                        lot_id, seller_id, buyer_id, final_price, platform_fee, seller_payout, status
                    ) VALUES (
                        :lot_id, :seller_id, :buyer_id, :final_price, :platform_fee, :seller_payout, 'pending_meetup'
                    )
                ");
                $insDeal->execute([
                    'lot_id'        => $lot['id'],
                    'seller_id'     => $lot['seller_id'],
                    'buyer_id'      => $lot['winner_id'],
                    'final_price'   => $finalPrice,
                    'platform_fee'  => $fee,
                    'seller_payout' => $sellerPayout,
                ]);
                addAuctionNotification($pdo, (int) $lot['winner_id'], (int) $lot['id'], 'auction_won', $finalPrice);
                addAuctionNotification($pdo, (int) $lot['seller_id'], (int) $lot['id'], 'auction_sold', $finalPrice);
            } else {
                $pdo->prepare("UPDATE lots SET status = 'expired' WHERE id = :id")
                    ->execute(['id' => $lot['id']]);
            }

            $pdo->commit();
            $closedCount++;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            appLog('closeExpiredLots failed for lot ' . $lotId . ': ' . $e->getMessage(), 'error');
        }
    }

    return $closedCount;
}

function buildWhatsappUrl(?string $phone, string $lotTitle): ?string
{
    if (!$phone) {
        return null;
    }
    $digits = preg_replace('/\D+/', '', (string) $phone);
    if ($digits === '' || $digits === null) {
        return null;
    }
    if (str_starts_with($digits, '0') && strlen($digits) === 10) {
        $digits = '996' . substr($digits, 1);
    }
    $text = rawurlencode(t('Привет! По поводу лота «%s» на Студенческом аукционе.', $lotTitle));
    return "https://wa.me/{$digits}?text={$text}";
}

function buildTelegramUrl(?string $verifyNote): ?string
{
    if (!$verifyNote) {
        return null;
    }
    if (preg_match('/@([a-zA-Z0-9_]{4,32})/', $verifyNote, $m)) {
        return 'https://t.me/' . $m[1];
    }
    return null;
}

function getDealChatLinks(array $partner, string $lotTitle): array
{
    $waUrl = buildWhatsappUrl($partner['phone'] ?? null, $lotTitle);
    $tgUrl = buildTelegramUrl($partner['verify_note'] ?? null);

    return [
        'whatsapp' => $waUrl,
        'telegram' => $tgUrl,
        'primary'  => $tgUrl ?: $waUrl,
    ];
}
