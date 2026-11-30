ALTER TABLE calendar_connection
    ADD COLUMN IF NOT EXISTS encrypted_access_token TEXT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS access_expires_at BIGINT UNSIGNED DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS permission_version TINYINT UNSIGNED NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS operation_limits (
    bucket CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    window_start BIGINT UNSIGNED NOT NULL,
    used INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS creation_operations (
    id CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    started_at BIGINT UNSIGNED NOT NULL,
    result VARCHAR(512) DEFAULT NULL,
    INDEX creation_operation_age (started_at)
) ENGINE=InnoDB;
