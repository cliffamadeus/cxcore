<?php

require '../../config/config.php';

requireRole('user');

requireCsrfToken();

$section = $_GET['section'] ?? 'dashboard';
$action  = $_GET['action'] ?? '';

if ($action === 'request_reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $userId = $_SESSION['user_id'] ?? null;

    if ($userId) {

        $stmt = $pdo->prepare("
            SELECT reset_request_id
            FROM password_reset_requests
            WHERE user_id = ?
              AND reset_request_status = 'pending'
            LIMIT 1
        ");
        $stmt->execute([$userId]);

        if ($stmt->fetch()) {

            $_SESSION['alert'] =
                'You already have a pending password reset request. '
                . 'Please wait for an administrator to handle it.';

        } else {

            $stmt = $pdo->prepare("
                INSERT INTO password_reset_requests (user_id, reset_request_status)
                VALUES (?, 'pending')
            ");
            $stmt->execute([$userId]);

            logActivity($pdo, $userId, $_SESSION['user_email'] ?? null, 'request-password-reset', 'success');

            $_SESSION['alert'] =
                'Your password reset request has been submitted. '
                . 'Please wait for an administrator to reset your password.';
        }
    }

    header("Location: index.php?section=reset");
    exit;
}

if ($action === 'raise_issue' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $userId    = (int) ($_SESSION['user_id'] ?? 0);
    $projectId = (int) ($_POST['project_id'] ?? 0);
    $title     = trim($_POST['issue_title'] ?? '');
    $desc      = trim($_POST['issue_description'] ?? '');
    $priority  = $_POST['issue_priority'] ?? 'medium';
    $systemIds = array_map('intval', $_POST['system_ids'] ?? []);
    $systemIds = array_values(array_unique(array_filter($systemIds)));

    if (!in_array($priority, ['low', 'medium', 'high', 'critical'], true)) {
        $priority = 'medium';
    }

    // Verify the contractor is actively assigned to this project
    $stmt = $pdo->prepare("
        SELECT 1 FROM user_profiles
        WHERE user_id = ?
          AND project_id = ?
          AND assignment_status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$userId, $projectId]);

    $isAssigned = (bool) $stmt->fetch();

    if (!$isAssigned) {

        $_SESSION['alert'] = 'You are not assigned to that project.';

    } elseif ($title === '') {

        $_SESSION['alert'] = 'Issue title is required.';

    } else {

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
                    raised_by
                )
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$projectId, $title, $desc ?: null, $priority, $userId]);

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

            logActivity($pdo, $userId, $_SESSION['user_email'] ?? null, 'create-issue', 'success');

            $_SESSION['alert'] = 'Issue raised.';

        } catch (Exception $e) {

            $pdo->rollBack();

            logActivity($pdo, $userId, $_SESSION['user_email'] ?? null, 'create-issue', 'failed');

            $_SESSION['alert'] = 'Could not raise issue.';
        }
    }

    header("Location: index.php");
    exit;
}

$myResetRequests = [];
$myProjects = [];
$systemsByProject = [];
$issuesByProject = [];

