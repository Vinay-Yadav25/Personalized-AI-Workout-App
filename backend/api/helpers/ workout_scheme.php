<?php
/**
 * workout_scheme.php — shared exercise selection + periodization +
 * progressive overload logic. Used by generate.php and continue.php.
 */

// ── Movement type detection ───────────────────────────────────────────────────
function isTimeBased(array $ex): bool {
    if (($ex['muscle_group'] ?? '') === 'Cardio') return true;
    foreach (['Plank', 'Hold', 'Wall Sit', 'Dead Hang', 'L-Sit'] as $kw) {
        if (stripos($ex['name'] ?? '', $kw) !== false) return true;
    }
    return false;
}

// ── Duplicate-movement detection ──────────────────────────────────────────────
// Prevents selecting two exercises that are the same movement under
// different names — e.g. "Arnold Press" and "Dumbbell Arnold Press".
const EQUIPMENT_PREFIX_WORDS = [
    'dumbbell', 'barbell', 'cable', 'band', 'resistance band', 'kettlebell',
    'machine', 'bodyweight', 'ez barbell', 'trx', 'smith',
];

function isRedundantDuplicate(array $a, array $b): bool {
    $an = strtolower(trim($a['name']));
    $bn = strtolower(trim($b['name']));
    if ($an === $bn) return true;
    foreach (EQUIPMENT_PREFIX_WORDS as $prefix) {
        if ($an === strtolower($prefix . ' ' . $b['name'])) return true;
        if ($bn === strtolower($prefix . ' ' . $a['name'])) return true;
    }
    return false;
}

// ── Exercise count per day ─────────────────────────────────────────────────────
// 1 muscle group  (e.g. "Chest")          → 6 exercises
// 2 muscle groups (e.g. "Chest+Triceps")  → 8 exercises, split evenly
function exerciseCountForGroups(int $numGroups): int {
    return $numGroups >= 2 ? 8 : 6;
}

/**
 * Fetch exercises for a single muscle group with a 3-tier fallback chain:
 *  Tier 1 — full filters (equipment + difficulty)
 *  Tier 2 — drop equipment filter (small home exercise pool)
 *  Tier 3 — drop difficulty too (guarantees exercises exist)
 */
function fetchGroupExercises(
    PDO $pdo, string $group, string $difficulty,
    string $equipmentFilter, string $equipmentOrder,
    string $goalOrder, string $typeOrder,
    int $seed, int $limit, array $excludeIds = []
): array {
    if ($limit <= 0) return [];

    $excludeSql = '';
    if (!empty($excludeIds)) {
        $idPh = implode(',', array_fill(0, count($excludeIds), '?'));
        $excludeSql = "AND e.id NOT IN ($idPh)";
    }

    $sql = "SELECT * FROM exercises e
            WHERE e.muscle_group = ? AND e.difficulty = ?
                  $equipmentFilter $excludeSql
            ORDER BY $typeOrder $goalOrder $equipmentOrder (e.id + ?) % 7, RAND()
            LIMIT $limit";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$group, $difficulty], $excludeIds, [$seed]));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) >= $limit) return $rows;

    $gotIds = array_merge($excludeIds, array_column($rows, 'id'));
    $excludeSql2 = '';
    if (!empty($gotIds)) {
        $idPh = implode(',', array_fill(0, count($gotIds), '?'));
        $excludeSql2 = "AND e.id NOT IN ($idPh)";
    }
    $sql2 = "SELECT * FROM exercises e
             WHERE e.muscle_group = ? AND e.difficulty = ? $excludeSql2
             ORDER BY $typeOrder $goalOrder $equipmentOrder (e.id + ?) % 7, RAND()
             LIMIT " . ($limit - count($rows));
    $stmt2 = $pdo->prepare($sql2);
    $stmt2->execute(array_merge([$group, $difficulty], $gotIds, [$seed]));
    $rows = array_merge($rows, $stmt2->fetchAll(PDO::FETCH_ASSOC));
    if (count($rows) >= $limit) return $rows;

    $gotIds = array_merge($excludeIds, array_column($rows, 'id'));
    $excludeSql3 = '';
    if (!empty($gotIds)) {
        $idPh = implode(',', array_fill(0, count($gotIds), '?'));
        $excludeSql3 = "AND e.id NOT IN ($idPh)";
    }
    $sql3 = "SELECT * FROM exercises e
             WHERE e.muscle_group = ? $equipmentFilter $excludeSql3
             ORDER BY $typeOrder $goalOrder $equipmentOrder RAND()
             LIMIT " . ($limit - count($rows));
    $stmt3 = $pdo->prepare($sql3);
    $stmt3->execute(array_merge([$group], $gotIds));
    $rows = array_merge($rows, $stmt3->fetchAll(PDO::FETCH_ASSOC));

    return $rows;
}

