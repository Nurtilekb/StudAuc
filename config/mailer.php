<?php

declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/logger.php';

/**
 * Отправка кода подтверждения email.
 *
 * ВАЖНО: код никогда не возвращается в браузер и не кладётся в сессию —
 * иначе любой мог бы подтвердить чужой email. В режиме mailer=log код
 * пишется в storage/logs/app.log (это допустимо только для локальной разработки).
 */
function sendVerificationEmail(string $to, string $fullName, string $code): bool
{
    $s = settings();

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        appLog('Refused to send verify code to invalid email', 'warning');
        return false;
    }

    $subject = 'Код подтверждения — Студенческий аукцион';
    $body = "Привет, {$fullName}!\n\n"
        . "Твой код подтверждения: {$code}\n"
        . "Код действует " . round(((int) $s['verify_code_ttl']) / 60) . " минут.\n\n"
        . "Если ты не регистрировался на Студенческом аукционе — просто игнорируй это письмо.\n";
    $headers = "From: no-reply@campus-auction.local\r\nContent-Type: text/plain; charset=utf-8";

    if ((string) $s['mailer'] === 'log') {
        appLog(sprintf('VERIFY CODE for %s: %s', $to, $code));
        return true;
    }

    $sent = @mail($to, $subject, $body, $headers);
    if (!$sent) {
        appLog('Failed to send verification email to ' . $to, 'error');
    }

    return $sent;
}
