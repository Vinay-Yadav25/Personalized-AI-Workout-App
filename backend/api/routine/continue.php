<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/workout_scheme.php';
$uid = require_auth();

$action = $_GET['action'] ?? 'continue';

if ($action === 'continue') {
    // Get the routine BEFORE updating, so we know the new week number
    $find = $pdo->prepare("
        SELECT id, week_number FROM routines
        WHERE user_id = ? ORDER BY id DESC LIMIT 1
    ");
    $find->execute([$uid]);
    $routine = $find->fetch(PDO::FETCH_ASSOC);

    if (!$routine) {
        http_response_code(400);
        echo json_encode(["error" => "No routine to continue"]);
        exit;
    }

    $newWeekNumber = $routine['week_number'] + 1;

    // Advance week + reset dates to this Monday (keeps Sunday = rest day)
    $pdo->prepare("
        UPDATE routines
        SET status      = 'active',
            week_number = ?,
            start_date  = DATE_SUB(
                              CURDATE(),
                              INTERVAL (DAYOFWEEK(CURDATE()) + 5) % 7 DAY
                          )
        WHERE id = ?
    ")->execute([$newWeekNumber, $routine['id']]);

    // Reset all checkboxes
    $pdo->prepare("
        UPDATE routine_exercises re
        JOIN routine_days rd ON rd.id = re.routine_day_id
        SET re.is_completed = 0
        WHERE rd.routine_id = ?
    ")->execute([$routine['id']]);

    // Recalculate sets/reps/technique/superset_group for the NEW week's
    // mesocycle block + phase, using the SAME logic generate.php uses —
    // this is what makes week 9 genuinely harder than week 1, not just
    // a repeat of the same 4-week cycle forever.
    $p = $pdo->prepare("SELECT * FROM user_profiles WHERE user_id = ?");
    $p->execute([$uid]);
    $profile = $p->fetch(PDO::FETCH_ASSOC);

    assignExerciseSchemes(
        $pdo,
        $routine['id'],
        $profile['experience'] ?? 'beginner',
        $profile['goal'] ?? 'build_muscle',
        $newWeekNumber
    );

    echo json_encode(["mode" => "continued", "week_number" => $newWeekNumber]);
} else {
    include __DIR__ . '/generate.php';
}