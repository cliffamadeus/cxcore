CREATE TABLE IF NOT EXISTS issues (
    issue_id            INT AUTO_INCREMENT PRIMARY KEY,
    project_id          INT NOT NULL,
    issue_title         VARCHAR(200) NOT NULL,
    issue_description   TEXT NULL,
    issue_status        ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
    issue_priority      ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    raised_by           INT NULL,
    assigned_to         INT NULL,
    issue_created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    issue_updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_issues_project
        FOREIGN KEY (project_id) REFERENCES projects(project_id) ON DELETE CASCADE,
    CONSTRAINT fk_issues_raised_by
        FOREIGN KEY (raised_by) REFERENCES users(user_id) ON DELETE SET NULL,
    CONSTRAINT fk_issues_assigned_to
        FOREIGN KEY (assigned_to) REFERENCES users(user_id) ON DELETE SET NULL,

    INDEX idx_issues_project_status (project_id, issue_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS issue_systems (
    issue_id   INT NOT NULL,
    system_id  INT NOT NULL,

    PRIMARY KEY (issue_id, system_id),
    CONSTRAINT fk_issue_systems_issue
        FOREIGN KEY (issue_id) REFERENCES issues(issue_id) ON DELETE CASCADE,
    CONSTRAINT fk_issue_systems_system
        FOREIGN KEY (system_id) REFERENCES project_systems(system_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;