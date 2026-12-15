<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/../src/helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
        'path'     => '/',
    ]);
    session_start();
}

require_once __DIR__ . '/../src/i18n.php';
setRequestLanguage();

function currentUser(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = getDb()->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || (int) ($user['is_active'] ?? 1) !== 1) {
        unset($_SESSION['user_id'], $_SESSION['csrf_tokens']);
        return null;
    }

    return $user;
}

/** Отдельная сессия после входа/выхода — защита от session fixation. */
function loginSession(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    unset($_SESSION['csrf_tokens']);
}

function logoutSession(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function requireLogin(): array
{
    $user = currentUser();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    return $user;
}

function requireClient(): array
{
    $user = requireLogin();

    if (($user['role'] ?? 'client') !== 'client') {
        http_response_code(403);
        exit(t('Администраторский аккаунт не может участвовать в торгах.'));
    }

    if (!isUserVerified($user)) {
        header('Location: student_verification.php?required=1');
        exit;
    }

    return $user;
}

function requireAdmin(): array
{
    $user = requireLogin();

    if (($user['role'] ?? 'client') !== 'admin') {
        http_response_code(403);
        exit(t('Доступ разрешён только администраторам.'));
    }

    return $user;
}

function requireCompletedProfile(): array
{
    $user = requireClient();
    if ((int) $user['profile_completed'] !== 1 || (int) $user['email_verified'] !== 1) {
        header('Location: profile.php?need_complete=1');
        exit;
    }
    return $user;
}

function isUserVerified(array $user): bool
{
    return (int) ($user['is_verified'] ?? 0) === 1;
}
