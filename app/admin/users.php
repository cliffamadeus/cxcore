
<?php

require '../../config/config.php';

requireRole('admin');

// Determine section and action.
$section = $_GET['section'] ?? 'users';
$action = $_GET['action'] ?? '';

// USERS
if ($section === 'users') {

    $stmt = $pdo->query("
        SELECT *
        FROM users
        ORDER BY user_id DESC
    ");

    $users = $stmt->fetchAll();
}

// PASSWORD RESET REQUESTS
if ($section === 'reset_requests') {

    $stmt = $pdo->query("
        SELECT
            pr.reset_request_id,
            pr.user_id,
            pr.reset_request_status,
            pr.reset_request_created_at,
            pr.reset_request_resolved_at,
            u.user_email,
            u.user_username

        FROM password_reset_requests pr

        INNER JOIN users u
            ON pr.user_id = u.user_id

        ORDER BY
            CASE pr.reset_request_status
                WHEN 'pending' THEN 0
                ELSE 1
            END,
            pr.reset_request_id DESC
    ");

    $resetRequests = $stmt->fetchAll();
}

// CREATE USER
if ($section === 'users' && $action === 'create') {

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        requireCsrfToken();

        $email = trim($_POST['user_email'] ?? '');
        $username = trim($_POST['user_username'] ?? '');
        $password = $_POST['user_password'] ?? '';
        $role = $_POST['user_role'] ?? 'user';

        $allowedRoles = ['admin', 'manager', 'user'];

        if (!in_array($role, $allowedRoles, true)) {
            $role = 'user';
        }

        if ($email !== '' && $username !== '' && $password !== '') {

            $stmt = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE user_email = ? OR user_username = ?
                LIMIT 1
            ");

            $stmt->execute([$email, $username]);

            if ($stmt->fetch()) {

                $_SESSION['alert'] =
                    'Email or username already exists.';

            } else {

                $hashedPassword = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $pdo->prepare("
                    INSERT INTO users (
                        user_email,
                        user_username,
                        user_password,
                        user_role,
                        user_verified
                    )
                    VALUES (?, ?, ?, ?, 0)
                ");

                $stmt->execute([
                    $email,
                    $username,
                    $hashedPassword,
                    $role
                ]);

                logActivity(
                    $pdo,
                    $_SESSION['user_id'],
                    $_SESSION['user_email'] ?? null,
                    'create-user',
                    'success'
                );

                $_SESSION['alert'] =
                    'User created successfully. Account is pending verification.';

                header("Location: users.php?section=users");
                exit;
            }

        } else {

            $_SESSION['alert'] =
                'Please fill in all required fields.';
        }
    }
}

// VERIFY / UNVERIFY USER
if (
    $section === 'users' &&
    in_array($action, ['verify', 'unverify'], true)
) {

    // These actions must use POST.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed.');
    }

    requireCsrfToken();

    $secureId = $_POST['id'] ?? '';
    $userId = verifySecureId($secureId);

    if ($userId === false) {
        http_response_code(404);
        exit('Invalid user reference.');
    }

    $verified = ($action === 'verify') ? 1 : 0;

    $stmt = $pdo->prepare("
        UPDATE users
        SET user_verified = ?
        WHERE user_id = ?
    ");

    $stmt->execute([$verified, $userId]);

    logActivity(
        $pdo,
        $_SESSION['user_id'],
        $_SESSION['user_email'] ?? null,
        $action . '-user',
        'success'
    );

    $_SESSION['alert'] = $action === 'verify'
        ? 'User verified successfully.'
        : 'User unverified successfully.';

    header("Location: users.php?section=users");
    exit;
}

// DISMISS RESET REQUEST
if ($section === 'reset_requests' && $action === 'dismiss') {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed.');
    }

    requireCsrfToken();

    $requestId = (int) ($_POST['id'] ?? 0);

    if ($requestId <= 0) {
        http_response_code(400);
        exit('Invalid reset request.');
    }

    $stmt = $pdo->prepare("
        UPDATE password_reset_requests
        SET
            reset_request_status = 'done',
            reset_request_resolved_at = CURRENT_TIMESTAMP,
            reset_request_resolved_by = ?
        WHERE reset_request_id = ?
            AND reset_request_status = 'pending'
    ");

    $stmt->execute([
        $_SESSION['user_id'],
        $requestId
    ]);

    if ($stmt->rowCount() > 0) {

        logActivity(
            $pdo,
            $_SESSION['user_id'],
            $_SESSION['user_email'] ?? null,
            'dismiss-password-reset',
            'success'
        );

        $_SESSION['alert'] = 'Reset request dismissed.';

    } else {

        $_SESSION['alert'] =
            'Reset request was not found or was already resolved.';
    }

    header("Location: users.php?section=reset_requests");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management</title>
</head>

<body>

<form method="POST" action="../../auth/signout.php">
    <input
        type="hidden"
        name="csrf_token"
        value="<?= htmlspecialchars(generateCsrfToken()) ?>"
    >
    <button type="submit">Sign Out</button>
</form>

<h1>User Management</h1>

<nav>
    <a href="index.php">Dashboard</a> |   
    <a href="user-profiles.php">User Profiles</a>|
</nav>

<hr>

<?php if ($section === 'users'): ?>

    <h2>Users</h2>

    <p>
        <a href="users.php?section=users&action=create">
            Add User   |
        </a>
        <a href="users.php?section=reset_requests">
            Password Reset Requests
        </a>
    </p>

    <?php if ($action === 'create'): ?>

        <h3>Add User</h3>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(generateCsrfToken()) ?>"
            >

            <p>
                <label>Email</label><br>
                <input type="email" name="user_email" required>
            </p>

            <p>
                <label>Username</label><br>
                <input type="text" name="user_username" required>
            </p>

            <p>
                <label>Password</label><br>
                <input type="password" name="user_password" required>
            </p>

            <p>
                <label>Role</label><br>
                <select name="user_role" required>
                    <option value="user">User</option>
                    <option value="manager">Manager</option>
                    <option value="admin">Admin</option>
                </select>
            </p>

            <button type="submit">Save</button>

            <a href="users.php?section=users">Cancel</a>

        </form>

    <?php else: ?>

        <table border="1" cellpadding="8">

            <thead>
                <tr>
                    <th>ID</th>
                    <th>Email</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Verified</th>
                    <th>Created At</th>
                    <th>Actions</th>
                </tr>
            </thead>

            <tbody>

                <?php foreach ($users as $user): ?>

                    <?php
                    $secureId = urlencode(
                        generateSecureId($user['user_id'])
                    );
                    ?>

                    <tr>

                        <td>
                            <?= htmlspecialchars($user['user_id']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($user['user_email']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($user['user_username']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($user['user_role']) ?>
                        </td>

                        <td>
                            <?= $user['user_verified']
                                ? 'Verified'
                                : 'Unverified' ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($user['user_created_at']) ?>
                        </td>

                        <td>

                            <a href="user-view.php?id=<?= $secureId ?>">
                                View
                            </a>

                            |

                            <a href="user-view.php?id=<?= $secureId ?>&action=reset_password">
                                Reset Password
                            </a>

                            |

                            <form
                                method="POST"
                                action="users.php?section=users&action=<?= $user['user_verified'] ? 'unverify' : 'verify' ?>"
                                style="display:inline;"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= htmlspecialchars(generateCsrfToken()) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="id"
                                    value="<?= htmlspecialchars(generateSecureId($user['user_id'])) ?>"
                                >

                                <button
                                    type="submit"
                                    onclick="return confirm('Are you sure?');"
                                >
                                    <?= $user['user_verified']
                                        ? 'Unverify'
                                        : 'Verify' ?>
                                </button>

                            </form>

                            |

                            <a href="user-view.php?id=<?= $secureId ?>&action=delete">
                                Delete
                            </a>

                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    <?php endif; ?>

<?php endif; ?>

<?php if ($section === 'reset_requests'): ?>

    <h2>Password Reset Requests</h2>

    <?php if (empty($resetRequests)): ?>

        <p>No password reset requests.</p>

    <?php else: ?>

        <table border="1" cellpadding="8">

            <thead>
                <tr>
                    <th>ID</th>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Status</th>
                    <th>Requested At</th>
                    <th>Resolved At</th>
                    <th>Actions</th>
                </tr>
            </thead>

            <tbody>

                <?php foreach ($resetRequests as $request): ?>

                    <?php
                    $secureId = urlencode(
                        generateSecureId($request['user_id'])
                    );
                    ?>

                    <tr>

                        <td>
                            <?= htmlspecialchars($request['reset_request_id']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($request['user_username'] ?? '-') ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($request['user_email'] ?? '-') ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($request['reset_request_status']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($request['reset_request_created_at']) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(
                                $request['reset_request_resolved_at'] ?? '—'
                            ) ?>
                        </td>

                        <td>

                            <?php if ($request['reset_request_status'] === 'pending'): ?>

                                <a href="user-view.php?id=<?= $secureId ?>&action=reset_password">
                                    Reset Password
                                </a>

                                |

                                <form
                                    method="POST"
                                    action="users.php?section=reset_requests&action=dismiss"
                                    style="display:inline;"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= htmlspecialchars(generateCsrfToken()) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="id"
                                        value="<?= (int) $request['reset_request_id'] ?>"
                                    >

                                    <button
                                        type="submit"
                                        onclick="return confirm('Dismiss this reset request?');"
                                    >
                                        Dismiss
                                    </button>

                                </form>

                            <?php else: ?>

                                —

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    <?php endif; ?>

<?php endif; ?>

<?php if (isset($_SESSION['alert'])): ?>

    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>

    <?php unset($_SESSION['alert']); ?>

<?php endif; ?>

</body>
</html>