if (isset($_SESSION['user_id'])) {

    $stmt = $pdo->prepare("
        SELECT
            reset_request_id,
            reset_request_status,
            reset_request_created_at,
            reset_request_resolved_at
        FROM password_reset_requests
        WHERE user_id = ?
        ORDER BY reset_request_id DESC
        LIMIT 10
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $myResetRequests = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT
            projects.project_id,
            projects.project_name,
            projects.project_description,
            projects.project_status,
            profiles.profile_key,
            profiles.profile_label,
            user_profiles.assigned_at
        FROM user_profiles
        JOIN projects
            ON projects.project_id = user_profiles.project_id
        JOIN profiles
            ON profiles.profile_id = user_profiles.profile_id
        WHERE user_profiles.user_id = ?
          AND user_profiles.assignment_status = 'active'
        ORDER BY projects.project_name ASC, profiles.profile_label ASC
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $myProjects = $stmt->fetchAll();

    $seenProjects = [];

    foreach ($myProjects as $p) {

        $pid = (int) $p['project_id'];
        if ($pid <= 0 || isset($seenProjects[$pid])) {
            continue;
        }
        $seenProjects[$pid] = true;

        $stmt = $pdo->prepare("
            SELECT system_id, system_key, system_label
            FROM project_systems
            WHERE project_id = ? AND system_is_active = 1
            ORDER BY system_label ASC
        ");
        $stmt->execute([$pid]);
        $systemsByProject[$pid] = $stmt->fetchAll();

        $stmt = $pdo->prepare("
            SELECT
                issues.issue_id,
                issues.issue_title,
                issues.issue_status,
                issues.issue_priority,
                issues.issue_created_at,
                GROUP_CONCAT(DISTINCT project_systems.system_label ORDER BY project_systems.system_label SEPARATOR ', ') AS system_labels
            FROM issues
            LEFT JOIN issue_systems
                ON issue_systems.issue_id = issues.issue_id
            LEFT JOIN project_systems
                ON project_systems.system_id = issue_systems.system_id
            WHERE issues.project_id = ?
            GROUP BY issues.issue_id
            ORDER BY issues.issue_created_at DESC
            LIMIT 20
        ");
        $stmt->execute([$pid]);
        $issuesByProject[$pid] = $stmt->fetchAll();
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contractor</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Contractor Dashboard</h1>

    <nav>
        <a href="index.php">Dashboard</a>
        |
        <a href="index.php?section=reset">Password Reset</a>
    </nav>

    <hr>

    <?php if ($section === 'reset'): ?>

        <h2>Password Reset</h2>

        <p>
            If you've forgotten your password or would like it reset,
            submit a request below. An administrator will reset it for you.
        </p>

        <?php
        $hasPending = false;
        foreach ($myResetRequests as $r) {
            if ($r['reset_request_status'] === 'pending') {
                $hasPending = true;
                break;
            }
        }
        ?>

        <?php if ($hasPending): ?>

            <p>
                <strong style="color: orange;">
                    You already have a pending password reset request.
                </strong>
            </p>

        <?php else: ?>

            <form method="POST" action="index.php?section=reset&action=request_reset">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

                <button type="submit">Request Password Reset</button>
                <a href="index.php">Cancel</a>
            </form>

        <?php endif; ?>

        <h3>Your Recent Requests</h3>

        <?php if (empty($myResetRequests)): ?>

            <p>No reset requests yet.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Status</th>
                        <th>Requested At</th>
                        <th>Resolved At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($myResetRequests as $r): ?>
                        <tr>
                            <td><?= htmlspecialchars($r['reset_request_id']) ?></td>
                            <td>
                                <?php if ($r['reset_request_status'] === 'pending'): ?>
                                    <strong style="color: orange;">Pending</strong>
                                <?php else: ?>
                                    <strong style="color: green;">Done</strong>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($r['reset_request_created_at']) ?></td>
                            <td>
                                <?= $r['reset_request_resolved_at']
                                    ? htmlspecialchars($r['reset_request_resolved_at'])
                                    : '—' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

    <?php else: ?>

        <h2>Welcome, <?= htmlspecialchars($_SESSION['user_username'] ?? 'User') ?></h2>

        <p>
            You are signed in as
            <strong><?= htmlspecialchars($_SESSION['user_email'] ?? '') ?></strong>.
        </p>

        <h3>Assigned Projects</h3>

        <?php if (empty($myProjects)): ?>

            <p>You are not currently assigned to any project.</p>

        <?php else: ?>

            <?php
            $rendered = [];
            foreach ($myProjects as $p):

                $pid = (int) $p['project_id'];
                if (isset($rendered[$pid])) {
                    continue;
                }
                $rendered[$pid] = true;

                $sysList = $systemsByProject[$pid] ?? [];
                $projIssues = $issuesByProject[$pid] ?? [];
            ?>

                <h4><?= htmlspecialchars($p['project_name']) ?></h4>

                <p>
                    <?= htmlspecialchars($p['project_description'] ?? '—') ?>
                    &mdash;
                    <strong><?= htmlspecialchars($p['project_status']) ?></strong>
                </p>

                <p>
                    Your Role:
                    <code><?= htmlspecialchars($p['profile_key']) ?></code>
                    &mdash;
                    <?= htmlspecialchars($p['profile_label']) ?>
                    (assigned <?= htmlspecialchars($p['assigned_at']) ?>)
                </p>

                <p>
                    Systems:
                    <?php if (empty($sysList)): ?>
                        <em>None</em>
                    <?php else: ?>
                        <?php foreach ($sysList as $s): ?>
                            <?= htmlspecialchars($s['system_label']) ?>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </p>

                <details>
                    <summary>Raise an Issue</summary>

                    <form method="POST" action="index.php?action=raise_issue">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
                        <input type="hidden" name="project_id" value="<?= $pid ?>">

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
                            <label>Systems</label><br>
                            <?php if (empty($sysList)): ?>
                                <em>No active systems on this project.</em>
                            <?php else: ?>
                                <?php foreach ($sysList as $s): ?>
                                    <label>
                                        <input type="checkbox" name="system_ids[]" value="<?= (int) $s['system_id'] ?>">
                                        <?= htmlspecialchars($s['system_label']) ?>
                                    </label><br>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </p>

                        <button type="submit">Submit Issue</button>
                    </form>
                </details>

                <h5>Recent Issues</h5>

                <?php if (empty($projIssues)): ?>

                    <p>No issues reported for this project yet.</p>

                <?php else: ?>

                    <table border="1" cellpadding="8">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Systems</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th>Created</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($projIssues as $i): ?>
                                <tr>
                                    <td><?= htmlspecialchars($i['issue_title']) ?></td>
                                    <td><?= htmlspecialchars($i['system_labels'] ?? '—') ?></td>
                                    <td><?= htmlspecialchars($i['issue_priority']) ?></td>
                                    <td><?= htmlspecialchars($i['issue_status']) ?></td>
                                    <td><?= htmlspecialchars($i['issue_created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                <?php endif; ?>

                <hr>

            <?php endforeach; ?>

        <?php endif; ?>

        <p>
            Need a new password?
            <a href="index.php?section=reset">Request a password reset</a>.
        </p>

    <?php endif; ?>

</body>

<?php if (isset($_SESSION['alert'])): ?>
    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>
    <?php unset($_SESSION['alert']); ?>
<?php endif; ?>

</html>