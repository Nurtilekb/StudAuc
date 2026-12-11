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

function studentCardStorageDirectory(): string
{
    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $storageRoot = is_string($documentRoot) && $documentRoot !== ''
        ? dirname($documentRoot)
        : dirname(__DIR__, 3);

    return $storageRoot . DIRECTORY_SEPARATOR . 'campus-auction-private'
        . DIRECTORY_SEPARATOR . 'student-cards';
}

function saveStudentCard(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Загрузи фото студенческого билета.');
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
        throw new RuntimeException('Разрешены только фотографии JPG, PNG или WEBP.');
    }

    $targetDir = studentCardStorageDirectory();
    if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Не удалось создать приватное хранилище студенческих билетов.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $targetDir . DIRECTORY_SEPARATOR . $fileName)) {
        throw new RuntimeException('Не удалось сохранить фото студенческого билета.');
    }

    return $fileName;
}

function studentCardFilePath(string $fileName): ?string
{
    if (!preg_match('~^[a-f0-9]{32}\.(jpg|png|webp)$~', $fileName)) {
        return null;
    }

    return studentCardStorageDirectory() . DIRECTORY_SEPARATOR . $fileName;
}

function deleteStudentCard(string $fileName): void
{
    $filePath = studentCardFilePath($fileName);
    if ($filePath === null) {
        throw new RuntimeException('Не удалось проверить имя файла студенческого билета.');
    }

    if (is_file($filePath) && !unlink($filePath)) {
        throw new RuntimeException('Не удалось удалить приватную копию студенческого билета.');
    }
}