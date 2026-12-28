CREATE TABLE IF NOT EXISTS project_systems (
    system_id          INT AUTO_INCREMENT PRIMARY KEY,
    project_id         INT NOT NULL,
    system_key         VARCHAR(50) NOT NULL,
    system_label       VARCHAR(100) NOT NULL,
    system_is_active   TINYINT(1) NOT NULL DEFAULT 1,
    system_created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    system_updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_project_systems_project
        FOREIGN KEY (project_id) REFERENCES projects(project_id) ON DELETE CASCADE,

    UNIQUE KEY uniq_project_system_key (project_id, system_key),
    INDEX idx_project_systems_project (project_id, system_is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;