CREATE TABLE IF NOT EXISTS organizations (
    org_id          INT AUTO_INCREMENT PRIMARY KEY,
    org_name        VARCHAR(150) NOT NULL,
    org_type        ENUM('cx_firm','owner','contractor') NOT NULL DEFAULT 'cx_firm',
    org_created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    org_updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users
    ADD COLUMN org_id INT NULL AFTER user_role,
    ADD CONSTRAINT fk_users_org
        FOREIGN KEY (org_id) REFERENCES organizations(org_id) ON DELETE SET NULL,
    ADD INDEX idx_users_org (org_id);

INSERT IGNORE INTO organizations (org_id, org_name, org_type)
VALUES (1, 'Default Commissioning Firm', 'cx_firm');