CREATE DATABASE IF NOT EXISTS campus_auction
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE campus_auction;

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    university VARCHAR(100) NOT NULL,
    campus_zone VARCHAR(80) NOT NULL,
    phone VARCHAR(20) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE lots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    seller_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    campus_zone VARCHAR(80) NOT NULL,
    start_price DECIMAL(10, 2) NOT NULL,
    min_step DECIMAL(10, 2) NOT NULL DEFAULT 50.00,
    current_price DECIMAL(10, 2) NOT NULL,
    winner_id INT UNSIGNED NULL,
    status ENUM('active', 'finished', 'cancelled') NOT NULL DEFAULT 'active',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    commission_rate DECIMAL(4, 2) NOT NULL DEFAULT 5.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_lots_seller FOREIGN KEY (seller_id) REFERENCES users(id),
    CONSTRAINT fk_lots_winner FOREIGN KEY (winner_id) REFERENCES users(id),
    INDEX idx_lots_status_ends (status, ends_at)
) ENGINE=InnoDB;

CREATE TABLE bids (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    lot_id INT UNSIGNED NOT NULL,
    bidder_id INT UNSIGNED NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    is_winning TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    CONSTRAINT fk_bids_lot FOREIGN KEY (lot_id) REFERENCES lots(id),
    CONSTRAINT fk_bids_bidder FOREIGN KEY (bidder_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- Тестовые студенты для прототипа
INSERT INTO users (full_name, university, campus_zone, phone) VALUES
('Азамат', 'КГТУ', 'Политех', '+996700111222'),
('Айдана', 'КНУ', 'Центр', '+996555333444'),
('Бекзат', 'КРСУ', 'Джал', '+996777555666');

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