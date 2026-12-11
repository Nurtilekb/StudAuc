ALTER TABLE users
    ADD COLUMN role ENUM('client', 'admin') NOT NULL DEFAULT 'client'
    AFTER password_hash;
