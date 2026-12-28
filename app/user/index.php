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

            logActivity(
                $pdo,
                $userId,
                $_SESSION['user_email'] ?? null,
                'request-password-reset',
                'success'
            );

            $_SESSION['alert'] =
                'Your password reset request has been submitted. '
                . 'Please wait for an administrator to reset your password.';
        }
    }

    header("Location: index.php?section=reset");
    exit;
}

$myResetRequests = [];

$myProjects = [];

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
}

$systemsByProject = [];

foreach ($myProjects as $p) {
    if (!empty($p['project_id'])) {
        $systemsByProject[(int) $p['project_id']] = getProjectIssueCountsBySystem($pdo, (int) $p['project_id']);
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

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Project</th>
                        <th>Description</th>
                        <th>Status</th>
                        <th>Role</th>
                        <th>Systems / Issues</th>
                        <th>Assigned At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($myProjects as $p): ?>
                        <tr>
                            <td><?= htmlspecialchars($p['project_name']) ?></td>
                            <td><?= htmlspecialchars($p['project_description'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($p['project_status']) ?></td>
                            <td>
                                <code><?= htmlspecialchars($p['profile_key']) ?></code>
                                &mdash;
                                <?= htmlspecialchars($p['profile_label']) ?>
                            </td>
                            <td>
                                <?php
                                $pid = (int) $p['project_id'];
                                $sysList = $systemsByProject[$pid] ?? [];
                                ?>
                                <?php if (empty($sysList)): ?>
                                    —
                                <?php else: ?>
                                    <?php foreach ($sysList as $sys): ?>
                                        <div>
                                            <?= htmlspecialchars($sys['system_label']) ?>
                                            (<?= (int) $sys['issue_count'] ?>)
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($p['assigned_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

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