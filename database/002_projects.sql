CREATE TABLE IF NOT EXISTS projects (
    project_id          INT AUTO_INCREMENT PRIMARY KEY,
    org_id              INT NULL,
    project_name        VARCHAR(150) NOT NULL,
    project_description VARCHAR(255) NULL,
    project_status      ENUM('active','archived') NOT NULL DEFAULT 'active',
    project_created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    project_updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_project_name (project_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE user_profiles
    ADD COLUMN project_id INT NULL AFTER profile_id,
    ADD CONSTRAINT fk_user_profiles_project
        FOREIGN KEY (project_id) REFERENCES projects(project_id)
        ON DELETE CASCADE;

ALTER TABLE user_profiles
    DROP INDEX uniq_active_user_profile,
    ADD UNIQUE KEY uniq_active_user_profile
        (user_id, profile_id, project_id, active_marker);