/**
 * Fetch a balanced set of exercises across 1-2 muscle groups, skipping
 * any candidate that is a redundant duplicate movement of one already
 * selected (e.g. won't pick both "Arnold Press" and "Dumbbell Arnold
 * Press" for the same day).
 */
function fetchBalancedExercises(
    PDO $pdo, array $groups, string $difficulty,
    string $equipmentFilter, string $equipmentOrder,
    string $goalOrder, string $typeOrder,
    int $seed, int $totalLimit
): array {
    $numGroups = count($groups);
    $base      = intdiv($totalLimit, $numGroups);
    $remainder = $totalLimit % $numGroups;

    $result  = [];
    $usedIds = [];

    foreach ($groups as $i => $group) {
        $limitForGroup = $base + ($i < $remainder ? 1 : 0);

        // Over-fetch a small buffer so there's room to skip duplicates
        $rows = fetchGroupExercises(
            $pdo, $group, $difficulty, $equipmentFilter, $equipmentOrder,
            $goalOrder, $typeOrder, $seed, $limitForGroup + 4, $usedIds
        );

        $addedForGroup = 0;
        foreach ($rows as $r) {
            if ($addedForGroup >= $limitForGroup) break;

            $isDuplicate = false;
            foreach ($result as $existing) {
                if (isRedundantDuplicate($r, $existing)) { $isDuplicate = true; break; }
            }
            if ($isDuplicate) continue;

            $result[]  = $r;
            $usedIds[] = $r['id'];
            $addedForGroup++;
        }
    }

    if (count($result) < $totalLimit) {
        $needed       = $totalLimit - count($result);
        $placeholders = implode(',', array_fill(0, $numGroups, '?'));
        $excludeSql   = '';
        $params       = $groups;
        if (!empty($usedIds)) {
            $idPh = implode(',', array_fill(0, count($usedIds), '?'));
            $excludeSql = "AND e.id NOT IN ($idPh)";
            $params = array_merge($params, $usedIds);
        }
        $sql = "SELECT * FROM exercises e
                WHERE e.muscle_group IN ($placeholders) $excludeSql
                ORDER BY $typeOrder $goalOrder $equipmentOrder RAND()
                LIMIT " . ($needed + 4);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (count($result) >= $totalLimit) break;
            $isDuplicate = false;
            foreach ($result as $existing) {
                if (isRedundantDuplicate($r, $existing)) { $isDuplicate = true; break; }
            }
            if ($isDuplicate) continue;
            $result[] = $r;
        }
    }

    return $result;
}

// ── Base sets per goal (starting point BEFORE long-term progression adds more) ──
// Reps are NO LONGER goal-driven — compound is always 8-10, isolation is
// always 12-15, regardless of goal.
function goalBaseConfig(string $goal): array {
    $config = [
        'build_muscle' => ['sets' => 4],
        'lose_fat'     => ['sets' => 3],
        'maintain'     => ['sets' => 3],
    ];
    return $config[$goal] ?? $config['build_muscle'];
}

// ── Short-term (4-week) phase — micro-variation within one mesocycle block ────
function weekPhase(int $weekNumber): int {
    $phase = $weekNumber % 4;
    return $phase === 0 ? 4 : $phase;
}

// ── Long-term progression — which 4-week BLOCK are we in? ─────────────────────
function mesocycleBlock(int $weekNumber): int {
    return (int)ceil($weekNumber / 4);
}

/**
 * How aggressively training gets harder block-over-block, and when
 * dropsets/supersets unlock, tuned per experience level.
 */
function experienceProgressionConfig(string $experience, int $block): array {
    $config = [
        'beginner' => [
            'setsDivisor' => 2, 'maxExtraSets' => 2,
            'dropsetFromBlock' => 3, 'supersetFromBlock' => 4,
        ],
        'intermediate' => [
            'setsDivisor' => 1, 'maxExtraSets' => 3,
            'dropsetFromBlock' => 2, 'supersetFromBlock' => 3,
        ],
        'advanced' => [
            'setsDivisor' => 1, 'maxExtraSets' => 4,
            'dropsetFromBlock' => 1, 'supersetFromBlock' => 2,
        ],
    ];
    $c = $config[$experience] ?? $config['beginner'];
    $extraSets = min($c['maxExtraSets'], intdiv(max(0, $block - 1), $c['setsDivisor']));

    return [
        'extraSets'      => $extraSets,
        'unlockDropset'  => $block >= $c['dropsetFromBlock'],
        'unlockSuperset' => $block >= $c['supersetFromBlock'],
    ];
}

