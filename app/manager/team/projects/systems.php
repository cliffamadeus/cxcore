<?php
require '../../../../config/config.php';

requireRole('manager');

requireCsrfToken();

$projectId = (int) ($_GET['project_id'] ?? 0);
$action    = $_GET['action'] ?? '';

$stmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE project_id = ?");
$stmt->execute([$projectId]);
$project = $stmt->fetch();

if (!$project) {
    $_SESSION['alert'] = 'Project not found.';
    header("Location: projects.php");
    exit;
}

if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $key   = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim($_POST['system_key'] ?? '')));
    $label = trim($_POST['system_label'] ?? '');

    if ($key === '' || $label === '') {

        $_SESSION['alert'] = 'System key and label are required.';

    } else {

        $stmt = $pdo->prepare("
            SELECT system_id FROM project_systems
            WHERE project_id = ? AND system_key = ?
        ");
        $stmt->execute([$projectId, $key]);

        if ($stmt->fetch()) {

            $_SESSION['alert'] = 'That system key already exists for this project.';

        } else {

            $stmt = $pdo->prepare("
                INSERT INTO project_systems (project_id, system_key, system_label)
                VALUES (?, ?, ?)
            ");
            $stmt->execute([$projectId, $key, $label]);

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-project-system', 'success');

            $_SESSION['alert'] = 'System added.';
        }
    }

    header("Location: systems.php?project_id=" . $projectId);
    exit;
}

if ($action === 'toggle') {

    $systemId = (int) ($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("
        UPDATE project_systems
        SET system_is_active = NOT system_is_active
        WHERE system_id = ? AND project_id = ?
    ");
    $stmt->execute([$systemId, $projectId]);

    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'toggle-project-system', 'success');

    $_SESSION['alert'] = 'System status updated.';
    header("Location: systems.php?project_id=" . $projectId);
    exit;
}

$systems = getProjectSystems($pdo, $projectId, false);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project Systems</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Project Systems: <?= htmlspecialchars($project['project_name']) ?></h1>

    <nav>
        <a href="index.php">Manager Panel</a> |
        <a href="projects.php">Projects</a> |
        <a href="systems.php?project_id=<?= (int) $projectId ?>">Systems</a>
    </nav>

    <hr>

    <p>
        <a href="systems.php?project_id=<?= (int) $projectId ?>&action=create">Add System</a>
    </p>

    <?php if ($action === 'create'): ?>

        <h2>Add System</h2>

        <form method="POST" action="systems.php?project_id=<?= (int) $projectId ?>&action=create">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

            <p>
                <label>Key</label><br>
                <input type="text" name="system_key" placeholder="e.g. plumbing" pattern="[A-Za-z0-9_]+" required>
            </p>

            <p>
                <label>Label</label><br>
                <input type="text" name="system_label" placeholder="e.g. Plumbing" required>
            </p>

            <button type="submit">Save</button>
            <a href="systems.php?project_id=<?= (int) $projectId ?>">Cancel</a>
        </form>

    <?php else: ?>

        <?php if (empty($systems)): ?>

            <p>No systems defined for this project yet.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Key</th>
                        <th>Label</th>
                        <th>Status</th>
                        <th>Action</th>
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
                            <td>
                                <a href="systems.php?project_id=<?= (int) $projectId ?>&action=toggle&id=<?= (int) $s['system_id'] ?>"
                                   onclick="return confirm('Toggle this system?');">
                                    <?= $s['system_is_active'] ? 'Deactivate' : 'Activate' ?>
                                </a>
                            </td>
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