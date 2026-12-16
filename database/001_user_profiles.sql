-- ============================================================
-- Schema: Generic User Profiles
-- Engine: InnoDB
-- Charset: utf8mb4
--
-- Domain-agnostic profile layer. Profiles are DATA, not schema:
-- cloning the template for a new domain means replacing the seed
-- rows below, not altering any table.
--
-- Drop-in replacement for the previous Beacon-specific version.
-- ============================================================


-- ============================================================
-- TABLE: profiles
-- Lookup table of assignable roles.
--
-- profile_key   : stable identifier used in code (never rename)
-- profile_label : human-readable name shown in the UI
-- profile_is_active : controls whether NEW assignments may use
--                     this profile; existing assignments keep
--                     working even if the profile is deactivated
-- ============================================================

CREATE TABLE IF NOT EXISTS profiles (
    profile_id          INT AUTO_INCREMENT PRIMARY KEY,
    profile_key         VARCHAR(50)  UNIQUE NOT NULL,
    profile_label       VARCHAR(100) NOT NULL,
    profile_description VARCHAR(255) NULL,
    profile_is_active   TINYINT(1) NOT NULL DEFAULT 1,
    profile_created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    profile_updated_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ============================================================
-- TABLE: user_profiles
-- Joins users to profiles. Managers assign profiles to plain
-- users from the manager panel.
--
-- assigned_by is NULLABLE so a system-seeded assignment
-- survives deletion of the assigning account. FK uses
-- ON DELETE SET NULL.
--
-- assignment_status + revoked_at implement a SOFT REVOKE:
-- rows are never deleted, preserving audit history.
--
-- active_marker is a generated column (1 when active, NULL
-- otherwise) used in the unique key so only ONE active row
-- can exist per (user, profile) pair while historical revoked
-- rows remain untouched.
--
-- Foreign keys:
--   user_id     -> users    (CASCADE  : delete user removes rows)
--   profile_id  -> profiles (RESTRICT : cannot delete an in-use profile)
--   assigned_by -> users    (SET NULL : keep row if manager is deleted)
-- ============================================================

CREATE TABLE IF NOT EXISTS user_profiles (
    user_profile_id   INT AUTO_INCREMENT PRIMARY KEY,
    user_id           INT NOT NULL,
    profile_id        INT NOT NULL,
    assigned_by       INT NULL,
    assigned_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    revoked_at        TIMESTAMP NULL,
    assignment_status ENUM('active','revoked') NOT NULL DEFAULT 'active',

    active_marker TINYINT
        GENERATED ALWAYS AS (
            CASE WHEN assignment_status = 'active' THEN 1 ELSE NULL END
        ) STORED,

    CONSTRAINT fk_user_profiles_user
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_user_profiles_profile
        FOREIGN KEY (profile_id) REFERENCES profiles(profile_id) ON DELETE RESTRICT,
    CONSTRAINT fk_user_profiles_assigned_by
        FOREIGN KEY (assigned_by) REFERENCES users(user_id) ON DELETE SET NULL,

    UNIQUE KEY uniq_active_user_profile (user_id, profile_id, active_marker),
    INDEX idx_user_profiles_user (user_id, assignment_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ============================================================
-- SEED DATA: default profiles
-- A small, generic starter set covering the three most common
-- shapes in any domain:
--   - an owner/approver          (admin-ish)
--   - a worker/operator          (staff-ish)
--   - an end user / consumer     (member-ish)
--
-- Replace these rows when cloning for a new domain:
--   clinic : doctor / nurse / receptionist
--   school : teacher / student / parent
--   library: librarian / clerk / borrower
--   office : manager / staff / client
-- ============================================================

-- ============================================================
-- SEED DATA: commissioning (Cx) profiles
-- Replace the generic owner/staff/member rows with these.
-- ============================================================

INSERT IGNORE INTO profiles
    (profile_key, profile_label, profile_description)
VALUES
    ('cx_manager',  'Cx Manager',
     'Owns the commissioning program; assigns roles and approves deliverables.'),
    ('cx_engineer', 'Cx Engineer',
     'Creates and executes test procedures, logs issues, and manages checklists.'),
    ('contractor',  'Contractor',
     'Submits equipment data, completes assigned checklists, and responds to issues.'),
    ('owner_rep',   'Owner''s Rep',
     'Reviews and approves commissioning reports and signs off on turnover.'),
    ('viewer',      'Viewer',
     'Read-only access to dashboards, reports, and issue status.');