/**
 * Build sets/reps for ONE exercise.
 *  - Compound:   fixed 8-10 rep range, slight taper across sets
 *  - Isolation:  fixed 12-15 rep range, straight sets
 *  - Time-based: seconds-based hold, scales gently with phase
 */
function buildScheme(bool $isCompound, bool $isTimeBased, int $baseSets, int $phase): array {
    // FIX: at later mesocycle blocks, base sets + progression extraSets could
    // stack up to 7-8 sets per exercise (e.g. build_muscle base=4 + advanced
    // max extra=4 = 8) — far too much volume for a single exercise. Cap the
    // final set count at 5 regardless of how much progression has accrued;
    // long-term overload should still show up via reps/technique, not by
    // letting set count run away unbounded.
    $maxSets = 5;
    $baseSets = min($baseSets, $maxSets);

    if ($isTimeBased) {
        $seconds = 20;
        $sets = $baseSets;
        if ($phase === 2) $seconds += 5;
        if ($phase === 3) $seconds += 10;
        if ($phase === 4) { $seconds = 15; $sets = max(2, $sets - 1); }
        $sets = min($sets, $maxSets);
        return [$sets, implode(',', array_fill(0, $sets, $seconds . 's'))];
    }

    if ($isCompound) {
        $sets = $baseSets;
        if ($phase === 4) $sets = max(2, $sets - 1);
        $sets = min($sets, $maxSets);

        $repsArr = [];
        for ($i = 0; $i < $sets; $i++) {
            $r = max(8, 10 - $i);
            if ($phase === 3) $r = max(8, $r - 1);
            $repsArr[] = $r;
        }
        return [$sets, implode(',', $repsArr)];
    }

    $sets = $baseSets;
    if ($phase === 4) $sets = max(2, $sets - 1);
    $sets = min($sets, $maxSets);
    $reps = 13;
    if ($phase === 2) $reps = 15;
    if ($phase === 3) $reps = 12;

    return [$sets, implode(',', array_fill(0, $sets, $reps))];
}

/**
 * Assigns sets/reps/technique/superset_group to EVERY exercise in a
 * routine based on the current week's block + phase + experience level.
 * Single source of truth used by both generate.php and continue.php.
 */
function assignExerciseSchemes(PDO $pdo, int $routineId, string $experience, string $goal, int $weekNumber): void {
    $gc    = goalBaseConfig($goal);
    $phase = weekPhase($weekNumber);
    $block = mesocycleBlock($weekNumber);
    $prog  = experienceProgressionConfig($experience, $block);

    $dayStmt = $pdo->prepare("SELECT id FROM routine_days WHERE routine_id = ?");
    $dayStmt->execute([$routineId]);
    $dayIds = $dayStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($dayIds as $dayId) {
        $exStmt = $pdo->prepare("
            SELECT re.id, e.name, e.muscle_group, e.exercise_type
            FROM routine_exercises re
            JOIN exercises e ON e.id = re.exercise_id
            WHERE re.routine_day_id = ?
            ORDER BY re.id ASC
        ");
        $exStmt->execute([$dayId]);
        $exercises = $exStmt->fetchAll(PDO::FETCH_ASSOC);

        $isolationIds = [];

        foreach ($exercises as $ex) {
            $isCompound = ($ex['exercise_type'] ?? 'isolation') === 'compound';
            $timeBased  = isTimeBased($ex);
            $baseSets   = $gc['sets'] + $prog['extraSets'];

            [$sets, $repsStr] = buildScheme($isCompound, $timeBased, $baseSets, $phase);

            $pdo->prepare("
                UPDATE routine_exercises
                SET sets = ?, reps = ?, technique = 'normal', superset_group = NULL
                WHERE id = ?
            ")->execute([$sets, $repsStr, $ex['id']]);

            if (!$isCompound && !$timeBased) {
                $isolationIds[] = $ex['id'];
            }
        }

        if ($prog['unlockDropset'] && !empty($isolationIds)) {
            $dropId = end($isolationIds);
            $pdo->prepare("UPDATE routine_exercises SET technique = 'dropset' WHERE id = ?")
                ->execute([$dropId]);
        }

        if ($prog['unlockSuperset'] && count($isolationIds) >= 2) {
            $groupId = $dayId;
            $pairA = $isolationIds[0];
            $pairB = $isolationIds[1];
            $pdo->prepare("
                UPDATE routine_exercises
                SET technique = 'superset', superset_group = ?
                WHERE id IN (?, ?)
            ")->execute([$groupId, $pairA, $pairB]);
        }
    }
}