<?php

require '../../config/config.php';

requireRole('manager');

requireCsrfToken();

$action = $_GET['action'] ?? '';

$projects = $pdo->query("
    SELECT
        projects.project_id,
        projects.project_name,
        projects.project_description,
        projects.project_status,
        projects.project_created_at,
        COUNT(DISTINCT user_profiles.user_id) AS member_count
    FROM projects
    LEFT JOIN user_profiles
        ON user_profiles.project_id = projects.project_id
        AND user_profiles.assignment_status = 'active'
    GROUP BY projects.project_id
    ORDER BY projects.project_created_at DESC
")->fetchAll();

$eligibleUsers = $pdo->query("
    SELECT
        users.user_id,
        users.user_username,
        users.user_email,
        GROUP_CONCAT(DISTINCT profiles.profile_id) AS profile_ids,
        GROUP_CONCAT(DISTINCT profiles.profile_label ORDER BY profiles.profile_label SEPARATOR ', ') AS profile_labels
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

if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $name        = trim($_POST['project_name'] ?? '');
    $description = trim($_POST['project_description'] ?? '');

    $memberIds   = $_POST['member_user_id'] ?? [];
    $profileIds  = $_POST['profile_id'] ?? [];

    $members = [];

    for ($i = 0; $i < max(count($memberIds), count($profileIds)); $i++) {

        $uid = (int) ($memberIds[$i] ?? 0);
        $pid = (int) ($profileIds[$i] ?? 0);

        if ($uid > 0 && $pid > 0) {
            $members[] = ['user_id' => $uid, 'profile_id' => $pid];
        }
    }

    if ($name === '' || empty($members)) {

        $_SESSION['alert'] = 'Project name and at least one member with a profile are required.';

    } else {

        $stmt = $pdo->prepare("SELECT project_id FROM projects WHERE project_name = ?");
        $stmt->execute([$name]);

        if ($stmt->fetch()) {

            $_SESSION['alert'] = 'A project with that name already exists.';

        } else {

            $seenUsers = [];
            $invalid   = false;

            foreach ($members as $m) {

                if (isset($seenUsers[$m['user_id']])) {
                    $invalid = true;
                    break;
                }

                $seenUsers[$m['user_id']] = true;

                $stmt = $pdo->prepare("SELECT user_id FROM users WHERE user_id = ? AND user_role = 'user'");
                $stmt->execute([$m['user_id']]);

                if (!$stmt->fetch()) {
                    $invalid = true;
                    break;
                }

                $stmt = $pdo->prepare("SELECT profile_id FROM profiles WHERE profile_id = ? AND profile_is_active = 1");
                $stmt->execute([$m['profile_id']]);

                if (!$stmt->fetch()) {
                    $invalid = true;
                    break;
                }
            }

            if ($invalid) {

                $_SESSION['alert'] = 'One or more members or profiles are invalid, duplicated, or inactive.';

            } else {

                try {

                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare("
                        INSERT INTO projects (project_name, project_description)
                        VALUES (?, ?)
                    ");
                    $stmt->execute([$name, $description ?: null]);

                    $newProjectId = (int) $pdo->lastInsertId();

                    $stmt = $pdo->prepare("
                        INSERT INTO user_profiles (user_id, profile_id, project_id, assigned_by, assignment_status)
                        VALUES (?, ?, ?, ?, 'active')
                    ");

                    foreach ($members as $m) {
                        $stmt->execute([$m['user_id'], $m['profile_id'], $newProjectId, $_SESSION['user_id']]);
                    }

                    $pdo->commit();

                    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-project', 'success');

                    $_SESSION['alert'] = 'Project created with ' . count($members) . ' member(s).';

                } catch (Exception $e) {

                    $pdo->rollBack();

                    logActivity($pdo, $_SESSION['user_id'], $_SESSION['user_email'] ?? null, 'create-project', 'failed');

                    $_SESSION['alert'] = 'Could not create project.';
                }
            }
        }
    }

    header("Location: projects.php");
    exit;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Projects</title>
</head>
<body>

    <form method="POST" action="../../../auth/signout.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">
        <button type="submit">Sign Out</button>
    </form>

    <h1>Projects</h1>

    <nav>
        <a href="index.php">Manager Panel</a>
    </nav>

    <hr>

    <p>
        <a href="projects.php?action=create">Add Project</a>
    </p>

    <?php if ($action === 'create'): ?>

        <h2>Add Project</h2>

        <?php if (empty($eligibleUsers) || empty($activeProfiles)): ?>

            <p>
                You need at least one plain user and one active profile before creating a project.
            </p>

        <?php else: ?>

            <form method="POST" action="projects.php?action=create" id="project-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCsrfToken()) ?>">

                <p>
                    <label>Name</label><br>
                    <input type="text" name="project_name" required>
                </p>

                <p>
                    <label>Description</label><br>
                    <textarea name="project_description" rows="3"></textarea>
                </p>

                <fieldset>
                    <legend>Members</legend>

                    <div id="members">
                        <p class="member-row">
                            <select name="member_user_id[]" class="member-user-select" required>
                                <option value="">-- Select User --</option>
                                <?php foreach ($eligibleUsers as $u): ?>
                                    <option value="<?= (int) $u['user_id'] ?>"
                                            data-profile-ids="<?= htmlspecialchars($u['profile_ids'] ?? '') ?>"
                                            data-profile-labels="<?= htmlspecialchars($u['profile_labels'] ?? '') ?>">
                                        <?= htmlspecialchars($u['user_username']) ?>
                                        (<?= htmlspecialchars($u['user_email']) ?>)
                                        <?= !empty($u['profile_labels']) ? ' — ' . htmlspecialchars($u['profile_labels']) : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <select name="profile_id[]" class="member-profile-select" required>
                                <option value="">-- Select Profile --</option>
                                <?php foreach ($activeProfiles as $p): ?>
                                    <option value="<?= (int) $p['profile_id'] ?>">
                                        <?= htmlspecialchars($p['profile_label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </p>
                    </div>

                    <button type="button" id="add-member">Add another member</button>
                </fieldset>

                <p>
                    <button type="submit">Create</button>
                    <a href="projects.php">Cancel</a>
                </p>
            </form>

            <template id="member-row-template">
                <p class="member-row">
                    <select name="member_user_id[]" class="member-user-select" required>
                        <option value="">-- Select User --</option>
                        <?php foreach ($eligibleUsers as $u): ?>
                            <option value="<?= (int) $u['user_id'] ?>"
                                    data-profile-ids="<?= htmlspecialchars($u['profile_ids'] ?? '') ?>"
                                    data-profile-labels="<?= htmlspecialchars($u['profile_labels'] ?? '') ?>">
                                <?= htmlspecialchars($u['user_username']) ?>
                                (<?= htmlspecialchars($u['user_email']) ?>)
                                <?= !empty($u['profile_labels']) ? ' — ' . htmlspecialchars($u['profile_labels']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="profile_id[]" class="member-profile-select" required>
                        <option value="">-- Select Profile --</option>
                        <?php foreach ($activeProfiles as $p): ?>
                            <option value="<?= (int) $p['profile_id'] ?>">
                                <?= htmlspecialchars($p['profile_label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
            </template>

            <script>
                function syncProfileForRow(userSelect) {
                    var row = userSelect.closest('.member-row');
                    var profileSelect = row.querySelector('.member-profile-select');
                    var option = userSelect.options[userSelect.selectedIndex];

                    var idsAttr = option ? (option.getAttribute('data-profile-ids') || '') : '';
                    var ids = idsAttr.split(',').filter(Boolean);

                    profileSelect.disabled = false;

                    if (ids.length > 0) {
                        profileSelect.value = ids[0];
                        if (ids.length === 1) {
                            profileSelect.disabled = true;
                        }
                    } else {
                        profileSelect.value = '';
                    }
                }

                document.getElementById('members').addEventListener('change', function (e) {
                    if (e.target.classList.contains('member-user-select')) {
                        syncProfileForRow(e.target);
                    }
                });

                document.getElementById('add-member').addEventListener('click', function () {
                    var tpl = document.getElementById('member-row-template');
                    var node = tpl.content.cloneNode(true);
                    document.getElementById('members').appendChild(node);
                });
            </script>

        <?php endif; ?>

    <?php else: ?>

        <?php if (empty($projects)): ?>

            <p>No projects yet.</p>

        <?php else: ?>

            <table border="1" cellpadding="8">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Description</th>
                        <th>Status</th>
                        <th>Members</th>
                        <th>Systems</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($projects as $p): ?>
                        <tr>
                            <td>
                                <a href="project-view.php?project_id=<?= (int) $p['project_id'] ?>">
                                    <?= htmlspecialchars($p['project_name']) ?>
                                </a>
                            </td>
                            <td><?= htmlspecialchars($p['project_description'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($p['project_status']) ?></td>
                            <td><?= (int) $p['member_count'] ?></td>
                            <td>
                                <a href="systems.php?project_id=<?= (int) $p['project_id'] ?>">Manage Systems</a>
                            </td>
                            <td><?= htmlspecialchars($p['project_created_at']) ?></td>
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