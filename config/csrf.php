<?php

declare(strict_types=1);

/**
 * CSRF-защита для всех POST-форм.
 *
 * Токен хранится в сессии, привязан к ID сессии и живёт 12 часов.
 * Проверка обязательна на любом POST-запросе (ставка, регистрация, лот,
 * подтверждение сделки, выход).
 */

const CSRF_TOKEN_NAME = 'csrf_token';
const CSRF_TTL_SECONDS = 43200; // 12 часов

function csrfSessionKey(): string
{
    return 'csrf_tokens';
}

/**
 * @return string[] активные токены (последний — текущий)
 */
function csrfTokens(): array
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $tokens = $_SESSION[csrfSessionKey()] ?? [];
    $now = time();

    // выбрасываем протухшие
    $tokens = array_values(array_filter(
        $tokens,
        static fn (array $t): bool => ($t['created'] ?? 0) + CSRF_TTL_SECONDS > $now
    ));

    if ($tokens === []) {
        $tokens[] = ['value' => bin2hex(random_bytes(32)), 'created' => $now];
    }

    $_SESSION[csrfSessionKey()] = $tokens;

    return $tokens;
}

function csrfToken(): string
{
    $tokens = csrfTokens();
    return (string) end($tokens)['value'];
}

/** Скрытое поле для вставки в форму. */
function csrfField(): string
{
    return '<input type="hidden" name="' . CSRF_TOKEN_NAME . '" value="'
        . htmlspecialchars(csrfToken(), ENT_QUOTES) . '">';
}

function csrfValidate(?string $token): bool
{
    if (!is_string($token) || $token === '') {
        return false;
    }

    foreach (csrfTokens() as $t) {
        if (hash_equals((string) $t['value'], $token)) {
            return true;
        }
    }

    return false;
}

/**
 * Guard: вызываеться в самом начале обработки любого POST-запроса.
 * При невалидном токене — 419 и остановка выполнения.
 */
function csrfRequire(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    $token = $_POST[CSRF_TOKEN_NAME] ?? null;

    if (!csrfValidate(is_string($token) ? $token : null)) {
        http_response_code(419);
        $message = 'Сессия формы истекла или запрос подделан. Обнови страницу и попробуй снова.';
        exit(function_exists('t') ? t($message) : $message);
    }
}
