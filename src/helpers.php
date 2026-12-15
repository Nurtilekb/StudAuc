<?php

declare(strict_types=1);

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function categoryLabels(): array
{
    return [
        'electronics' => t('Электроника'),
        'books' => t('Книги'),
        'furniture' => t('Мебель'),
        'clothing' => t('Одежда'),
        'sports' => t('Спорт'),
        'other' => t('Другое'),
    ];
}

function categoryName(string $category): string
{
    $labels = categoryLabels();
    return $labels[$category] ?? $labels['other'];
}

function formatMoney(float $amount): string
{
    return number_format($amount, 0, '.', ' ');
}

function normalizePhone(string $phone): string
{
    return (string) preg_replace('/[\s\-\(\)]+/', '', $phone);
}

function isValidPhone(string $phone): bool
{
    return (bool) preg_match('/^(\+996\d{9}|0\d{9})$/', normalizePhone($phone));
}

function normalizeUploadedFiles(string $field): array
{
    if (empty($_FILES[$field]['name'])) {
        return [];
    }

    $names = is_array($_FILES[$field]['name']) ? $_FILES[$field]['name'] : [$_FILES[$field]['name']];
    $types = is_array($_FILES[$field]['type'] ?? null) ? $_FILES[$field]['type'] : [$_FILES[$field]['type'] ?? ''];
    $tmpNames = is_array($_FILES[$field]['tmp_name'] ?? null) ? $_FILES[$field]['tmp_name'] : [$_FILES[$field]['tmp_name'] ?? ''];
    $errors = is_array($_FILES[$field]['error'] ?? null) ? $_FILES[$field]['error'] : [$_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE];
    $sizes = is_array($_FILES[$field]['size'] ?? null) ? $_FILES[$field]['size'] : [$_FILES[$field]['size'] ?? 0];

    $files = [];
    foreach ($names as $index => $name) {
        $error = (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = [
            'name' => $name,
            'type' => $types[$index] ?? '',
            'tmp_name' => $tmpNames[$index] ?? '',
            'error' => $error,
            'size' => (int) ($sizes[$index] ?? 0),
        ];
    }

    return $files;
}

function redirect(string $destination, int $status = 302): void
{
    http_response_code($status);
    header('Location: ' . $destination);
    exit;
}

function jsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
