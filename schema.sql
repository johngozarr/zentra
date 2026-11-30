CREATE TABLE users (
    email VARCHAR(254) PRIMARY KEY,
    role ENUM('admin', 'member') NOT NULL DEFAULT 'member',
    google_sub VARCHAR(255) UNIQUE,
    user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT (UUID()) UNIQUE,
    access_key CHAR(64) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE calendar_connection (
    id TINYINT PRIMARY KEY,
    encrypted_token TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS access_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recorded_at DATETIME NOT NULL,
    actor_email VARCHAR(254) NOT NULL,
    target_email VARCHAR(254) NOT NULL,
    action ENUM('authorized', 'revoked') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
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
ALTER TABLE users ADD COLUMN IF NOT EXISTS zoho_allowed TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS zoho_identities (
    subject VARBINARY(255) PRIMARY KEY,
    email VARCHAR(254) NOT NULL UNIQUE,
    CONSTRAINT zoho_identity_user FOREIGN KEY (email) REFERENCES users (email) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS meet_links (
    id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    meeting_url VARCHAR(512) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX meet_links_owner_created (user_id, created_at, id),
    CONSTRAINT meet_links_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS activity_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) DEFAULT NULL,
    actor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    actor_email VARCHAR(254) NOT NULL,
    action VARCHAR(40) CHARACTER SET ascii NOT NULL,
    resource_id VARCHAR(512) NOT NULL,
    resource_title VARCHAR(512) NOT NULL,
    outcome ENUM('pending','confirmed','failed','uncertain') NOT NULL DEFAULT 'pending',
    request_id CHAR(16) CHARACTER SET ascii NOT NULL,
    details_json LONGTEXT NOT NULL,
    INDEX activity_recorded (recorded_at, id),
    INDEX activity_resource (resource_id(191), action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
