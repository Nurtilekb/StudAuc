<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/settings.php';

$siteSettings = settings();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLanguage(), ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(t('О проекте — StudAUC'), ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets.css">
</head>
<body>
    <p><a href="index.php"><?= htmlspecialchars(t('← К торгам'), ENT_QUOTES, 'UTF-8') ?></a></p>
    <section class="card">
        <h1><?= htmlspecialchars(t('О проекте StudAUC'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(t('StudAUC — студенческий аукцион для размещения лотов и ставок внутри кампусного сообщества. Здесь можно найти нужные вещи, предложить свою цену и договориться о встрече в удобной локации.'), ENT_QUOTES, 'UTF-8') ?></p>
        <p><?= htmlspecialchars(t('Проект создан командой'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $siteSettings['project_creators'], ENT_QUOTES, 'UTF-8') ?>.</p>
        <h2><?= htmlspecialchars(t('Связаться с нами'), ENT_QUOTES, 'UTF-8') ?></h2>
        <p><?= htmlspecialchars(t('Если нужна помощь или вы заметили проблему, напишите нам на'), ENT_QUOTES, 'UTF-8') ?>
            <a href="mailto:<?= htmlspecialchars((string) $siteSettings['support_email'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $siteSettings['support_email'], ENT_QUOTES, 'UTF-8') ?></a>
            <?= htmlspecialchars(t('или позвоните по номеру'), ENT_QUOTES, 'UTF-8') ?>
            <a href="tel:<?= htmlspecialchars((string) preg_replace('/[^0-9+]/', '', (string) $siteSettings['support_phone']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $siteSettings['support_phone'], ENT_QUOTES, 'UTF-8') ?></a>.
        </p>
    </section>
    <?php require __DIR__ . '/../src/views/footer.php'; ?>
</body>
</html>
