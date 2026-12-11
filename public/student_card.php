<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

requireAdmin();

$studentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$studentId || $studentId < 1) {
    http_response_code(404);
    exit('Документ не найден.');
}

$stmt = getDb()->prepare("
    SELECT student_card_path
    FROM users
    WHERE id = :id AND role = 'client'
");
$stmt->execute(['id' => $studentId]);
$fileName = $stmt->fetchColumn();
$filePath = is_string($fileName) ? studentCardFilePath($fileName) : null;

if ($filePath === null || !is_file($filePath)) {
    http_response_code(404);
    exit('Документ не найден.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit('Документ не найден.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($filePath));
header('Content-Disposition: inline; filename="student-card.' . pathinfo($filePath, PATHINFO_EXTENSION) . '"');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($filePath);
exit;
