<?php

require '../../config/config.php';

requireRole('admin');

requireCsrfToken();

$action = $_GET['action'] ?? '';

// -----------------------------------------------------------
// Fetch data
// -----------------------------------------------------------

$profiles = $pdo->query("
    SELECT *
    FROM profiles
    ORDER BY profile_label ASC
")->fetchAll();

$activeProfiles = $pdo->query("
    SELECT profile_id, profile_key, profile_label
    FROM profiles
    WHERE profile_is_active = 1
    ORDER BY profile_label ASC
")->fetchAll();

$assignments = $pdo->query("
    SELECT
        user_profiles.user_profile_id,
        user_profiles.user_id,
        user_profiles.assigned_at,
        users.user_username,
        users.user_email,
        profiles.profile_id,
        profiles.profile_key,
        profiles.profile_label,
        assigner.user_username AS assigned_by_username
    FROM user_profiles
    JOIN users
        ON users.user_id = user_profiles.user_id
    JOIN profiles
        ON profiles.profile_id = user_profiles.profile_id
    LEFT JOIN users AS assigner
        ON assigner.user_id = user_profiles.assigned_by
    WHERE user_profiles.assignment_status = 'active'
    ORDER BY users.user_username ASC, profiles.profile_label ASC
")->fetchAll();

$eligibleUsers = $pdo->query("
    SELECT user_id, user_username, user_email
    FROM users
    WHERE user_role = 'user'
    ORDER BY user_username ASC
")->fetchAll();

$preselectUserId = (int) ($_GET['user_id'] ?? 0);

// -----------------------------------------------------------
// Create Profile
// -----------------------------------------------------------

if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $key   = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', trim($_POST['profile_key'] ?? '')));
    $label = trim($_POST['profile_label'] ?? '');

    if ($key === '' || $label === '') {

        $_SESSION['alert'] = 'Key and label are required.';

    } else {

        $stmt = $pdo->prepare("SELECT profile_id FROM profiles WHERE profile_key = ?");
        $stmt->execute([$key]);

        if ($stmt->fetch()) {

            $_SESSION['alert'] = 'That profile key already exists.';

        } else {

            $stmt = $pdo->prepare("
                INSERT INTO profiles (profile_key, profile_label)
                VALUES (?, ?)
            ");
            $stmt->execute([$key, $label]);

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-profile', 'success');

            $_SESSION['alert'] = 'Profile created.';
        }
    }

    header("Location: user-profiles.php");
    exit;
}

// -----------------------------------------------------------
// Toggle Profile
// -----------------------------------------------------------

if ($action === 'toggle') {

    $id = (int) ($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("UPDATE profiles SET profile_is_active = NOT profile_is_active WHERE profile_id = ?");
    $stmt->execute([$id]);

    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'toggle-profile', 'success');

    $_SESSION['alert'] = 'Profile status updated.';
    header("Location: user-profiles.php");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profiles &amp; User Profiles</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Profiles</h1>

    <nav>
        <a href="users.php">Back to Users</a>
    </nav>

    <hr>

    <!-- PROFILES -->

    <h2>Profile Definitions</h2>

    <p>
        <a href="user-profiles.php?action=create">Add Profile</a>
    </p>

    <?php if ($action === 'create'): ?>

        <h3>Add Profile</h3>

        <form method="POST" action="user-profiles.php?action=create">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

            <p>
                <label>Key</label><br>
                <input type="text" name="profile_key" placeholder="e.g. site_engineer" pattern="[A-Za-z0-9_]+" required>
            </p>

            <p>
                <label>Label</label><br>
                <input type="text" name="profile_label" placeholder="e.g. Site Engineer" required>
            </p>

            <button type="submit">Save</button>
            <a href="user-profiles.php">Cancel</a>
        </form>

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
                <?php foreach ($profiles as $p): ?>
                    <tr>
                        <td><code><?= htmlspecialchars($p['profile_key']) ?></code></td>
                        <td><?= htmlspecialchars($p['profile_label']) ?></td>
                        <td>
                            <?php if ($p['profile_is_active']): ?>
                                <strong style="color: green;">Active</strong>
                            <?php else: ?>
                                <strong style="color: red;">Inactive</strong>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="user-profiles.php?action=toggle&id=<?= (int) $p['profile_id'] ?>"
                               onclick="return confirm('Toggle this profile?');">
                                <?= $p['profile_is_active'] ? 'Deactivate' : 'Activate' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

    <?php endif; ?>

    <hr>
    
</body>

<?php if (isset($_SESSION['alert'])): ?>
    <script>
        alert(<?= json_encode($_SESSION['alert']) ?>);
    </script>
    <?php unset($_SESSION['alert']); ?>
<?php endif; ?>

</html>