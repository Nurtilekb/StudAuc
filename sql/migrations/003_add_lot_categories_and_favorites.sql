ALTER TABLE lots
    ADD COLUMN category VARCHAR(50) NOT NULL DEFAULT 'other'
    AFTER campus_zone,
    ADD INDEX idx_lots_category (category);

CREATE TABLE favorites (
    user_id INT UNSIGNED NOT NULL,
    lot_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lot_id),
    CONSTRAINT fk_favorites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_favorites_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE CASCADE,
    INDEX idx_favorites_lot (lot_id)
) ENGINE=InnoDB;
