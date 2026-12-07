<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

function ensureDealsTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS deals (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            lot_id INT UNSIGNED NOT NULL UNIQUE,
            seller_id INT UNSIGNED NOT NULL,
            buyer_id INT UNSIGNED NOT NULL,
            final_price DECIMAL(10,2) NOT NULL,
            platform_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            seller_payout DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status ENUM('pending_meetup', 'completed') NOT NULL DEFAULT 'pending_meetup',
            seller_confirmed TINYINT(1) NOT NULL DEFAULT 0,
            buyer_confirmed TINYINT(1) NOT NULL DEFAULT 0,
            completed_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_deals_seller (seller_id),
            INDEX idx_deals_buyer (buyer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function getDealForLot(int $lotId): ?array
{
    $pdo = getDb();
    ensureDealsTable($pdo);

    $stmt = $pdo->prepare('SELECT * FROM deals WHERE lot_id = :lot_id LIMIT 1');
    $stmt->execute(['lot_id' => $lotId]);
    $deal = $stmt->fetch();

    return $deal ?: null;
}

function confirmDealHandover(int $lotId, int $userId, float $commissionRate = 0.05): string
{
    $pdo = getDb();
    ensureDealsTable($pdo);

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
            throw new RuntimeException('Сделка ещё не сформирована или лот не завершён.');
        }

        $sellerId = (int) $lot['seller_id'];
        $buyerId = (int) $lot['winner_id'];

        if ($userId !== $sellerId && $userId !== $buyerId) {
            throw new RuntimeException('Подтвердить передачу вещи могут только продавец или победитель.');
        }

        $dealStmt = $pdo->prepare('SELECT * FROM deals WHERE lot_id = :lot_id FOR UPDATE');
        $dealStmt->execute(['lot_id' => $lotId]);
        $deal = $dealStmt->fetch();

        if (!$deal) {
            $finalPrice = (float) $lot['current_price'];
            $fee = round($finalPrice * $commissionRate, 2);
            $payout = round($finalPrice - $fee, 2);

            $ins = $pdo->prepare('
                INSERT INTO deals (
                    lot_id, seller_id, buyer_id, final_price, platform_fee, seller_payout, status
                ) VALUES (
                    :lot_id, :seller_id, :buyer_id, :final_price, :platform_fee, :seller_payout, "pending_meetup"
                )
            ');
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
            return 'Сделка завершена! Оба участника подтвердили передачу вещи.';
        }
        return 'Твоё подтверждение сохранено. Ожидаем подтверждение второй стороны.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function closeExpiredLots(float $commissionRate = 0.05): int
{
    $pdo = getDb();
    ensureDealsTable($pdo);

    $stmt = $pdo->query("
        SELECT id
        FROM lots
        WHERE status = 'active' AND ends_at <= NOW()
        LIMIT 50
    ");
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

                $insDeal = $pdo->prepare('
                    INSERT IGNORE INTO deals (
                        lot_id, seller_id, buyer_id, final_price, platform_fee, seller_payout, status
                    ) VALUES (
                        :lot_id, :seller_id, :buyer_id, :final_price, :platform_fee, :seller_payout, "pending_meetup"
                    )
                ');
                $insDeal->execute([
                    'lot_id'        => $lot['id'],
                    'seller_id'     => $lot['seller_id'],
                    'buyer_id'      => $lot['winner_id'],
                    'final_price'   => $finalPrice,
                    'platform_fee'  => $fee,
                    'seller_payout' => $sellerPayout,
                ]);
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
        }
    }

    return $closedCount;
}

function buildWhatsappUrl(?string $phone, string $lotTitle): ?string
{
    if (!$phone) {
        return null;
    }
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === '') {
        return null;
    }
    if (str_starts_with($digits, '0') && strlen($digits) === 10) {
        $digits = '996' . substr($digits, 1);
    }
    $text = rawurlencode("Привет! По поводу лота «{$lotTitle}» на Студенческом аукционе.");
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