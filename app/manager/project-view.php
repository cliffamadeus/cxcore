<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$projectId = (int) ($_GET['project_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT
        project_id,
        project_name,
        project_description,
        project_status,
        project_created_at,
        project_updated_at
    FROM projects
    WHERE project_id = ?
    LIMIT 1
");
$stmt->execute([$projectId]);
$project = $stmt->fetch();

if (!$project) {
    $_SESSION['alert'] = 'Project not found.';
    header("Location: projects.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT
        system_id,
        system_key,
        system_label,
        system_is_active,
        system_created_at
    FROM project_systems
    WHERE project_id = ?
    ORDER BY system_label ASC
");
$stmt->execute([$projectId]);
$systems = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT
        user_profiles.user_profile_id,
        user_profiles.assigned_at,
        users.user_id,
        users.user_username,
        users.user_email,
        profiles.profile_key,
        profiles.profile_label,
        assigner.user_username AS assigned_by_username,
        GROUP_CONCAT(
            DISTINCT project_systems.system_label
            ORDER BY project_systems.system_label
            SEPARATOR ', '
        ) AS system_labels
    FROM user_profiles
    JOIN users
        ON users.user_id = user_profiles.user_id
    JOIN profiles
        ON profiles.profile_id = user_profiles.profile_id
    LEFT JOIN users AS assigner
        ON assigner.user_id = user_profiles.assigned_by
    LEFT JOIN team_member_systems
        ON team_member_systems.user_profile_id = user_profiles.user_profile_id
    LEFT JOIN project_systems
        ON project_systems.system_id = team_member_systems.system_id
        AND project_systems.project_id = user_profiles.project_id
    WHERE user_profiles.project_id = ?
      AND user_profiles.assignment_status = 'active'
    GROUP BY user_profiles.user_profile_id
    ORDER BY users.user_username ASC, profiles.profile_label ASC
");
$stmt->execute([$projectId]);
$members = $stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project: <?= htmlspecialchars($project['project_name']) ?></title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1><?= htmlspecialchars($project['project_name']) ?></h1>

    <nav>
        <a href="index.php">Manager Panel</a> |
        <a href="projects.php">Projects</a> |
        <a href="systems.php?project_id=<?= (int) $project['project_id'] ?>">Manage Systems</a>
    </nav>

    <hr>

    <h2>Project Details</h2>

    <table border="1" cellpadding="8">
        <tbody>
            <tr>
                <th align="left">Description</th>
                <td><?= htmlspecialchars($project['project_description'] ?? '—') ?></td>
            </tr>
            <tr>
                <th align="left">Status</th>
                <td><?= htmlspecialchars($project['project_status']) ?></td>
            </tr>
            <tr>
                <th align="left">Created</th>
                <td><?= htmlspecialchars($project['project_created_at']) ?></td>
            </tr>
            <tr>
                <th align="left">Updated</th>
                <td><?= htmlspecialchars($project['project_updated_at']) ?></td>
            </tr>
        </tbody>
    </table>

    <hr>

    <h2>Systems</h2>

    <?php if (empty($systems)): ?>

        <p>No systems defined for this project yet.</p>

    <?php else: ?>

        <table border="1" cellpadding="8">
            <thead>
                <tr>
                    <th>Key</th>
                    <th>Label</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($systems as $s): ?>
                    <tr>
                        <td><code><?= htmlspecialchars($s['system_key']) ?></code></td>
                        <td><?= htmlspecialchars($s['system_label']) ?></td>
                        <td>
                            <?php if ($s['system_is_active']): ?>
                                <strong style="color: green;">Active</strong>
                            <?php else: ?>
                                <strong style="color: red;">Inactive</strong>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

    <?php endif; ?>

    <hr>

    <h2>Members</h2>

    <?php if (empty($members)): ?>

        <p>No active members assigned to this project.</p>

    <?php else: ?>

        <table border="1" cellpadding="8">
            <thead>
                <tr>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Profile</th>
                    <th>Systems</th>
                    <th>Assigned</th>
                    <th>Assigned By</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($members as $m): ?>
                    <tr>
                        <td><?= htmlspecialchars($m['user_username']) ?></td>
                        <td><?= htmlspecialchars($m['user_email']) ?></td>
                        <td>
                            <code><?= htmlspecialchars($m['profile_key']) ?></code>
                            &mdash;
                            <?= htmlspecialchars($m['profile_label']) ?>
                        </td>
                        <td><?= htmlspecialchars($m['system_labels'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($m['assigned_at']) ?></td>
                        <td><?= htmlspecialchars($m['assigned_by_username'] ?? '—') ?></td>
                        <td>
                            <a href="team-member-view.php?user_id=<?= (int) $m['user_id'] ?>">View Member</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

    <?php endif; ?>

</body>

<?php if (isset($_SESSION['alert'])): ?>
    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>
    <?php unset($_SESSION['alert']); ?>
<?php endif; ?>

</html>