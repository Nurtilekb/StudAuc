<?php

declare(strict_types=1);
ob_start();

require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/upload.php';

$authUser = requireCompletedProfile();
$pdo = getDb();
$error = null;

$selectedHours = (int) ($_POST['duration_hours'] ?? 24);
$selectedStep = (int) ($_POST['min_step'] ?? 50);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sellerId = (int) $authUser['id'];
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $campusZone = trim($_POST['campus_zone'] ?? ($authUser['campus_zone'] ?: 'Политех'));
    $startPrice = (float) ($_POST['start_price'] ?? 50);
    $minStep = (float) ($_POST['min_step'] ?? 50);
    $durationHours = (int) ($_POST['duration_hours'] ?? 24);

    // Собираем массив загруженных файлов
    $uploadedPhotos = [];
    if (!empty($_FILES['photos']['name'][0])) {
        $count = count($_FILES['photos']['name']);
        for ($i = 0; $i < $count; $i++) {
            if ($_FILES['photos']['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $uploadedPhotos[] = [
                'name'     => $_FILES['photos']['name'][$i],
                'type'     => $_FILES['photos']['type'][$i],
                'tmp_name' => $_FILES['photos']['tmp_name'][$i],
                'error'    => $_FILES['photos']['error'][$i],
                'size'     => $_FILES['photos']['size'][$i],
            ];
        }
    }

    if ($title === '' || $startPrice < 10 || $minStep < 10) {
        $error = 'Заполни название и укажи корректные цены (от 10 сом).';
    } elseif ($durationHours < 1 || $durationHours > 168) {
        $error = 'Длительность аукциона должна быть от 1 часа до 168 часов (7 дней).';
    } elseif (count($uploadedPhotos) < 1 || count($uploadedPhotos) > 5) {
        $error = 'Загрузи от 1 до 5 фотографий товара.';
    } else {
        try {
            $now = new DateTimeImmutable();
            $endsAt = $now->modify("+{$durationHours} hours");

            $pdo->beginTransaction();

            $stmt = $pdo->prepare('
                INSERT INTO lots (
                    seller_id, title, description, campus_zone,
                    start_price, min_step, current_price, status, starts_at, ends_at
                ) VALUES (
                    :seller_id, :title, :description, :campus_zone,
                    :start_price, :min_step, :current_price, "active", :starts_at, :ends_at
                )
            ');
            $stmt->execute([
                'seller_id'     => $sellerId,
                'title'         => $title,
                'description'   => $description,
                'campus_zone'   => $campusZone,
                'start_price'   => $startPrice,
                'min_step'      => $minStep,
                'current_price' => $startPrice,
                'starts_at'     => $now->format('Y-m-d H:i:s'),
                'ends_at'       => $endsAt->format('Y-m-d H:i:s'),
            ]);

            $lotId = (int) $pdo->lastInsertId();

            $imgStmt = $pdo->prepare('
                INSERT INTO lot_images (lot_id, file_path, sort_order)
                VALUES (:lot_id, :file_path, :sort_order)
            ');

            foreach ($uploadedPhotos as $index => $fileItem) {
                $path = saveUploadedImage($fileItem, 'lots');
                $imgStmt->execute([
                    'lot_id'     => $lotId,
                    'file_path'  => $path,
                    'sort_order' => $index,
                ]);
            }

            $pdo->commit();
            session_write_close();
            header("Location: lot.php?id={$lotId}");
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Новый лот — Кампусный аукцион</title>
    <link rel="stylesheet" href="assets.css">
    <style>
        .lot-form { display: flex; flex-direction: column; gap: 12px; max-width: 620px; }
        .duration-box { padding: 12px; border-radius: 10px; border: 1px solid rgba(125, 143, 170, 0.18); background: #edf2f8; }
        .presets { display: flex; gap: 8px; flex-wrap: wrap; margin: 8px 0 10px; }
        .preset-btn { padding: 6px 12px; border-radius: 8px; border: 1px solid #aebad0; background: #edf2f8; color: #182238; cursor: pointer; font-size: 13px; }
        .preset-btn.active { background: #2563eb; color: #fff; border-color: #2563eb; }
        .file-box { display: block; padding: 12px; border-radius: 10px; border: 1px dashed #94a3b8; }
        .price-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .price-card { display: flex; flex-direction: column; gap: 6px; padding: 12px; border-radius: 10px; border: 1px solid rgba(125, 143, 170, 0.18); background: #edf2f8; }
        .field-hint { color: #475569; font-size: 12px; line-height: 1.35; }
        .err { background: #fee2e2; color: #991b1b; padding: 10px 14px; border-radius: 8px; margin-bottom: 12px; }
        @media (max-width: 560px) { .price-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
    <p><a href="index.php">← На главную</a></p>
    <h1>Выставить лот на аукцион</h1>

    <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form class="lot-form" method="POST" enctype="multipart/form-data">
        <input type="text" name="title" placeholder="Название вещи (например: Беспроводные наушники)" value="<?= htmlspecialchars($_POST['title'] ?? '') ?>" required>
        <textarea name="description" rows="3" placeholder="Состояние, комплект, где удобно встретиться в вузе" required><?= htmlspecialchars($_POST['description'] ?? '') ?></textarea>
        <input type="text" name="campus_zone" value="<?= htmlspecialchars($_POST['campus_zone'] ?? ($authUser['campus_zone'] ?: 'Политех')) ?>" placeholder="Район / кампус" required>

        <div class="duration-box">
            <strong>Длительность аукциона (в часах):</strong>
            <div class="presets">
                <?php foreach ([1 => '1ч', 3 => '3ч', 6 => '6ч', 12 => '12ч', 24 => '24ч', 48 => '2 дня', 72 => '3 дня'] as $hrs => $label): ?>
                    <button
                        type="button"
                        class="preset-btn <?= $selectedHours === $hrs ? 'active' : '' ?>"
                        onclick="setHours(<?= $hrs ?>, this)"
                    ><?= $label ?></button>
                <?php endforeach; ?>
            </div>
            <input id="durationInput" type="number" name="duration_hours" value="<?= $selectedHours ?>" min="1" max="168" step="1" required>
        </div>

        <label class="file-box">
            <strong>Фотографии товара (выбери от 1 до 5 фото через Ctrl/Cmd):</strong><br><br>
            <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
        </label>

        <div class="price-grid">
            <div class="price-card">
                <label for="startPriceInput"><strong>Стартовая цена (сом)</strong></label>
                <input id="startPriceInput" type="number" name="start_price" value="<?= htmlspecialchars($_POST['start_price'] ?? '100') ?>" min="10" step="10" required>
                <span class="field-hint">Начальная сумма, с которой стартуют ставки (от 10 сом).</span>
            </div>

            <div class="price-card">
                <label for="minStepInput"><strong>Шаг ставки (сом)</strong></label>
                <input id="minStepInput" type="number" name="min_step" value="<?= $selectedStep ?>" min="10" step="10" required>
                <div class="presets" style="margin:4px 0 2px; gap:6px;">
                    <?php foreach ([20, 50, 100, 200] as $stepVal): ?>
                        <button
                            type="button"
                            class="preset-btn <?= $selectedStep === $stepVal ? 'active' : '' ?>"
                            onclick="setStep(<?= $stepVal ?>, this)"
                        >+<?= $stepVal ?> сом</button>
                    <?php endforeach; ?>
                </div>
                <span class="field-hint">На сколько минимум нужно поднять цену следующей ставкой.</span>
            </div>
        </div>

        <button type="submit">Запустить аукцион</button>
    </form>

    <script>
        function setHours(hours, btnEl) {
            const input = document.getElementById('durationInput');
            if (input) {
                input.value = hours;
            }
            document.querySelectorAll('.duration-box .preset-btn').forEach(b => b.classList.remove('active'));
            if (btnEl) {
                btnEl.classList.add('active');
            }
        }

        function setStep(stepVal, btnEl) {
            const input = document.getElementById('minStepInput');
            if (input) {
                input.value = stepVal;
            }
            document.querySelectorAll('.price-card .preset-btn').forEach(b => b.classList.remove('active'));
            if (btnEl) {
                btnEl.classList.add('active');
            }
        }
    </script>
</body>
</html>