<?php

function seedDefaultProjectSystems(PDO $pdo, int $projectId): void
{
    $defaults = [
        ['plumbing',   'Plumbing'],
        ['electrical', 'Electrical'],
        ['hvac',       'AC / HVAC'],
        ['fire',       'Fire Protection'],
    ];

    $stmt = $pdo->prepare("
        INSERT IGNORE INTO project_systems (project_id, system_key, system_label)
        VALUES (?, ?, ?)
    ");

    foreach ($defaults as $d) {
        $stmt->execute([$projectId, $d[0], $d[1]]);
    }
}

function getProjectSystems(PDO $pdo, int $projectId, bool $activeOnly = true): array
{
    $sql = "
        SELECT system_id, project_id, system_key, system_label, system_is_active
        FROM project_systems
        WHERE project_id = ?
    ";

    if ($activeOnly) {
        $sql .= " AND system_is_active = 1";
    }

    $sql .= " ORDER BY system_label ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$projectId]);

    return $stmt->fetchAll();
}

function getProjectIssueCountsBySystem(PDO $pdo, int $projectId): array
{
    $stmt = $pdo->prepare("
        SELECT
            system_id,
            system_key,
            system_label,
            0 AS issue_count
        FROM project_systems
        WHERE project_id = ?
          AND system_is_active = 1
        ORDER BY system_label ASC
    ");
    $stmt->execute([$projectId]);

    return $stmt->fetchAll();
}