
<?php

require '../../config/config.php';

requireRole('admin');

// VALIDATE SECURE USER ID
$secureId = $_GET['id'] ?? '';

$userId = verifySecureId($secureId);

if ($userId === false) {
    http_response_code(404);
    exit('Invalid or tampered user reference.');
}

$action = $_GET['action'] ?? 'view';

$allowedActions = [
    'view',
    'update',
    'delete',
    'reset_password'
];

if (!in_array($action, $allowedActions, true)) {
    http_response_code(400);
    exit('Invalid action.');
}

// FETCH USER
$stmt = $pdo->prepare("
    SELECT
        user_id,
        user_email,
        user_username,
        user_role,
        user_verified,
        user_created_at
    FROM users
    WHERE user_id = ?
    LIMIT 1
");

$stmt->execute([$userId]);

$user = $stmt->fetch();

if (!$user) {
    http_response_code(404);
    exit('User not found.');
}


// UPDATE USER
if ($action === 'update' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    requireCsrfToken();

    $email = trim($_POST['user_email'] ?? '');
    $username = trim($_POST['user_username'] ?? '');
    $password = $_POST['user_password'] ?? '';
    $role = $_POST['user_role'] ?? 'user';

    $allowedRoles = ['admin', 'manager', 'user'];

    if (!in_array($role, $allowedRoles, true)) {
        $role = 'user';
    }

    if ($email === '' || $username === '') {

        $_SESSION['alert'] =
            'Please fill in all required fields.';

    } else {

        $stmt = $pdo->prepare("
            SELECT user_id
            FROM users
            WHERE (user_email = ? OR user_username = ?)
                AND user_id != ?
            LIMIT 1
        ");

        $stmt->execute([
            $email,
            $username,
            $userId
        ]);

        if ($stmt->fetch()) {

            $_SESSION['alert'] =
                'Email or username already in use.';

        } else {

            if ($password !== '') {

                $hashedPassword = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET
                        user_email = ?,
                        user_username = ?,
                        user_password = ?,
                        user_role = ?
                    WHERE user_id = ?
                ");

                $stmt->execute([
                    $email,
                    $username,
                    $hashedPassword,
                    $role,
                    $userId
                ]);

            } else {

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET
                        user_email = ?,
                        user_username = ?,
                        user_role = ?
                    WHERE user_id = ?
                ");

                $stmt->execute([
                    $email,
                    $username,
                    $role,
                    $userId
                ]);
            }

            logActivity(
                $pdo,
                $_SESSION['user_id'],
                $_SESSION['user_email'] ?? null,
                'update-user',
                'success'
            );

            $_SESSION['alert'] =
                'User updated successfully.';

            header(
                'Location: user-view.php?id=' .
                urlencode($secureId)
            );
            exit;
        }
    }
}

// RESET USER PASSWORD
if (
    $action === 'reset_password' &&
    $_SERVER['REQUEST_METHOD'] === 'POST'
) {

    requireCsrfToken();

    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($newPassword === '' || $confirmPassword === '') {

        $_SESSION['alert'] =
            'Please fill in both password fields.';

    } elseif ($newPassword !== $confirmPassword) {

        $_SESSION['alert'] =
            'Passwords do not match.';

    } elseif (strlen($newPassword) < 8) {

        $_SESSION['alert'] =
            'Password must be at least 8 characters.';

    } else {

        $hashedPassword = password_hash(
            $newPassword,
            PASSWORD_DEFAULT
        );

        $stmt = $pdo->prepare("
            UPDATE users
            SET user_password = ?
            WHERE user_id = ?
        ");

        $stmt->execute([
            $hashedPassword,
            $userId
        ]);

        $stmt = $pdo->prepare("
            UPDATE password_reset_requests
            SET
                reset_request_status = 'done',
                reset_request_resolved_at = CURRENT_TIMESTAMP,
                reset_request_resolved_by = ?
            WHERE user_id = ?
                AND reset_request_status = 'pending'
        ");

        $stmt->execute([
            $_SESSION['user_id'],
            $userId
        ]);

        logActivity(
            $pdo,
            $_SESSION['user_id'],
            $_SESSION['user_email'] ?? null,
            'reset-user-password',
            'success'
        );

        $_SESSION['alert'] =
            'User password reset successfully.';

        header(
            'Location: user-view.php?id=' .
            urlencode($secureId)
        );
        exit;
    }
}

// DELETE USER
if ($action === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    requireCsrfToken();

    // Prevent self-deletion.
    if ((int) $_SESSION['user_id'] === (int) $userId) {

        $_SESSION['alert'] =
            'You cannot delete your own account.';

        header('Location: users.php?section=users');
        exit;
    }

    $adminPassword = $_POST['admin_password'] ?? '';

    if ($adminPassword === '') {

        $_SESSION['alert'] =
            'Please enter your password to confirm deletion.';

    } else {

        // Retrieve administrator account.
        $stmt = $pdo->prepare("
            SELECT user_id, user_password, user_role
            FROM users
            WHERE user_id = ?
            LIMIT 1
        ");

        $stmt->execute([
            $_SESSION['user_id']
        ]);

        $admin = $stmt->fetch();

        if (!$admin || $admin['user_role'] !== 'admin') {

            http_response_code(403);
            exit('Administrator access required.');

        } elseif (!password_verify(
            $adminPassword,
            $admin['user_password']
        )) {

            logActivity(
                $pdo,
                $_SESSION['user_id'],
                $_SESSION['user_email'] ?? null,
                'delete-user-failed-password',
                'failure'
            );

            $_SESSION['alert'] =
                'Incorrect password. User was not deleted.';

        } else {

            try {

                $pdo->beginTransaction();

                // Lock the target user's role.
                $stmt = $pdo->prepare("
                    SELECT user_role
                    FROM users
                    WHERE user_id = ?
                    FOR UPDATE
                ");

                $stmt->execute([$userId]);

                $targetRole = $stmt->fetchColumn();

                if (!$targetRole) {
                    throw new RuntimeException('User not found.');
                }

                // Count remaining users in that role.
                $stmt = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM users
                    WHERE user_role = ?
                    FOR UPDATE
                ");

                $stmt->execute([$targetRole]);

                $roleCount = (int) $stmt->fetchColumn();

                if ($roleCount <= 1) {

                    throw new RuntimeException(
                        'Cannot delete this user: they are the only remaining "' .
                        $targetRole .
                        '" in the system.'
                    );
                }

                $stmt = $pdo->prepare("
                    DELETE FROM users
                    WHERE user_id = ?
                ");

                $stmt->execute([$userId]);

                $pdo->commit();

                logActivity(
                    $pdo,
                    $_SESSION['user_id'],
                    $_SESSION['user_email'] ?? null,
                    'delete-user',
                    'success'
                );

                $_SESSION['alert'] =
                    'User deleted successfully.';

                header('Location: users.php?section=users');
                exit;

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $_SESSION['alert'] = $e->getMessage();
            }
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Details</title>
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
    <a href="users.php?section=users">Back to Users</a>
</nav>

<hr>

<h2>
    <?= $action === 'update'
        ? 'Edit User'
        : ($action === 'delete'
            ? 'Delete User'
            : ($action === 'reset_password'
                ? 'Reset User Password'
                : 'User Details')) ?>
</h2>

<?php if ($action === 'view'): ?>

    <table border="1" cellpadding="8">

        <tr>
            <th>Email</th>
            <td><?= htmlspecialchars($user['user_email']) ?></td>
        </tr>

        <tr>
            <th>Username</th>
            <td><?= htmlspecialchars($user['user_username']) ?></td>
        </tr>

        <tr>
            <th>Role</th>
            <td><?= htmlspecialchars($user['user_role']) ?></td>
        </tr>

        <tr>
            <th>Verified</th>
            <td>
                <?= $user['user_verified']
                    ? 'Verified'
                    : 'Unverified' ?>
            </td>
        </tr>

        <tr>
            <th>Created At</th>
            <td><?= htmlspecialchars($user['user_created_at']) ?></td>
        </tr>

    </table>

    <p>
        <a href="user-view.php?id=<?= urlencode($secureId) ?>&action=update">
            Edit User
        </a>
        |
        <a href="user-view.php?id=<?= urlencode($secureId) ?>&action=reset_password">
            Reset Password
        </a>
        |
        <a href="user-view.php?id=<?= urlencode($secureId) ?>&action=delete">
            Delete User
        </a>
    </p>

<?php elseif ($action === 'update'): ?>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars(generateCsrfToken()) ?>"
        >

        <p>
            <label>Email</label><br>
            <input
                type="email"
                name="user_email"
                value="<?= htmlspecialchars($user['user_email']) ?>"
                required
            >
        </p>

        <p>
            <label>Username</label><br>
            <input
                type="text"
                name="user_username"
                value="<?= htmlspecialchars($user['user_username']) ?>"
                required
            >
        </p>

        <p>
            <label>New Password</label><br>
            <input
                type="password"
                name="user_password"
                placeholder="Leave blank to keep current password"
            >
        </p>

        <p>
            <label>Role</label><br>
            <select name="user_role" required>

                <option value="user"
                    <?= $user['user_role'] === 'user' ? 'selected' : '' ?>>
                    User
                </option>

                <option value="manager"
                    <?= $user['user_role'] === 'manager' ? 'selected' : '' ?>>
                    Manager
                </option>

                <option value="admin"
                    <?= $user['user_role'] === 'admin' ? 'selected' : '' ?>>
                    Admin
                </option>

            </select>
        </p>

        <button type="submit">Update User</button>

        <a href="user-view.php?id=<?= urlencode($secureId) ?>">
            Cancel
        </a>

    </form>

<?php elseif ($action === 'reset_password'): ?>

    <p>
        Resetting password for:
        <strong><?= htmlspecialchars($user['user_email']) ?></strong>
    </p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars(generateCsrfToken()) ?>"
        >

        <p>
            <label>New Password</label><br>
            <input
                type="password"
                name="new_password"
                minlength="8"
                required
            >
        </p>

        <p>
            <label>Confirm Password</label><br>
            <input
                type="password"
                name="confirm_password"
                minlength="8"
                required
            >
        </p>

        <button type="submit">Reset Password</button>

        <a href="user-view.php?id=<?= urlencode($secureId) ?>">
            Cancel
        </a>

    </form>

<?php elseif ($action === 'delete'): ?>

    <h3>Confirm User Deletion</h3>

    <p>
        You are about to permanently delete:
    </p>

    <table border="1" cellpadding="8">

        <tr>
            <th>Email</th>
            <td><?= htmlspecialchars($user['user_email']) ?></td>
        </tr>

        <tr>
            <th>Username</th>
            <td><?= htmlspecialchars($user['user_username']) ?></td>
        </tr>

        <tr>
            <th>Role</th>
            <td><?= htmlspecialchars($user['user_role']) ?></td>
        </tr>

    </table>

    <p style="color:red;">
        <strong>Warning:</strong> This action cannot be undone.
    </p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars(generateCsrfToken()) ?>"
        >

        <p>
            <label>Enter your administrator password</label><br>
            <input
                type="password"
                name="admin_password"
                required
                autofocus
            >
        </p>

        <button
            type="submit"
            onclick="return confirm('Permanently delete this user?');"
        >
            Delete User
        </button>

        <a href="user-view.php?id=<?= urlencode($secureId) ?>">
            Cancel
        </a>

    </form>

<?php endif; ?>

<?php if (isset($_SESSION['alert'])): ?>

    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>

    <?php unset($_SESSION['alert']); ?>

<?php endif; ?>

</body>
</html>
