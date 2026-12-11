<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';

$email = mb_strtolower(trim($argv[1] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php scripts/grant_admin.php admin@example.com\n");
    exit(1);
}

$pdo = getDb();
$stmt = $pdo->prepare('SELECT id, role FROM users WHERE email = :email LIMIT 1');
$stmt->execute(['email' => $email]);
$user = $stmt->fetch();

if (!$user) {
    fwrite(STDERR, "No user found for {$email}. Register a client account first.\n");
    exit(1);
}

if ($user['role'] !== 'admin') {
    $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = :id")
        ->execute(['id' => (int) $user['id']]);
}

fwrite(STDOUT, "Administrator access enabled for {$email}.\n");
