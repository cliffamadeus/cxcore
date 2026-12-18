<?php

require '../../../config/config.php';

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

        // Fetch current global (project_id IS NULL) active assignments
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
        <a href="index.php">My Team</a> |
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
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assignments as $a): ?>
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
                                <a href="team-member-view.php?user_id=<?= (int) $member['user_id'] ?>&action=revoke&assignment_id=<?= (int) $a['user_profile_id'] ?>"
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