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
