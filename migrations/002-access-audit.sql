CREATE TABLE IF NOT EXISTS access_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    recorded_at DATETIME NOT NULL,
    actor_email VARCHAR(254) NOT NULL,
    target_email VARCHAR(254) NOT NULL,
    action ENUM('authorized', 'revoked') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
