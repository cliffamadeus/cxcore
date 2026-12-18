<?php

require '../../../../config/config.php';

requireRole('manager');

requireCsrfToken();

$action = $_GET['action'] ?? '';

$stmt = $pdo->prepare("
    SELECT
        organizations.org_id,
        organizations.org_name,
        organizations.org_type,
        organizations.org_created_at,
        organizations.org_updated_at
    FROM organizations
    WHERE organizations.org_id = (
        SELECT org_id FROM users WHERE user_id = ? LIMIT 1
    )
    LIMIT 1
");
$stmt->execute([$_SESSION['user_id']]);
$org = $stmt->fetch();

$orgMembers = [];

if ($org) {

    $stmt = $pdo->prepare("
        SELECT
            users.user_id,
            users.user_username,
            users.user_email,
            users.user_role,
            GROUP_CONCAT(DISTINCT profiles.profile_label ORDER BY profiles.profile_label SEPARATOR ', ') AS profile_labels,
            COUNT(DISTINCT CASE WHEN user_profiles.assignment_status = 'active' THEN user_profiles.project_id END) AS project_count
        FROM users
        LEFT JOIN user_profiles
            ON user_profiles.user_id = users.user_id
            AND user_profiles.assignment_status = 'active'
        LEFT JOIN profiles
            ON profiles.profile_id = user_profiles.profile_id
        WHERE users.org_id = ?
        GROUP BY users.user_id
        ORDER BY users.user_username ASC
    ");
    $stmt->execute([$org['org_id']]);
    $orgMembers = $stmt->fetchAll();
}

if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $orgName = trim($_POST['org_name'] ?? '');
    $orgType = $_POST['org_type'] ?? 'cx_firm';

    if (!in_array($orgType, ['cx_firm', 'owner', 'contractor'], true)) {
        $orgType = 'cx_firm';
    }

    if ($orgName === '') {

        $_SESSION['alert'] = 'Organization name is required.';

    } else {

        try {

            if ($org) {

                $stmt = $pdo->prepare("
                    UPDATE organizations
                    SET org_name = ?, org_type = ?
                    WHERE org_id = ?
                ");
                $stmt->execute([$orgName, $orgType, $org['org_id']]);

                logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'update-organization', 'success');

                $_SESSION['alert'] = 'Organization updated.';

            } else {

                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    INSERT INTO organizations (org_name, org_type)
                    VALUES (?, ?)
                ");
                $stmt->execute([$orgName, $orgType]);

                $newOrgId = (int) $pdo->lastInsertId();

                $stmt = $pdo->prepare("
                    UPDATE users
                    SET org_id = ?
                    WHERE user_id = ?
                ");
                $stmt->execute([$newOrgId, $_SESSION['user_id']]);

                $pdo->commit();

                logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-organization', 'success');

                $_SESSION['alert'] = 'Organization created.';
            }

        } catch (Exception $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'save-organization', 'failed');

            $_SESSION['alert'] = 'Could not save organization.';
        }
    }

    header("Location: organizations.php");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Organization</title>
</head>
<body>

    <form method="POST" action="../../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Organization</h1>

    <nav>
        <a href="../index.php">My Team</a> |

    </nav>

    <hr>

    <h2><?= $org ? 'Organization Details' : 'Create Organization' ?></h2>

    <form method="POST" action="organizations.php?action=save">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

        <p>
            <label>Name</label><br>
            <input type="text" name="org_name" value="<?= htmlspecialchars($org['org_name'] ?? '') ?>" required>
        </p>

        <p>
            <label>Type</label><br>
            <select name="org_type" required>
                <option value="cx_firm" <?= ($org['org_type'] ?? 'cx_firm') === 'cx_firm' ? 'selected' : '' ?>>Commissioning Firm (Cx Firm)</option>
                <option value="owner" <?= ($org['org_type'] ?? '') === 'owner' ? 'selected' : '' ?>>Owner / Developer</option>
                <option value="contractor" <?= ($org['org_type'] ?? '') === 'contractor' ? 'selected' : '' ?>>Contractor</option>
            </select>
        </p>

        <button type="submit"><?= $org ? 'Save Changes' : 'Create Organization' ?></button>
    </form>

    <?php if ($org): ?>

        <hr>

        <h2>Organization Members</h2>

        <?php if (empty($orgMembers)): ?>

            <p>No members attached to this organization yet.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Email</th>
                        <th>System Role</th>
                        <th>Profile(s)</th>
                        <th>Active Projects</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orgMembers as $m): ?>
                        <tr>
                            <td><?= htmlspecialchars($m['user_username']) ?></td>
                            <td><?= htmlspecialchars($m['user_email']) ?></td>
                            <td><?= htmlspecialchars($m['user_role']) ?></td>
                            <td><?= htmlspecialchars($m['profile_labels'] ?? '—') ?></td>
                            <td><?= (int) $m['project_count'] ?></td>
                            <td>
                                <a href="team-member-view.php?user_id=<?= (int) $m['user_id'] ?>">View</a>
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