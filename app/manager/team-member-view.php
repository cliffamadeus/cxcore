<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$userId = (int) ($_GET['user_id'] ?? 0);
$action = $_GET['action'] ?? '';

$member = null;

if ($userId > 0) {

    $stmt = $pdo->prepare("
        SELECT
            users.user_id,
            users.user_username,
            users.user_email,
            users.user_role,
            users.user_auth_provider,
            users.user_verified,
            users.user_created_at,
            organizations.org_name
        FROM users
        LEFT JOIN organizations
            ON organizations.org_id = users.org_id
        WHERE users.user_id = ?
          AND users.user_role = 'user'
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $member = $stmt->fetch();
}

$activeProfiles = $pdo->query("
    SELECT profile_id, profile_key, profile_label
    FROM profiles
    WHERE profile_is_active = 1
    ORDER BY profile_label ASC
")->fetchAll();

$projects = $pdo->query("
    SELECT project_id, project_name
    FROM projects
    ORDER BY project_name ASC
")->fetchAll();

if ($action === 'revoke' && $member) {

    $assignmentId = (int) ($_GET['assignment_id'] ?? 0);

    $stmt = $pdo->prepare("
        UPDATE user_profiles
        SET assignment_status = 'revoked',
            revoked_at = NOW()
        WHERE user_profile_id = ?
          AND user_id = ?
          AND assignment_status = 'active'
    ");
    $stmt->execute([$assignmentId, $userId]);

    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'revoke-profile', 'success');

    $_SESSION['alert'] = 'Project assignment revoked.';
    header("Location: team-member-view.php?user_id=" . $userId);
    exit;
}

if ($action === 'edit_profile' && $member && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $profileIds = array_map('intval', $_POST['profile_ids'] ?? []);
    $profileIds = array_values(array_unique(array_filter($profileIds)));

    $validProfileIds = [];

    if (!empty($profileIds)) {

        $placeholders = implode(',', array_fill(0, count($profileIds), '?'));

        $stmt = $pdo->prepare("
            SELECT profile_id
            FROM profiles
            WHERE profile_is_active = 1
              AND profile_id IN ($placeholders)
        ");
        $stmt->execute($profileIds);

        $validProfileIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    try {

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT user_profile_id, profile_id
            FROM user_profiles
            WHERE user_id = ?
              AND project_id IS NULL
              AND assignment_status = 'active'
        ");
        $stmt->execute([$userId]);
        $currentRows = $stmt->fetchAll();

        $currentProfileIds = array_map(
            fn($r) => (int) $r['profile_id'],
            $currentRows
        );

        $toRevoke = array_diff($currentProfileIds, $validProfileIds);
        $toAdd    = array_diff($validProfileIds, $currentProfileIds);

        if (!empty($toRevoke)) {

            $placeholders = implode(',', array_fill(0, count($toRevoke), '?'));

            $stmt = $pdo->prepare("
                UPDATE user_profiles
                SET assignment_status = 'revoked',
                    revoked_at = NOW()
                WHERE user_id = ?
                  AND project_id IS NULL
                  AND assignment_status = 'active'
                  AND profile_id IN ($placeholders)
            ");
            $stmt->execute(array_merge([$userId], array_values($toRevoke)));
        }

        if (!empty($toAdd)) {

            $stmt = $pdo->prepare("
                INSERT INTO user_profiles (user_id, profile_id, assigned_by, assignment_status)
                VALUES (?, ?, ?, 'active')
            ");

            foreach ($toAdd as $profileId) {
                $stmt->execute([$userId, $profileId, $_SESSION['user_id']]);
            }
        }

        $pdo->commit();

        logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'edit-member-profile', 'success');

        $_SESSION['alert'] = 'Member profiles updated.';

    } catch (Exception $e) {

        $pdo->rollBack();

        logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'edit-member-profile', 'failed');

        $_SESSION['alert'] = 'Could not update member profiles.';
    }

    header("Location: team-member-view.php?user_id=" . $userId);
    exit;
}

if ($action === 'edit_systems' && $member && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $assignmentId = (int) ($_POST['user_profile_id'] ?? 0);
    $systemIds    = array_map('intval', $_POST['system_ids'] ?? []);
    $systemIds    = array_values(array_unique(array_filter($systemIds)));

    // Ensure the assignment belongs to this user and is active, and has a project
    $stmt = $pdo->prepare("
        SELECT project_id
        FROM user_profiles
        WHERE user_profile_id = ?
          AND user_id = ?
          AND assignment_status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$assignmentId, $userId]);
    $assignmentProjectId = $stmt->fetchColumn();

    if ($assignmentProjectId === false) {

        $_SESSION['alert'] = 'Assignment not found.';

    } elseif ($assignmentProjectId === null) {

        $_SESSION['alert'] = 'Systems can only be assigned to project-scoped profiles.';

    } else {

        $validSystemIds = [];

        if (!empty($systemIds)) {

            $placeholders = implode(',', array_fill(0, count($systemIds), '?'));

            $stmt = $pdo->prepare("
                SELECT system_id
                FROM project_systems
                WHERE project_id = ?
                  AND system_is_active = 1
                  AND system_id IN ($placeholders)
            ");
            $stmt->execute(array_merge([$assignmentProjectId], $systemIds));

            $validSystemIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        try {

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT system_id
                FROM team_member_systems
                WHERE user_profile_id = ?
            ");
            $stmt->execute([$assignmentId]);
            $currentSystemIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $toRemove = array_diff($currentSystemIds, $validSystemIds);
            $toAdd    = array_diff($validSystemIds, $currentSystemIds);

            if (!empty($toRemove)) {

                $placeholders = implode(',', array_fill(0, count($toRemove), '?'));

                $stmt = $pdo->prepare("
                    DELETE FROM team_member_systems
                    WHERE user_profile_id = ?
                      AND system_id IN ($placeholders)
                ");
                $stmt->execute(array_merge([$assignmentId], array_values($toRemove)));
            }

            if (!empty($toAdd)) {

                $stmt = $pdo->prepare("
                    INSERT IGNORE INTO team_member_systems (user_profile_id, system_id, assigned_by)
                    VALUES (?, ?, ?)
                ");

                foreach ($toAdd as $systemId) {
                    $stmt->execute([$assignmentId, $systemId, $_SESSION['user_id']]);
                }
            }

            $pdo->commit();

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'edit-member-systems', 'success');

            $_SESSION['alert'] = 'Member systems updated.';

        } catch (Exception $e) {

            $pdo->rollBack();

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'edit-member-systems', 'failed');

            $_SESSION['alert'] = 'Could not update member systems.';
        }
    }

    header("Location: team-member-view.php?user_id=" . $userId);
    exit;
}

$assignments = [];
$revokedAssignments = [];
$currentGlobalProfileIds = [];

if ($member) {

    $stmt = $pdo->prepare("
        SELECT
            user_profiles.user_profile_id,
            user_profiles.profile_id,
            user_profiles.assigned_at,
            user_profiles.revoked_at,
            profiles.profile_key,
            profiles.profile_label,
            projects.project_id,
            projects.project_name,
            projects.project_status,
            assigner.user_username AS assigned_by_username
        FROM user_profiles
        JOIN profiles
            ON profiles.profile_id = user_profiles.profile_id
        LEFT JOIN projects
            ON projects.project_id = user_profiles.project_id
        LEFT JOIN users AS assigner
            ON assigner.user_id = user_profiles.assigned_by
        WHERE user_profiles.user_id = ?
          AND user_profiles.assignment_status = 'active'
        ORDER BY projects.project_name ASC, profiles.profile_label ASC
    ");
    $stmt->execute([$userId]);
    $assignments = $stmt->fetchAll();

    foreach ($assignments as $a) {
        if ($a['project_id'] === null) {
            $currentGlobalProfileIds[] = (int) $a['profile_id'];
        }
    }

    $stmt = $pdo->prepare("
        SELECT
            user_profiles.user_profile_id,
            user_profiles.assigned_at,
            user_profiles.revoked_at,
            profiles.profile_key,
            profiles.profile_label,
            projects.project_name,
            assigner.user_username AS assigned_by_username
        FROM user_profiles
        JOIN profiles
            ON profiles.profile_id = user_profiles.profile_id
        LEFT JOIN projects
            ON projects.project_id = user_profiles.project_id
        LEFT JOIN users AS assigner
            ON assigner.user_id = user_profiles.assigned_by
        WHERE user_profiles.user_id = ?
          AND user_profiles.assignment_status = 'revoked'
        ORDER BY user_profiles.revoked_at DESC
        LIMIT 20
    ");
    $stmt->execute([$userId]);
    $revokedAssignments = $stmt->fetchAll();
}

$systemsByAssignment = [];
$systemsByProject = [];

if ($member) {

    foreach ($assignments as $a) {

        if ($a['project_id'] !== null) {

            $pid = (int) $a['project_id'];

            if (!isset($systemsByProject[$pid])) {

                $stmt = $pdo->prepare("
                    SELECT system_id, system_key, system_label
                    FROM project_systems
                    WHERE project_id = ?
                      AND system_is_active = 1
                    ORDER BY system_label ASC
                ");
                $stmt->execute([$pid]);

                $systemsByProject[$pid] = $stmt->fetchAll();
            }
        }
    }

    $stmt = $pdo->prepare("
        SELECT
            team_member_systems.user_profile_id,
            team_member_systems.system_id
        FROM team_member_systems
        JOIN user_profiles
            ON user_profiles.user_profile_id = team_member_systems.user_profile_id
        WHERE user_profiles.user_id = ?
          AND user_profiles.assignment_status = 'active'
    ");
    $stmt->execute([$userId]);

    foreach ($stmt->fetchAll() as $row) {
        $systemsByAssignment[(int) $row['user_profile_id']][] = (int) $row['system_id'];
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team Member</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Team Member</h1>

    <nav>
        <a href="team.php">My Team</a> |
        <a href="projects.php">Projects</a> |
        <a href="../admin/user-profiles.php">Profiles</a>
    </nav>

    <hr>

    <?php if (!$member): ?>

        <p>Member not found.</p>
        <p><a href="team.php">Back to My Team</a></p>

    <?php else: ?>

        <h2><?= htmlspecialchars($member['user_username']) ?></h2>

        <table border="1" cellpadding="8">
            <tbody>
                <tr>
                    <th align="left">Email</th>
                    <td><?= htmlspecialchars($member['user_email']) ?></td>
                </tr>
                <tr>
                    <th align="left">System Role</th>
                    <td><?= htmlspecialchars($member['user_role']) ?></td>
                </tr>
                <tr>
                    <th align="left">Organization</th>
                    <td><?= htmlspecialchars($member['org_name'] ?? '—') ?></td>
                </tr>
                <tr>
                    <th align="left">Auth Provider</th>
                    <td><?= htmlspecialchars($member['user_auth_provider']) ?></td>
                </tr>
                <tr>
                    <th align="left">Verified</th>
                    <td><?= $member['user_verified'] ? 'Yes' : 'No' ?></td>
                </tr>
                <tr>
                    <th align="left">Created</th>
                    <td><?= htmlspecialchars($member['user_created_at']) ?></td>
                </tr>
            </tbody>
        </table>

        <p>
            <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=edit_profile">
                Edit Profile
            </a>
            |
            <a href="../admin/user-profiles.php?action=assign&user_id=<?= (int) $member['user_id'] ?>">
                Assign Project Profile
            </a>
        </p>

        <?php if ($action === 'edit_profile'): ?>

            <hr>

            <h3>Edit Profiles</h3>

            <p>
                Select the active profile(s) for this team member.
                Unchecking a profile revokes it; checking adds it.
            </p>

            <?php if (empty($activeProfiles)): ?>

                <p>No active profiles available.</p>

            <?php else: ?>

                <form method="POST" action="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=edit_profile">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

                    <?php foreach ($activeProfiles as $p): ?>
                        <?php $checked = in_array((int) $p['profile_id'], $currentGlobalProfileIds, true); ?>
                        <p>
                            <label>
                                <input type="checkbox"
                                       name="profile_ids[]"
                                       value="<?= (int) $p['profile_id'] ?>"
                                       <?= $checked ? 'checked' : '' ?>>
                                <?= htmlspecialchars($p['profile_label']) ?>
                                (<code><?= htmlspecialchars($p['profile_key']) ?></code>)
                            </label>
                        </p>
                    <?php endforeach; ?>

                    <button type="submit">Save Profiles</button>
                    <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>">Cancel</a>
                </form>

            <?php endif; ?>

        <?php endif; ?>

        <hr>

        <h3>Active Project Assignments</h3>

        <?php if (empty($assignments)): ?>

            <p>No active assignments.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Project</th>
                        <th>Project Status</th>
                        <th>Profile</th>
                        <th>Assigned</th>
                        <th>Assigned By</th>
                        <th>Systems</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assignments as $a): ?>
                        <?php
                        $assignmentId = (int) $a['user_profile_id'];
                        $assignedSystemIds = $systemsByAssignment[$assignmentId] ?? [];
                        $projectSystems = $a['project_id'] !== null
                            ? ($systemsByProject[(int) $a['project_id']] ?? [])
                            : [];
                        ?>
                        <tr>
                            <td>
                                <?php if ($a['project_id']): ?>
                                    <?= htmlspecialchars($a['project_name']) ?>
                                <?php else: ?>
                                    <em>Global (no project)</em>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($a['project_status'] ?? '—') ?></td>
                            <td>
                                <code><?= htmlspecialchars($a['profile_key']) ?></code>
                                &mdash;
                                <?= htmlspecialchars($a['profile_label']) ?>
                            </td>
                            <td><?= htmlspecialchars($a['assigned_at']) ?></td>
                            <td><?= htmlspecialchars($a['assigned_by_username'] ?? '—') ?></td>
                            <td>
                                <?php if ($a['project_id'] === null): ?>

                                    <em>—</em>

                                <?php elseif (empty($projectSystems)): ?>

                                    <em>No systems on project</em>

                                <?php elseif ($action === 'edit_systems' && (int) ($_GET['assignment_id'] ?? 0) === $assignmentId): ?>

                                    <form method="POST" action="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=edit_systems">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                                        <input type="hidden" name="user_profile_id" value="<?= $assignmentId ?>">

                                        <?php foreach ($projectSystems as $sys): ?>
                                            <label>
                                                <input type="checkbox"
                                                       name="system_ids[]"
                                                       value="<?= (int) $sys['system_id'] ?>"
                                                       <?= in_array((int) $sys['system_id'], $assignedSystemIds, true) ? 'checked' : '' ?>>
                                                <?= htmlspecialchars($sys['system_label']) ?>
                                            </label><br>
                                        <?php endforeach; ?>

                                        <button type="submit">Save Systems</button>
                                        <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>">Cancel</a>
                                    </form>

                                <?php else: ?>

                                    <?php if (empty($assignedSystemIds)): ?>
                                        <em>None</em>
                                    <?php else: ?>
                                        <?php
                                        $labels = [];
                                        foreach ($projectSystems as $sys) {
                                            if (in_array((int) $sys['system_id'], $assignedSystemIds, true)) {
                                                $labels[] = htmlspecialchars($sys['system_label']);
                                            }
                                        }
                                        echo implode(', ', $labels);
                                        ?>
                                    <?php endif; ?>
                                    <br>
                                    <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=edit_systems&assignment_id=<?= $assignmentId ?>">
                                        Edit Systems
                                    </a>

                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=revoke&assignment_id=<?= $assignmentId ?>"
                                   onclick="return confirm('Revoke this assignment?');">
                                    Revoke
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

        <hr>

        <h3>Recently Revoked</h3>

        <?php if (empty($revokedAssignments)): ?>

            <p>No revoked assignments.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Project</th>
                        <th>Profile</th>
                        <th>Assigned</th>
                        <th>Revoked</th>
                        <th>Assigned By</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($revokedAssignments as $r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['project_name'] ?? '—') ?></td>
                            <td>
                                <code><?= htmlspecialchars($r['profile_key']) ?></code>
                                &mdash;
                                <?= htmlspecialchars($r['profile_label']) ?>
                            </td>
                            <td><?= htmlspecialchars($r['assigned_at']) ?></td>
                            <td><?= htmlspecialchars($r['revoked_at'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($r['assigned_by_username'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

    <?php endif; ?>

</body>

<?php if (isset($_SESSION['alert'])): ?>
    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>
    <?php unset($_SESSION['alert']); ?>
<?php endif; ?>

</html>