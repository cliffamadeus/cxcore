<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$projectId = (int) ($_GET['project_id'] ?? 0);
$action    = $_GET['action'] ?? '';

$filterSystem = (int) ($_GET['system_id'] ?? 0);
$filterStatus = $_GET['status'] ?? '';

$stmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE project_id = ?");
$stmt->execute([$projectId]);
$project = $stmt->fetch();

if (!$project) {
    $_SESSION['alert'] = 'Project not found.';
    header("Location: projects.php");
    exit;
}

$systems = $pdo->query("
    SELECT system_id, system_key, system_label
    FROM project_systems
    WHERE project_id = " . (int) $projectId . "
      AND system_is_active = 1
    ORDER BY system_label ASC
")->fetchAll();

$projectMembers = $pdo->prepare("
    SELECT
        users.user_id,
        users.user_username,
        users.user_email,
        profiles.profile_label
    FROM user_profiles
    JOIN users
        ON users.user_id = user_profiles.user_id
    JOIN profiles
        ON profiles.profile_id = user_profiles.profile_id
    WHERE user_profiles.project_id = ?
      AND user_profiles.assignment_status = 'active'
    GROUP BY users.user_id
    ORDER BY users.user_username ASC
");
$projectMembers->execute([$projectId]);
$projectMembers = $projectMembers->fetchAll();

if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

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

        // Validate systems belong to this project
        $validSystemIds = [];
        if (!empty($systemIds)) {
            $placeholders = implode(',', array_fill(0, count($systemIds), '?'));
            $stmt = $pdo->prepare("
                SELECT system_id FROM project_systems
                WHERE project_id = ? AND system_id IN ($placeholders)
            ");
            $stmt->execute(array_merge([$projectId], $systemIds));
            $validSystemIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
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
                $assignedTo > 0 ? $assignedTo : null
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

    header("Location: project-issues.php?project_id=" . $projectId);
    exit;
}

if ($action === 'update_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $issueId = (int) ($_POST['issue_id'] ?? 0);
    $status  = $_POST['issue_status'] ?? '';

    if (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
        $_SESSION['alert'] = 'Invalid status.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE issues
            SET issue_status = ?
            WHERE issue_id = ? AND project_id = ?
        ");
        $stmt->execute([$status, $issueId, $projectId]);

        logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'update-issue-status', 'success');

        $_SESSION['alert'] = 'Issue status updated.';
    }

    header("Location: project-issues.php?project_id=" . $projectId);
    exit;
}

$sql = "
    SELECT
        issues.issue_id,
        issues.issue_title,
        issues.issue_description,
        issues.issue_status,
        issues.issue_priority,
        issues.issue_created_at,
        creator.user_username AS raised_by_username,
        assignee.user_username AS assigned_to_username,
        GROUP_CONCAT(DISTINCT project_systems.system_label ORDER BY project_systems.system_label SEPARATOR ', ') AS system_labels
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
";

$params = [$projectId];

if ($filterSystem > 0) {
    $sql .= " AND EXISTS (
        SELECT 1 FROM issue_systems is2
        WHERE is2.issue_id = issues.issue_id AND is2.system_id = ?
    )";
    $params[] = $filterSystem;
}

if ($filterStatus !== '' && in_array($filterStatus, ['open', 'in_progress', 'resolved', 'closed'], true)) {
    $sql .= " AND issues.issue_status = ?";
    $params[] = $filterStatus;
}

$sql .= " GROUP BY issues.issue_id ORDER BY issues.issue_created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$issues = $stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project Issues</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Project Issues: <?= htmlspecialchars($project['project_name']) ?></h1>

    <nav>
        <a href="index.php">Manager Panel</a> |
        <a href="projects.php">Projects</a> |
        <a href="project-view.php?project_id=<?= (int) $projectId ?>">Project View</a> |
        <a href="systems.php?project_id=<?= (int) $projectId ?>">Systems</a>
    </nav>

    <hr>

    <h2>Raise Issue</h2>

    <form method="POST" action="project-issues.php?project_id=<?= (int) $projectId ?>&action=create">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

        <p>
            <label>Title</label><br>
            <input type="text" name="issue_title" required>
        </p>

        <p>
            <label>Description</label><br>
            <textarea name="issue_description" rows="3"></textarea>
        </p>

        <p>
            <label>Priority</label><br>
            <select name="issue_priority">
                <option value="low">Low</option>
                <option value="medium" selected>Medium</option>
                <option value="high">High</option>
                <option value="critical">Critical</option>
            </select>
        </p>

        <p>
            <label>Assign To</label><br>
            <select name="assigned_to">
                <option value="0">-- Unassigned --</option>
                <?php foreach ($projectMembers as $m): ?>
                    <option value="<?= (int) $m['user_id'] ?>">
                        <?= htmlspecialchars($m['user_username']) ?>
                        (<?= htmlspecialchars($m['profile_label']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </p>

        <p>
            <label>Systems</label><br>
            <?php if (empty($systems)): ?>
                <em>No active systems on this project.</em>
            <?php else: ?>
                <?php foreach ($systems as $s): ?>
                    <label>
                        <input type="checkbox" name="system_ids[]" value="<?= (int) $s['system_id'] ?>">
                        <?= htmlspecialchars($s['system_label']) ?>
                    </label><br>
                <?php endforeach; ?>
            <?php endif; ?>
        </p>

        <button type="submit">Raise Issue</button>
    </form>

    <hr>

    <h2>Filter</h2>

    <form method="GET" action="project-issues.php">
        <input type="hidden" name="project_id" value="<?= (int) $projectId ?>">

        <label>System</label>
        <select name="system_id">
            <option value="0">All Systems</option>
            <?php foreach ($systems as $s): ?>
                <option value="<?= (int) $s['system_id'] ?>" <?= $filterSystem === (int) $s['system_id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($s['system_label']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label>Status</label>
        <select name="status">
            <option value="">All</option>
            <option value="open" <?= $filterStatus === 'open' ? 'selected' : '' ?>>Open</option>
            <option value="in_progress" <?= $filterStatus === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
            <option value="resolved" <?= $filterStatus === 'resolved' ? 'selected' : '' ?>>Resolved</option>
            <option value="closed" <?= $filterStatus === 'closed' ? 'selected' : '' ?>>Closed</option>
        </select>

        <button type="submit">Filter</button>
    </form>

    <hr>

    <h2>Issues</h2>

    <?php if (empty($issues)): ?>

        <p>No issues found.</p>

    <?php else: ?>

        <table border="1" cellpadding="8">
            <thead>
                <tr>
                    <th>Title</th>
                    <th>Description</th>
                    <th>Systems</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>Raised By</th>
                    <th>Assigned To</th>
                    <th>Created</th>
                    <th>Update Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($issues as $i): ?>
                    <tr>
                        <td><?= htmlspecialchars($i['issue_title']) ?></td>
                        <td><?= htmlspecialchars($i['issue_description'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($i['system_labels'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($i['issue_priority']) ?></td>
                        <td><?= htmlspecialchars($i['issue_status']) ?></td>
                        <td><?= htmlspecialchars($i['raised_by_username'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($i['assigned_to_username'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($i['issue_created_at']) ?></td>
                        <td>
                            <form method="POST" action="project-issues.php?project_id=<?= (int) $projectId ?>&action=update_status">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                                <input type="hidden" name="issue_id" value="<?= (int) $i['issue_id'] ?>">
                                <select name="issue_status">
                                    <?php foreach (['open','in_progress','resolved','closed'] as $st): ?>
                                        <option value="<?= $st ?>" <?= $i['issue_status'] === $st ? 'selected' : '' ?>>
                                            <?= ucfirst(str_replace('_', ' ', $st)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit">Save</button>
                            </form>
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