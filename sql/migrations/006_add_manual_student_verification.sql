ALTER TABLE users
    ADD COLUMN verification_status ENUM('not_submitted', 'pending', 'approved', 'rejected')
        NOT NULL DEFAULT 'not_submitted' AFTER is_verified,
    ADD COLUMN student_card_path VARCHAR(64) NULL AFTER verification_status,
    ADD COLUMN student_verification_note VARCHAR(255) NULL AFTER student_card_path,
    ADD INDEX idx_users_verification_status (verification_status, is_verified, created_at);

UPDATE users
SET verification_status = 'approved'
WHERE is_verified = 1;
