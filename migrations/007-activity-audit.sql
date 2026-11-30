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
