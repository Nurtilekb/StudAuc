<?php

declare(strict_types=1);

function addAuctionNotification(PDO $pdo, int $userId, int $lotId, string $type, ?float $amount = null): void
{
    $stmt = $pdo->prepare('
        INSERT INTO notifications (user_id, lot_id, type, amount)
        VALUES (:user_id, :lot_id, :type, :amount)
    ');
    $stmt->execute([
        'user_id' => $userId,
        'lot_id' => $lotId,
        'type' => $type,
        'amount' => $amount,
    ]);
}
