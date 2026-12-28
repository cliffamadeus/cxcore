CREATE TABLE IF NOT EXISTS team_member_systems (
    user_profile_id INT NOT NULL,
    system_id       INT NOT NULL,
    assigned_by     INT NULL,
    assigned_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (user_profile_id, system_id),

    CONSTRAINT fk_tms_user_profile
        FOREIGN KEY (user_profile_id) REFERENCES user_profiles(user_profile_id) ON DELETE CASCADE,
    CONSTRAINT fk_tms_system
        FOREIGN KEY (system_id) REFERENCES project_systems(system_id) ON DELETE CASCADE,
    CONSTRAINT fk_tms_assigned_by
        FOREIGN KEY (assigned_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;