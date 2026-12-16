<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$section = $_GET['section'] ?? 'profiles';
$action  = $_GET['action']  ?? '';

// -----------------------------------------------------------
// Fetch data for the current section
// -----------------------------------------------------------

if ($section === 'profiles') {

    $profiles = $pdo->query("
        SELECT *
        FROM profiles
        ORDER BY profile_label ASC
    ")->fetchAll();
}

if ($section === 'team') {

    // Active profiles for the invite dropdown
    $activeProfiles = $pdo->query("
        SELECT profile_id, profile_key, profile_label
        FROM profiles
        WHERE profile_is_active = 1
        ORDER BY profile_label ASC
    ")->fetchAll();

    // Team members: plain users only, with their active profile(s)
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
}

// -----------------------------------------------------------
// Create Profile
// -----------------------------------------------------------

if ($section === 'profiles' && $action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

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

    header("Location: index.php?section=profiles");
    exit;
}

// -----------------------------------------------------------
// Toggle Profile
// -----------------------------------------------------------

if ($section === 'profiles' && $action === 'toggle') {

    $id = (int) ($_GET['id'] ?? 0);

    $stmt = $pdo->prepare("UPDATE profiles SET profile_is_active = NOT profile_is_active WHERE profile_id = ?");
    $stmt->execute([$id]);

    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'toggle-profile', 'success');

    $_SESSION['alert'] = 'Profile status updated.';
    header("Location: index.php?section=profiles");
    exit;
}

// -----------------------------------------------------------
// Invite Team Member (create user + assign profile)
// -----------------------------------------------------------

if ($section === 'team' && $action === 'invite' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $email     = trim($_POST['new_user_email'] ?? '');
    $username  = trim($_POST['new_user_username'] ?? '');
    $profileId = (int) ($_POST['profile_id'] ?? 0);

    if ($email === '' || $username === '' || $profileId <= 0) {

        $_SESSION['alert'] = 'Email, username, and profile are required.';

    } else {

        // Profile must exist and be active
        $stmt = $pdo->prepare("SELECT profile_id FROM profiles WHERE profile_id = ? AND profile_is_active = 1");
        $stmt->execute([$profileId]);

        if (!$stmt->fetch()) {

            $_SESSION['alert'] = 'Profile not found or inactive.';

        } else {

            // Duplicate check
            $stmt = $pdo->prepare("SELECT user_id FROM users WHERE user_email = ? OR user_username = ? LIMIT 1");
            $stmt->execute([$email, $username]);

            if ($stmt->fetch()) {

                $_SESSION['alert'] = 'Email or username already exists.';

            } else {

                try {

                    $pdo->beginTransaction();

                    // Create the user. Role is HARD-CODED to 'user'. Never trust POST.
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

                    $_SESSION['alert'] = 'Team member created. Temporary password: password123';

                } catch (Exception $e) {

                    $pdo->rollBack();

                    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'invite-user', 'failed');

                    $_SESSION['alert'] = 'Could not create team member.';
                }
            }
        }
    }

    header("Location: index.php?section=team");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manager Panel</title>
</head>
<body>

    <form method="POST" action="../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Manager Panel</h1>

    <nav>
        <a href="index.php?section=profiles">Profiles</a> |
        <a href="index.php?section=team">My Team</a>
    </nav>

    <hr>

    <!-- PROFILES -->
    <?php if ($section === 'profiles'): ?>

        <h2>Profiles</h2>

        <p>
            <a href="index.php?section=profiles&action=create">Add Profile</a>
        </p>

        <?php if ($action === 'create'): ?>

            <h3>Add Profile</h3>

            <form method="POST">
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
                <a href="index.php?section=profiles">Cancel</a>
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
                                <a href="index.php?section=profiles&action=toggle&id=<?= (int) $p['profile_id'] ?>"
                                   onclick="return confirm('Toggle this profile?');">
                                    <?= $p['profile_is_active'] ? 'Deactivate' : 'Activate' ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

    <?php endif; ?>

    <!-- MY TEAM -->
    <?php if ($section === 'team'): ?>

        <h2>My Team</h2>

        <p>
            <a href="index.php?section=team&action=invite">Add Team Member</a>
        </p>

        <?php if ($action === 'invite'): ?>

            <h3>Add Team Member</h3>

            <p>
                Creates a new <strong>user</strong> account with the temporary password
                <code>password123</code> and assigns the selected profile.
            </p>

            <?php if (empty($activeProfiles)): ?>

                <p>You need at least one active profile first.</p>

            <?php else: ?>

                <form method="POST" action="index.php?section=team&action=invite">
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
                    <a href="index.php?section=team">Cancel</a>
                </form>

            <?php endif; ?>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Profile(s)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($team as $member): ?>
                        <tr>
                            <td><?= htmlspecialchars($member['user_username']) ?></td>
                            <td><?= htmlspecialchars($member['user_email']) ?></td>
                            <td><?= htmlspecialchars($member['profile_labels'] ?? '—') ?></td>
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