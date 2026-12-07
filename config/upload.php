<?php

declare(strict_types=1);

function saveUploadedImage(array $file, string $subDir): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Ошибка загрузки файла.');
    }

    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new RuntimeException('Файл слишком большой (максимум 5 МБ).');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Разрешены только картинки JPG, PNG или WEBP.');
    }

    $targetDir = __DIR__ . '/../public/uploads/' . $subDir;
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    $fileName = bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    $destination = $targetDir . '/' . $fileName;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Не удалось сохранить файл на диск.');
    }

    return 'uploads/' . $subDir . '/' . $fileName;
}