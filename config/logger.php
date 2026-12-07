<?php

declare(strict_types=1);

/**
 * Минимальный логгер приложения. Пишет в storage/logs/app.log, чтобы код
 * подтверждения email можно было отдавать разработчику через лог, а не через
 * страницу браузера.
 */
function appLog(string $message, string $level = 'info'): void
{
    static $dirReady = false;

    $dir = __DIR__ . '/../storage/logs';
    if (!$dirReady) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $dirReady = true;
    }

    $line = sprintf(
        "[%s] %s: %s%s",
        date('Y-m-d H:i:s'),
        strtoupper($level),
        $message,
        PHP_EOL
    );

    @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
}
