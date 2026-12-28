<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$projectId = (int) ($_GET['project_id'] ?? 0);
$action    = $_GET['action'] ?? '';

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

$activeSystems = array_values(array_filter($systems, function ($s) {
    return (int) $s['system_is_active'] === 1;
}));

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

if ($action === 'create_issue' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $title       = trim($_POST['issue_title'] ?? '');
    $description = trim($_POST['issue_description'] ?? '');
    $priority    = $_POST['issue_priority'] ?? 'medium';
    $assignedTo  = (int) ($_POST['assigned_to'] ?? 0);
    $systemIds   = array_map('intval', $_POST['system_ids'] ?? []);
    $systemIds   = array_values(array_unique(array_filter($systemIds)));

    if (!in_array($priority, ['low', 'medium', 'high', 'critical'], true)) {
        $priority = 'medium';
    }

    if ($title === '') {

        $_SESSION['alert'] = 'Issue title is required.';

    } else {

        $validSystemIds = [];

        if (!empty($systemIds)) {

            $placeholders = implode(',', array_fill(0, count($systemIds), '?'));

            $stmt = $pdo->prepare("
                SELECT system_id
                FROM project_systems
                WHERE project_id = ?
                  AND system_id IN ($placeholders)
            ");
            $stmt->execute(array_merge([$projectId], $systemIds));
            $validSystemIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        $validAssignee = null;

        if ($assignedTo > 0) {

            foreach ($members as $m) {
                if ((int) $m['user_id'] === $assignedTo) {
                    $validAssignee = $assignedTo;
                    break;
                }
            }

            if ($validAssignee === null) {
                $_SESSION['alert'] = 'Assigned user is not an active member of this project.';
                header("Location: project-view.php?project_id=" . $projectId);
                exit;
            }
        }

        try {

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO issues (
                    project_id,
                    issue_title,
                    issue_description,
                    issue_priority,
                    raised_by,
                    assigned_to
                )
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $projectId,
                $title,
                $description ?: null,
                $priority,
                $_SESSION['user_id'],
                $validAssignee
            ]);

            $newIssueId = (int) $pdo->lastInsertId();

            if (!empty($validSystemIds)) {

                $stmt = $pdo->prepare("
                    INSERT IGNORE INTO issue_systems (issue_id, system_id)
                    VALUES (?, ?)
                ");

                foreach ($validSystemIds as $sid) {
                    $stmt->execute([$newIssueId, $sid]);
                }
            }

            $pdo->commit();

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-issue', 'success');

            $_SESSION['alert'] = 'Issue raised.';

        } catch (Exception $e) {

            $pdo->rollBack();

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-issue', 'failed');

            $_SESSION['alert'] = 'Could not raise issue.';
        }
    }

    header("Location: project-view.php?project_id=" . $projectId);
    exit;
}

$stmt = $pdo->prepare("
    SELECT
        issues.issue_id,
        issues.issue_title,
        issues.issue_description,
        issues.issue_status,
        issues.issue_priority,
        issues.issue_created_at,
        creator.user_username AS raised_by_username,
        assignee.user_username AS assigned_to_username,
        GROUP_CONCAT(
            DISTINCT project_systems.system_label
            ORDER BY project_systems.system_label
            SEPARATOR ', '
        ) AS system_labels
    FROM issues
    LEFT JOIN users AS creator
        ON creator.user_id = issues.raised_by
    LEFT JOIN users AS assignee
        ON assignee.user_id = issues.assigned_to
    LEFT JOIN issue_systems
        ON issue_systems.issue_id = issues.issue_id
    LEFT JOIN project_systems
        ON project_systems.system_id = issue_systems.system_id
    WHERE issues.project_id = ?
    GROUP BY issues.issue_id
    ORDER BY issues.issue_created_at DESC
    LIMIT 25
");
$stmt->execute([$projectId]);
$issues = $stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project: <?= htmlspecialchars($project['project_name']) ?></title>
</head>
<body>

    <header>
        <form method="POST" action="../../auth/signout.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
            <button type="submit">Sign Out</button>
        </form>

        <p>
            <a href="index.php">&larr; Manager Panel</a> |
            <a href="projects.php">&larr; All Projects</a>
        </p>

        <h1>
            <?= htmlspecialchars($project['project_name']) ?>
            <small>(<?= htmlspecialchars($project['project_status']) ?>)</small>
        </h1>

        <nav aria-label="Project sections">
            <a href="#details">Details</a> |
            <a href="#systems">Systems (<?= count($systems) ?>)</a> |
            <a href="#members">Members (<?= count($members) ?>)</a> |
            <a href="#issues">Issues (<?= count($issues) ?>)</a>
        </nav>
    </header>

    <hr>

    <main>

        <section id="details">
            <h2>Project Details</h2>

            <table border="1" cellpadding="8" width="100%">
                <tbody>
                    <tr>
                        <th align="left" width="180">Description</th>
                        <td><?= htmlspecialchars($project['project_description'] ?? '—') ?></td>
                    </tr>
                    <tr>
                        <th align="left">Created</th>
                        <td><?= htmlspecialchars($project['project_created_at']) ?></td>
                    </tr>
                    <tr>
                        <th align="left">Last Updated</th>
                        <td><?= htmlspecialchars($project['project_updated_at']) ?></td>
                    </tr>
                </tbody>
            </table>
        </section>

        <hr>

        <section id="systems">
            <h2>Systems</h2>

            <p>
                <a href="systems.php?project_id=<?= (int) $project['project_id'] ?>">
                    Manage Project Systems &rarr;
                </a>
            </p>

            <?php if (empty($systems)): ?>

                <p>No systems defined for this project yet.</p>

            <?php else: ?>

                <table border="1" cellpadding="8" width="100%">
                    <thead>
                        <tr>
                            <th align="left">Label</th>
                            <th align="left">Key</th>
                            <th align="left">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($systems as $s): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($s['system_label']) ?></strong></td>
                                <td><code><?= htmlspecialchars($s['system_key']) ?></code></td>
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
        </section>

        <hr>

        <section id="members">
            <h2>Members</h2>

            <?php if (empty($members)): ?>

                <p>No active members assigned to this project.</p>

            <?php else: ?>

                <table border="1" cellpadding="8" width="100%">
                    <thead>
                        <tr>
                            <th align="left">Member</th>
                            <th align="left">Profile</th>
                            <th align="left">Assigned Systems</th>
                            <th align="left">Assigned</th>
                            <th align="left">Assigned By</th>
                            <th align="left">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($members as $m): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($m['user_username']) ?></strong><br>
                                    <small><?= htmlspecialchars($m['user_email']) ?></small>
                                </td>
                                <td>
                                    <?= htmlspecialchars($m['profile_label']) ?><br>
                                    <small><code><?= htmlspecialchars($m['profile_key']) ?></code></small>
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
        </section>

        <hr>

        <section id="issues">
            <h2>Project Issues</h2>

            <p>
                <a href="project-issues.php?project_id=<?= (int) $project['project_id'] ?>">
                    Open Full Issues Page (Filter / Update Status) &rarr;
                </a>
            </p>

            <details>
                <summary><strong>+ Raise a New Issue</strong></summary>

                <br>

                <form method="POST" action="project-view.php?project_id=<?= (int) $project['project_id'] ?>&action=create_issue">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

                    <fieldset>
                        <legend>Issue Details</legend>

                        <p>
                            <label for="issue_title"><strong>Title *</strong></label><br>
                            <input type="text" id="issue_title" name="issue_title" size="60" required>
                        </p>

                        <p>
                            <label for="issue_description"><strong>Description</strong></label><br>
                            <textarea id="issue_description" name="issue_description" rows="4" cols="60"></textarea>
                        </p>

                        <p>
                            <label for="issue_priority"><strong>Priority</strong></label><br>
                            <select id="issue_priority" name="issue_priority">
                                <option value="low">Low</option>
                                <option value="medium" selected>Medium</option>
                                <option value="high">High</option>
                                <option value="critical">Critical</option>
                            </select>
                        </p>

                        <p>
                            <label for="assigned_to"><strong>Assign To</strong></label><br>
                            <select id="assigned_to" name="assigned_to">
                                <option value="0">-- Unassigned --</option>
                                <?php foreach ($members as $m): ?>
                                    <option value="<?= (int) $m['user_id'] ?>">
                                        <?= htmlspecialchars($m['user_username']) ?>
                                        (<?= htmlspecialchars($m['profile_label']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </p>

                        <p>
                            <strong>Affected Systems</strong><br>
                            <?php if (empty($activeSystems)): ?>
                                <em>No active systems on this project.</em>
                            <?php else: ?>
                                <?php foreach ($activeSystems as $s): ?>
                                    <label>
                                        <input type="checkbox" name="system_ids[]" value="<?= (int) $s['system_id'] ?>">
                                        <?= htmlspecialchars($s['system_label']) ?>
                                    </label><br>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </p>

                        <p>
                            <button type="submit">Raise Issue</button>
                        </p>
                    </fieldset>
                </form>
            </details>

            <h3>Recent Issues</h3>

            <?php if (empty($issues)): ?>

                <p>No issues raised for this project yet.</p>

            <?php else: ?>

                <table border="1" cellpadding="8" width="100%">
                    <thead>
                        <tr>
                            <th align="left">Issue</th>
                            <th align="left">Systems</th>
                            <th align="left">Priority</th>
                            <th align="left">Status</th>
                            <th align="left">Raised By</th>
                            <th align="left">Assigned To</th>
                            <th align="left">Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($issues as $i): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($i['issue_title']) ?></strong><br>
                                    <small><?= htmlspecialchars($i['issue_description'] ?? '—') ?></small>
                                </td>
                                <td><?= htmlspecialchars($i['system_labels'] ?? '—') ?></td>
                                <td><?= htmlspecialchars(ucfirst($i['issue_priority'])) ?></td>
                                <td><strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $i['issue_status']))) ?></strong></td>
                                <td><?= htmlspecialchars($i['raised_by_username'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($i['assigned_to_username'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($i['issue_created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

            <?php endif; ?>
        </section>

    </main>

</body>

<?php if (isset($_SESSION['alert'])): ?>
    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>
    <?php unset($_SESSION['alert']); ?>
<?php endif; ?>

</html>