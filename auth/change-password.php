<?php
require_once '../config/config.php';

// Must be logged in, but not necessarily past the first-time gate
if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

// If they don't need to change the password, send them into the app
if (!mustChangePassword($pdo)) {
    header('Location: ' . BASE_URL . '/app/' . $_SESSION['user_role'] . '/index.php');
    exit;
}

requireCsrfToken();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $current     = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password']     ?? '';
    $confirm     = $_POST['confirm_password'] ?? '';

    if ($current === '' || $newPassword === '' || $confirm === '') {

        $error = 'All fields are required.';

    } elseif ($newPassword !== $confirm) {

        $error = 'New passwords do not match.';

    } elseif (strlen($newPassword) < 8) {

        $error = 'Password must be at least 8 characters.';

    } elseif ($newPassword === 'password123') {

        $error = 'You cannot reuse the temporary password.';

    } else {

        $stmt = $pdo->prepare("
            SELECT user_password
            FROM users
            WHERE user_id = ?
        ");
        $stmt->execute([$_SESSION['user_id']]);
        $hash = $stmt->fetchColumn();

        if (!$hash || !password_verify($current, $hash)) {

            $error = 'Current password is incorrect.';

        } else {

            $stmt = $pdo->prepare("
                UPDATE users
                SET
                    user_password = ?,
                    user_must_change_password = 0
                WHERE user_id = ?
            ");
            $stmt->execute([
                password_hash($newPassword, PASSWORD_DEFAULT),
                $_SESSION['user_id']
            ]);

            logActivity(
                $pdo,
                $_SESSION['user_id'],
                $_SESSION['user_email'] ?? null,
                $_SESSION['user_role'] . '-change-password-first-time',
                'success'
            );

            // ✅ Flash success message for the next page
            $_SESSION['alert'] = 'Password changed successfully. Welcome aboard!';

            header('Location: ' . BASE_URL . '/app/' . $_SESSION['user_role'] . '/index.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set a New Password</title>
</head>
<body>

<h1>Set a New Password</h1>

<p>
    Your account was created with a temporary password.
    Please choose a new password to continue.
</p>

<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

    <p>
        <label for="current_password">Current (temporary) password</label><br>
        <input type="password" id="current_password" name="current_password" required>
        <button type="button" class="password-toggle" data-target="current_password" aria-label="Show password">👁</button>
    </p>

    <p>
        <label for="new_password">New password</label><br>
        <input type="password" id="new_password" name="new_password" minlength="8" required>
        <button type="button" class="password-toggle" data-target="new_password" aria-label="Show password">👁</button>
    </p>

    <p>
        <label for="confirm_password">Confirm new password</label><br>
        <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
        <button type="button" class="password-toggle" data-target="confirm_password" aria-label="Show password">👁</button>
    </p>

    <button type="submit">Save New Password</button>
</form>

<?php if ($error !== ''): ?>
    <p style="color: red;"><?= htmlspecialchars($error) ?></p>
<?php endif; ?>

<form method="POST" action="<?= BASE_URL ?>/auth/signout.php">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
    <button type="submit">Sign Out</button>
</form>

<script>
    document.querySelectorAll('.password-toggle').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.dataset.target);
            if (!input) return;

            var isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';

            button.textContent = isPassword ? '🙈' : '👁';
            button.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
        });
    });
</script>

</body>
</html>