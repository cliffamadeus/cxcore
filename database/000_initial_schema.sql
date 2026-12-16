-- ============================================================
-- Schema: Blitz (core)
-- Engine: InnoDB | Charset: utf8mb4
-- ============================================================

CREATE TABLE IF NOT EXISTS users (
    user_id             INT AUTO_INCREMENT PRIMARY KEY,

    user_email          VARCHAR(254) UNIQUE NOT NULL,          -- was 50
    user_username       VARCHAR(20)  UNIQUE NOT NULL,
    user_password       VARCHAR(255) NULL,                     -- NULL for Google-only
    user_google_id      VARCHAR(255) UNIQUE NULL,

    user_role           ENUM('admin','manager','user') NOT NULL DEFAULT 'user',
    user_auth_provider  ENUM('local','google')         NOT NULL DEFAULT 'local',
    user_avatar_url     VARCHAR(255) NULL,

    user_verified       TINYINT(1) NOT NULL DEFAULT 0,
    user_must_change_password TINYINT(1) NOT NULL DEFAULT 0,

    user_created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    user_updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS activity_logs (
    activity_log_id         INT AUTO_INCREMENT PRIMARY KEY,

    user_id                 INT NULL,                          -- was VARCHAR(50)
    user_email              VARCHAR(254),                      -- denormalized snapshot
    activity_log_action     VARCHAR(50) NOT NULL,
    activity_log_status     ENUM('success','failed') DEFAULT 'success',

    activity_log_ip_address VARCHAR(45),
    activity_log_user_agent VARCHAR(255),

    activity_log_created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_activity_logs_user
        FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS user_sessions (
    session_id       INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL,
    session_start    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    session_end      DATETIME DEFAULT NULL,
    session_duration INT      DEFAULT NULL,

    CONSTRAINT fk_user_sessions_user_id
        FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON DELETE CASCADE ON UPDATE CASCADE,

    INDEX idx_sessions_user       (user_id),
    INDEX idx_sessions_open       (user_id, session_end)       -- "active sessions" query
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------

CREATE TABLE IF NOT EXISTS password_reset_requests (
    reset_request_id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id                   INT NOT NULL,
    reset_request_status      ENUM('pending','done') NOT NULL DEFAULT 'pending',
    reset_request_created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reset_request_resolved_at TIMESTAMP NULL,
    reset_request_resolved_by INT NULL,

    reset_pending_marker TINYINT
        GENERATED ALWAYS AS (
            CASE WHEN reset_request_status = 'pending' THEN 1 ELSE NULL END
        ) STORED,

    CONSTRAINT fk_reset_request_user
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_reset_request_admin
        FOREIGN KEY (reset_request_resolved_by) REFERENCES users(user_id) ON DELETE SET NULL,

    UNIQUE KEY uniq_pending_per_user (user_id, reset_pending_marker)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Seed accounts (password: "password")
-- ------------------------------------------------------------
INSERT IGNORE INTO users
    (user_email, user_username, user_password, user_role, user_verified)
VALUES
    ('admin@example.com',   'admin',   '$2y$10$HNfhClczEWBxcFuJwP53iu2Y75Tba7IEtmX8vX.1tp0dZ5EVt9CbO', 'admin',   1),
    ('manager@example.com', 'manager', '$2y$10$HNfhClczEWBxcFuJwP53iu2Y75Tba7IEtmX8vX.1tp0dZ5EVt9CbO', 'manager', 1),
    ('user@example.com',    'user',    '$2y$10$HNfhClczEWBxcFuJwP53iu2Y75Tba7IEtmX8vX.1tp0dZ5EVt9CbO', 'user',    1);