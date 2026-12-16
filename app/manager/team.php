<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$action = $_GET['action'] ?? '';


// Fetch data
$team = $pdo->query("
    SELECT
        users.user_id,
        users.user_username,
        users.user_email,
        GROUP_CONCAT(profiles.profile_label SEPARATOR ', ') AS profile_labels
    FROM users
    LEFT JOIN user_profiles
        ON user_profiles.user_id = users.user_id
        AND user_profiles.assignment_status = 'active'
    LEFT JOIN profiles
        ON profiles.profile_id = user_profiles.profile_id
    WHERE users.user_role = 'user'
    GROUP BY users.user_id
    ORDER BY users.user_username ASC
")->fetchAll();

$activeProfiles = $pdo->query("
    SELECT profile_id, profile_key, profile_label
    FROM profiles
    WHERE profile_is_active = 1
    ORDER BY profile_label ASC
")->fetchAll();

// Add Team Member (create user + assign profile in one step)
if ($action === 'invite' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $email     = trim($_POST['new_user_email'] ?? '');
    $username  = trim($_POST['new_user_username'] ?? '');
    $profileId = (int) ($_POST['profile_id'] ?? 0);

    if ($email === '' || $username === '' || $profileId <= 0) {

        $_SESSION['alert'] = 'Email, username, and profile are required.';

    } else {

        // Profile must exist and be active
        $stmt = $pdo->prepare("
            SELECT profile_id FROM profiles
            WHERE profile_id = ? AND profile_is_active = 1
        ");
        $stmt->execute([$profileId]);

        if (!$stmt->fetch()) {

            $_SESSION['alert'] = 'Profile not found or inactive.';

        } else {

            // Duplicate check
            $stmt = $pdo->prepare("
                SELECT user_id FROM users
                WHERE user_email = ? OR user_username = ?
                LIMIT 1
            ");
            $stmt->execute([$email, $username]);

            if ($stmt->fetch()) {

                $_SESSION['alert'] = 'Email or username already exists.';

            } else {

                try {

                    $pdo->beginTransaction();

                    // Role HARD-CODED to 'user'. Never trust POST.
                    $stmt = $pdo->prepare("
                        INSERT INTO users (
                            user_email,
                            user_username,
                            user_password,
                            user_role,
                            user_verified,
                            user_must_change_password
                        )
                        VALUES (?, ?, ?, 'user', 1, 1)
                    ");
                    $stmt->execute([$email, $username, password_hash('password123', PASSWORD_DEFAULT)]);

                    $newUserId = (int) $pdo->lastInsertId();

                    // Assign the chosen profile
                    $stmt = $pdo->prepare("
                        INSERT INTO user_profiles (user_id, profile_id, assigned_by, assignment_status)
                        VALUES (?, ?, ?, 'active')
                    ");
                    $stmt->execute([$newUserId, $profileId, $_SESSION['user_id']]);

                    $pdo->commit();

                    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'invite-user', 'success');

                    $_SESSION['alert'] = 'Team member created with profile assigned. Temporary password: password123';

                } catch (Exception $e) {

                    $pdo->rollBack();

                    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'invite-user', 'failed');

                    $_SESSION['alert'] = 'Could not create team member.';
                }
            }
        }
    }

    header("Location: team.php");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Team</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>My Team</h1>

    <nav>
        <a href="index.php">Back to Manager Dashboard</a> |
    </nav>

    <hr>

    <p>
        <a href="team.php?action=invite">Add Team Member</a>
    </p>

    <?php if ($action === 'invite'): ?>

        <h2>Add Team Member</h2>

        <p>
            Creates a new <strong>user</strong> account with the temporary password
            <code>password123</code> and assigns the selected profile.
        </p>

        <?php if (empty($activeProfiles)): ?>

            <p>
                You need at least one active profile first.
                <a href="../admin/user-profiles.php">Manage profiles</a>.
            </p>

        <?php else: ?>

            <form method="POST" action="team.php?action=invite">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

                <p>
                    <label>Email</label><br>
                    <input type="email" name="new_user_email" required>
                </p>

                <p>
                    <label>Username</label><br>
                    <input type="text" name="new_user_username" required>
                </p>

                <p>
                    <label>Profile</label><br>
                    <select name="profile_id" required>
                        <option value="">-- Select Profile --</option>
                        <?php foreach ($activeProfiles as $p): ?>
                            <option value="<?= (int) $p['profile_id'] ?>">
                                <?= htmlspecialchars($p['profile_label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>

                <button type="submit">Create &amp; Assign</button>
                <a href="team.php">Cancel</a>
            </form>

        <?php endif; ?>

    <?php else: ?>

        <table border="1" cellpadding="8">
            <thead>
                <tr>
                    <th>Username</th>
                    <th>Email</th>
                    <th>Profile(s)</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($team as $member): ?>
                    <tr>
                        <td><?= htmlspecialchars($member['user_username']) ?></td>
                        <td><?= htmlspecialchars($member['user_email']) ?></td>
                        <td><?= htmlspecialchars($member['profile_labels'] ?? '—') ?></td>
                        <td>
                            <a href="../admin/user-profiles.php?action=assign&user_id=<?= (int) $member['user_id'] ?>">
                                Assign Profile
                            </a>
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