<?php

declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/logger.php';

date_default_timezone_set('Asia/Bishkek');

function getDb(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $s = settings();
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=utf8mb4',
            $s['db_host'],
            $s['db_name']
        );

        try {
            $pdo = new PDO($dsn, (string) $s['db_user'], (string) $s['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            appLog('DB connection failed: ' . $e->getMessage());
            // Не показываем креденты/стектрейс пользователю.
            http_response_code(503);
            exit('Сервис временно недоступен. Попробуй позже.');
        }
    }

    return $pdo;
}
