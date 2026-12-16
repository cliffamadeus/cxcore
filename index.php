<?php
require_once 'config/config.php';

if (isset($_SESSION['user_id'])) {
    // If already logged in, route them to the correct dashboard
    if (hasProfile($pdo, $_SESSION['user_id'], 'contractor')) {
        header('Location: ' . BASE_URL . '/root/contractor/index.php');
    } else {
        header('Location: ' . BASE_URL . '/app/' . $_SESSION['user_role'] . '/index.php');
    }
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    requireCsrfToken();

    $login    = trim($_POST['login'] ?? '');
    $password = $_POST['password'] ?? '';

    $error = 'Invalid login credentials';

    if ($login === '' || $password === '') {

        logActivity($pdo, null, $login, 'login', 'failed');

    } else {

        $result = loginUser($pdo, $login, $password);

        if ($result === true) {
            
            // Check if the user is an contractor
            if (hasProfile($pdo, $_SESSION['user_id'], 'contractor')) {
                header('Location: ' . BASE_URL . '/root/contractor/');
            } else {
                header('Location: ' . BASE_URL . '/app/' . $_SESSION['user_role'] . '/index.php');
            }
            exit;

        } elseif ($result === 'must_change_password') {

            logActivity(
                $pdo,
                $_SESSION['user_id'],
                $_SESSION['user_email'] ?? null,
                $_SESSION['user_role'] . '-login-first-time',
                'success'
            );

            header('Location: ' . BASE_URL . '/auth/change-password.php');
            exit;

        } elseif ($result === 'active_session') {

            $error = 'This account is already logged in on another device';

        } elseif ($result === 'unverified') {

            $error = 'Your account is pending admin verification. Please contact an administrator.';

        } else {

            $error = 'Invalid Login Credentials';
        }
    }
}

/**
 * Helper to check if a user has an active profile assigned.
 * 
 * @param PDO $pdo
 * @param int $userId
 * @param string $profileKey
 * @return bool
 */
function hasProfile(PDO $pdo, int $userId, string $profileKey): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 
        FROM user_profiles up
        JOIN profiles p ON p.profile_id = up.profile_id
        WHERE up.user_id = ? 
          AND p.profile_key = ? 
          AND up.assignment_status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$userId, $profileKey]);
    return (bool) $stmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>
</head>
<body>

<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
    <label>Username or Email</label>
    <input type="text" name="login" required>
    <br><br>
    <label>Password</label>
    <input type="password" name="password" required>
    <br>
    <button type="submit">Sign In</button>
</form>

<?php if ($error !== ''): ?>
    <p><?= htmlspecialchars($error) ?></p>
<?php endif; ?>

<?php if (isset($_GET['timeout'])): ?>
    <p>Your session has expired due to inactivity. Please log in again.</p>
<?php endif; ?>

</body>
</html>