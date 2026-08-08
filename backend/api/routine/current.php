<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
$uid = require_auth();

// Find the latest routine (active or completed)
$stmt = $pdo->prepare("
    SELECT * FROM routines
    WHERE user_id = ?
    ORDER BY id DESC
    LIMIT 1
");
$stmt->execute([$uid]);
$routine = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$routine) {
    echo json_encode(["days" => [], "status" => "none"]);
    exit;
}

// Fetch all days for this routine
$ds = $pdo->prepare("
    SELECT * FROM routine_days
    WHERE routine_id = ?
    ORDER BY day_of_week ASC
");
$ds->execute([$routine['id']]);
$days = $ds->fetchAll(PDO::FETCH_ASSOC);

// Fetch exercises for each day — LEFT JOIN to itself finds the paired
// superset exercise's name (same routine_day + same superset_group,
// different row) so the UI can say "Superset with: X" instead of a
// generic label.
$exStmt = $pdo->prepare("
    SELECT re.id, re.sets, re.reps, re.is_completed,
           re.technique, re.superset_group,
           e.name, e.muscle_group, e.equipment, e.gif_url,
           partner_e.name AS superset_partner_name
    FROM routine_exercises re
    JOIN exercises e ON e.id = re.exercise_id
    LEFT JOIN routine_exercises partner_re
           ON partner_re.routine_day_id = re.routine_day_id
          AND partner_re.superset_group = re.superset_group
          AND partner_re.id != re.id
          AND re.superset_group IS NOT NULL
    LEFT JOIN exercises partner_e ON partner_e.id = partner_re.exercise_id
    WHERE re.routine_day_id = ?
");

foreach ($days as &$day) {
    $exStmt->execute([$day['id']]);
    $day['exercises'] = $exStmt->fetchAll(PDO::FETCH_ASSOC);
}

echo json_encode([
    "id"          => $routine['id'],
    "week_number" => $routine['week_number'],
    "status"      => $routine['status'],
    "start_date"  => $routine['start_date'],
    "days"        => $days,
]);