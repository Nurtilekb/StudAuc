<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/settings.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../src/auction.php';

/**
 * Фоновая задача: закрытие истёкших аукционов.
 *
 * Cron (каждую минуту):
 *   * * * * * /usr/bin/php /path/to/project/scripts/cron_close_lots.php >> /var/log/auction_cron.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Скрипт запускается только из командной строки.');
}

$pdo = getDb();

// Advisory-lock, чтобы два параллельных запуска cron не дрались за одни лоты.
$lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$lockStmt->execute(['campus_auction_close_lots']);
$locked = (int) $lockStmt->fetchColumn() === 1;

if (!$locked) {
    fwrite(STDOUT, "Другой процесс уже закрывает лоты — выходим.\n");
    exit(0);
}

try {
    $closed = closeExpiredLots(200);
    fwrite(STDOUT, sprintf("[%s] Закрыто лотов: %d\n", date('Y-m-d H:i:s'), $closed));
} finally {
    $rel = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $rel->execute(['campus_auction_close_lots']);
}

exit(0);
