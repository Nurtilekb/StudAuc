<?php

declare(strict_types=1);

$footerSettings = settings();
$supportPhone = (string) $footerSettings['support_phone'];
$supportPhoneLink = preg_replace('/[^0-9+]/', '', $supportPhone);
?>
<footer class="site-footer">
    <nav class="language-switch" aria-label="<?= htmlspecialchars(t('Язык страницы'), ENT_QUOTES, 'UTF-8') ?>">
        <?php foreach (['ky' => 'KY', 'ru' => 'RU', 'tr' => 'TR'] as $language => $label): ?>
            <a href="<?= htmlspecialchars(languageUrl($language), ENT_QUOTES, 'UTF-8') ?>"
               <?= currentLanguage() === $language ? 'aria-current="true"' : '' ?>>
                <?= $label ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="site-footer-inner">
        <div>
            <h2>StudAUC</h2>
            <p><?= htmlspecialchars(t('Студенческий аукцион для продажи и поиска вещей в кампусе.'), ENT_QUOTES, 'UTF-8') ?></p>
            <a href="about.php"><?= htmlspecialchars(t('О проекте'), ENT_QUOTES, 'UTF-8') ?></a>
        </div>
        <div>
            <h2><?= htmlspecialchars(t('Создатели'), ENT_QUOTES, 'UTF-8') ?></h2>
            <p><?= htmlspecialchars((string) $footerSettings['project_creators'], ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div>
            <h2><?= htmlspecialchars(t('Поддержка'), ENT_QUOTES, 'UTF-8') ?></h2>
            <a href="tel:<?= htmlspecialchars((string) $supportPhoneLink, ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars($supportPhone, ENT_QUOTES, 'UTF-8') ?>
            </a>
            <a href="mailto:<?= htmlspecialchars((string) $footerSettings['support_email'], ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars((string) $footerSettings['support_email'], ENT_QUOTES, 'UTF-8') ?>
            </a>
        </div>
    </div>
    <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> StudAUC</span>
        <a href="index.php"><?= htmlspecialchars(t('К торгам'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
</footer>
