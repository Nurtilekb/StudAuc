<?php

declare(strict_types=1);

/**
 * Единая точка настройки приложения.
 *
 * Креденты и режимы берутся из переменных окружения, чтобы в код и в git
 * не попадали реальные пароли БД / SMTP. Пример запуска:
 *
 *   DB_HOST=127.0.0.1 DB_USER=auction DB_PASS=secret \
 *   APP_ENV=local php -S localhost:8000 -t public
 */

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }
    return $value;
}

/**
 * @return array<string, mixed>
 */
function settings(): array
{
    static $cached = null;

    if ($cached !== null) {
        return $cached;
    }

    $cached = [
        // --- База данных ---
        'db_host' => env('DB_HOST', '127.0.0.1'),
        'db_name' => env('DB_NAME', 'campus_auction'),
        'db_user' => env('DB_USER', 'root'),
        'db_pass' => env('DB_PASS', ''),

        // Комиссия платформы: ЕДИНСТВЕННЫЙ источник значения.
        // Используется только при создании сделки, после чего сумма фиксируется
        // в deals.platform_fee и нигде больше не пересчитывается.
        'platform_commission_rate' => (float) env('PLATFORM_COMMISSION_RATE', '0.05'),

        // --- Публичная информация о проекте ---
        'project_creators' => env('PROJECT_CREATORS', 'Команда StudAUC'),
        'support_phone'    => env('SUPPORT_PHONE', '+996509009900'),
        'support_email'    => env('SUPPORT_EMAIL', 'abdlhtv06@gmail.com'),
        // Публичный адрес приложения, включая путь установки, для превью-ссылок на лоты.
        'app_url'          => env('APP_URL', ''),

        // --- Правила аукциона ---
        'min_start_price'      => 10.0,
        'min_bid_step'         => 10.0,
        'min_duration_hours'   => 1,
        'max_duration_hours'   => 168,
        'anti_snipe_seconds'   => 120,
        'bid_throttle_seconds' => 3,

        // --- Загрузка файлов ---
        'max_upload_bytes'   => 5 * 1024 * 1024,
        'max_lot_photos'     => 5,
        'allowed_image_mime' => [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ],

        // --- Отправка кода подтверждения ---
        // mailer=log: код пишется в лог приложения (для локальной разработки).
        // Код НИКОГДА не выводится в браузер.
        'mailer'               => env('MAILER', 'log'),
        'verify_code_ttl'      => 15 * 60,
        'verify_code_max_try'  => 8,

        // --- Окружение ---
        'app_env' => env('APP_ENV', 'production'),
    ];

    return $cached;
}

function appIsLocalDev(): bool
{
    return in_array((string) settings()['app_env'], ['local', 'dev', 'development'], true);
}
