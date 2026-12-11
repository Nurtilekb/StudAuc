CREATE DATABASE IF NOT EXISTS campus_auction
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE campus_auction;

-- Пользователи: авторизация по email + паролю, анкета студента, верификация
CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('client', 'admin') NOT NULL DEFAULT 'client',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    avatar_url VARCHAR(255) NULL,
    university VARCHAR(100) NOT NULL DEFAULT '',
    campus_zone VARCHAR(80) NOT NULL DEFAULT '',
    phone VARCHAR(20) NULL UNIQUE,
    verify_note VARCHAR(160) NULL,
    is_verified TINYINT(1) NOT NULL DEFAULT 0,
    verification_status ENUM('not_submitted', 'pending', 'approved', 'rejected') NOT NULL DEFAULT 'not_submitted',
    student_card_path VARCHAR(64) NULL,
    student_verification_note VARCHAR(255) NULL,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    verify_code CHAR(6) NULL,
    profile_completed TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_users_email (email),
    INDEX idx_users_verification_status (verification_status, is_verified, created_at)
) ENGINE=InnoDB;

-- Лоты. expired = время вышло, ставок не было; finished = есть победитель
CREATE TABLE lots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    seller_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    campus_zone VARCHAR(80) NOT NULL,
    category VARCHAR(50) NOT NULL DEFAULT 'other',
    start_price DECIMAL(10, 2) NOT NULL,
    min_step DECIMAL(10, 2) NOT NULL DEFAULT 50.00,
    current_price DECIMAL(10, 2) NOT NULL,
    winner_id INT UNSIGNED NULL,
    status ENUM('active', 'finished', 'expired', 'cancelled') NOT NULL DEFAULT 'active',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_lots_seller FOREIGN KEY (seller_id) REFERENCES users(id),
    CONSTRAINT fk_lots_winner FOREIGN KEY (winner_id) REFERENCES users(id),
    INDEX idx_lots_status_ends (status, ends_at),
    INDEX idx_lots_seller (seller_id),
    INDEX idx_lots_category (category)
) ENGINE=InnoDB;

CREATE TABLE favorites (
    user_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lot_id),
    CONSTRAINT fk_favorites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_favorites_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    INDEX idx_favorites_lot (lot_id)
) ENGINE=InnoDB;

CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    type ENUM('new_bid', 'outbid', 'auction_won', 'auction_sold') NOT NULL,
    amount DECIMAL(10, 2) NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    INDEX idx_notifications_user_unread (user_id, read_at, created_at)
) ENGINE=InnoDB;

CREATE TABLE advertisements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    image_path VARCHAR(255) NULL,
    target_url VARCHAR(2048) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_advertisements_admin FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_advertisements_active (is_active, created_at)
) ENGINE=InnoDB;

-- Фотографии лота (обложка = первая по sort_order)
CREATE TABLE lot_images (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lot_id INT UNSIGNED NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_lot_images_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    INDEX idx_lot_images_lot (lot_id, sort_order)
) ENGINE=InnoDB;

-- Ставки. created_at с миллисекундами нужен для троттлинга частоты ставок
CREATE TABLE bids (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lot_id INT UNSIGNED NOT NULL,
    bidder_id INT UNSIGNED NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    is_winning TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT fk_bids_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    CONSTRAINT fk_bids_bidder FOREIGN KEY (bidder_id) REFERENCES users(id),
    INDEX idx_bids_lot (lot_id, amount),
    INDEX idx_bids_bidder (bidder_id, lot_id)
) ENGINE=InnoDB;

-- Сделки после завершения торгов. Комиссия считается ОДИН РАЗ при создании
-- сделки из config/settings.php ($S_SETTINGS['platform_commission_rate'])
-- и дальше только хранится здесь — нигде больше не хардкодится.
CREATE TABLE deals (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lot_id INT UNSIGNED NOT NULL UNIQUE,
    seller_id INT UNSIGNED NOT NULL,
    buyer_id INT UNSIGNED NOT NULL,
    final_price DECIMAL(10, 2) NOT NULL,
    platform_fee DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    seller_payout DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    status ENUM('pending_meetup', 'completed') NOT NULL DEFAULT 'pending_meetup',
    seller_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    buyer_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_deals_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    CONSTRAINT fk_deals_seller FOREIGN KEY (seller_id) REFERENCES users(id),
    CONSTRAINT fk_deals_buyer FOREIGN KEY (buyer_id) REFERENCES users(id),
    INDEX idx_deals_seller (seller_id),
    INDEX idx_deals_buyer (buyer_id)
) ENGINE=InnoDB;

-- Тестовые студенты для прототипа. Пароль у всех: password123
-- (хеш пересоздай через: php -r "echo password_hash('password123', PASSWORD_DEFAULT);")
INSERT INTO users (
    full_name, email, password_hash, university, campus_zone, phone,
    is_verified, verification_status, email_verified, profile_completed
) VALUES
('Азамат', 'azamat@example.kg', '$2y$10$3iRUFyAXE3cvwI3Mt8hMtOr3YJtTG30ECmSdwFup5uZl9NiHsX8/i', 'КГТУ', 'Политех', '+996700111222', 1, 'approved', 1, 1),
('Айдана', 'aidana@example.kg', '$2y$10$3iRUFyAXE3cvwI3Mt8hMtOr3YJtTG30ECmSdwFup5uZl9NiHsX8/i', 'КНУ', 'Центр', '+996555333444', 1, 'approved', 1, 1),
('Бекзат', 'bekzat@example.kg', '$2y$10$3iRUFyAXE3cvwI3Mt8hMtOr3YJtTG30ECmSdwFup5uZl9NiHsX8/i', 'КРСУ', 'Джал', '+996777555666', 0, 'not_submitted', 1, 1);

-- Тестовый лот на 24 часа от текущего момента
INSERT INTO lots (
    seller_id, title, description, campus_zone,
    start_price, min_step, current_price, status, starts_at, ends_at
) VALUES (
    1,
    'Механическая клавиатура (б/у)',
    'Работает отлично, отдам на перемене у главного корпуса.',
    'Политех',
    300.00,
    50.00,
    300.00,
    'active',
    NOW(),
    DATE_ADD(NOW(), INTERVAL 24 HOUR)
);
