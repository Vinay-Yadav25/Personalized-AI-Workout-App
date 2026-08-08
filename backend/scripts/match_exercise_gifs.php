<?php
/**
 * match_exercise_gifs_free.php
 * ------------------------------------------------------------
 * ONE-TIME SCRIPT — no API key, no RapidAPI account, no rate limits.
 *
 * Uses an open, publicly-hosted exercise dataset on GitHub
 * (hasaneyldrm/exercises-dataset) which includes real animated GIFs
 * stored directly in the repo — served forever via GitHub's raw CDN.
 *
 * SETUP:
 *  1. Place this file at: backend/scripts/match_exercise_gifs_free.php
 *  2. Open in browser: http://localhost/backend/scripts/match_exercise_gifs_free.php
 *  3. That's it — no key to paste, no account to create.
 *
 * ATTRIBUTION NOTE:
 *  This dataset's media is credited "© Gym visual, used with permission"
 *  by its maintainer for educational/research use. It's the best free
 *  option available, but if you ever plan to commercially publish this
 *  app, review the dataset's NOTICE.md yourself:
 *  https://github.com/hasaneyldrm/exercises-dataset/blob/main/NOTICE.md
 * ------------------------------------------------------------
 */

require_once __DIR__ . '/../api/config/db.php';

const MIN_CONFIDENCE = 35; // % — lower than before since Jaccard word-overlap
                            // scores run lower than character similarity did;
                            // equipment/muscle bonuses now do more of the work
                            // of confirming a genuinely good match.

const DATASET_JSON_URL = 'https://raw.githubusercontent.com/hasaneyldrm/exercises-dataset/main/data/exercises.json';
const DATASET_BASE_URL = 'https://raw.githubusercontent.com/hasaneyldrm/exercises-dataset/main/';

// FIX: character-level similarity (similar_text) was fooled by shared
// LETTERS between unrelated exercises — "Kettlebell Snatch" scored 79%
// against "kettlebell plyo push-up" purely because both contain
// "kettlebell" and are similar length, despite being completely
// different movements. Two changes fix this:
//
// 1. A hard keyword filter: a candidate is only even considered if it
//    shares an actual MOVEMENT word (squat, press, curl, row, snatch,
//    thruster, etc.) with your exercise name. No shared movement word
//    = not a candidate at all, regardless of other similarity.
//
// 2. Word-level (token) Jaccard similarity instead of character-level —
//    measures how many actual WORDS overlap, not how many letters happen
//    to overlap.
$MOVEMENT_KEYWORDS = [
    'squat', 'press', 'curl', 'row', 'swing', 'snatch', 'thruster', 'pullover',
    'fly', 'pushup', 'pullup', 'push', 'pull', 'lunge', 'deadlift', 'clean',
    'jerk', 'dip', 'raise', 'extension', 'crunch', 'plank', 'bridge', 'twist',
    'kickback', 'shrug', 'pulldown', 'pushdown', 'march', 'climb', 'jump',
    'burpee', 'walk', 'run', 'sprint', 'step', 'stretch', 'hold', 'slam',
    'erg', 'bike', 'sled', 'drag', 'carry', 'situp',
];

// FIX: different naming conventions ("OHP" vs "Overhead Press", "Push Up"
// vs "push-up" vs "pushup", "RDL" vs "Romanian Deadlift") were causing the
// movement-keyword filter to miss otherwise-good matches. Normalize both
// names to a common form before comparing.
function normalizeName(string $name): string {
    $name = strtolower($name);
    $replacements = [
        '/\bsit[\s\-]?up(s)?\b/'   => 'situp',
        '/\bpush[\s\-]?up(s)?\b/' => 'pushup',
        '/\bpull[\s\-]?up(s)?\b/' => 'pullup',
        '/\bchin[\s\-]?up(s)?\b/' => 'pullup',
        '/\bohp\b/'               => 'overhead press',
        '/\brdl\b/'               => 'romanian deadlift',
        '/\bbb\b/'                => 'barbell',
        '/\bdb\b/'                => 'dumbbell',
        '/\bkb\b/'                => 'kettlebell',
    ];
    foreach ($replacements as $pattern => $replacement) {
        $name = preg_replace($pattern, $replacement, $name);
    }
    return $name;
}

function sharesMovementKeyword(string $nameA, string $nameB, array $keywords): bool {
    $a = normalizeName($nameA);
    $b = normalizeName($nameB);
    foreach ($keywords as $kw) {
        if (strpos($a, $kw) !== false && strpos($b, $kw) !== false) {
            return true;
        }
    }
    return false;
}

function tokenize(string $name): array {
    $name = normalizeName($name);
    $name = preg_replace('/[^a-z0-9\s]/', ' ', $name); // strip punctuation/parens
    $tokens = preg_split('/\s+/', trim($name));
    $stop = ['the', 'a', 'an', 'with', 'to', 'variation', 'light', 'heavy'];
    return array_values(array_diff($tokens, $stop));
}

function jaccardSimilarity(array $a, array $b): float {
    if (empty($a) || empty($b)) return 0;
    $intersect = count(array_intersect($a, $b));
    $union     = count(array_unique(array_merge($a, $b)));
    return $union > 0 ? ($intersect / $union) * 100 : 0;
}

// Map your muscle_group values to this dataset's "target"/"body_part" vocabulary
$muscleGroupMap = [
    'Chest'     => ['pectorals'],
    'Back'      => ['lats', 'upper back', 'traps', 'spine'],
    'Legs'      => ['quads', 'hamstrings', 'glutes', 'calves', 'adductors', 'abductors'],
    'Shoulders' => ['delts'],
    'Arms'      => ['biceps', 'triceps', 'forearms'],
    'Triceps'   => ['triceps'],
    'Biceps'    => ['biceps'],
    'Core'      => ['abs'],
    'Cardio'    => ['cardiovascular system'],
    'FullBody'  => ['cardiovascular system', 'quads', 'pectorals', 'lats'],
];

// Map your equipment values to this dataset's equipment vocabulary
$equipmentMap = [
    'Bodyweight'      => ['body weight', 'assisted'],
    'Barbell'         => ['barbell', 'ez barbell', 'olympic barbell', 'trap bar', 'smith machine'],
    'Dumbbell'        => ['dumbbell'],
    'Cable'           => ['cable'],
    'Machine'         => ['leverage machine', 'sled machine', 'smith machine', 'stepmill machine'],
    'Resistance Band' => ['band', 'resistance band'],
    'Kettlebell'      => ['kettlebell'],
    'TRX'             => ['band'],
];

function fetchDataset(): array {
    $ch = curl_init(DATASET_JSON_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0'); // GitHub raw sometimes wants a UA
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        die("❌ Failed to fetch dataset. HTTP $httpCode.");
    }
    $data = json_decode($response, true);
    if (!is_array($data)) {
        die("❌ Dataset did not parse as JSON.");
    }
    return $data;
}

// ── Main ──────────────────────────────────────────────────────────────────────
header('Content-Type: text/html; charset=utf-8');
echo "<h2>🔍 Exercise GIF Matcher (Free — No API Key)</h2>";

echo "<p>Fetching open exercise dataset from GitHub (one-time request, ~15MB)...</p>";
flush();

$dataset = fetchDataset();
echo "<p>✅ Loaded " . count($dataset) . " exercises with real GIFs.</p>";

// Load your local exercises
$local = $pdo->query("SELECT id, name, muscle_group, equipment FROM exercises")
              ->fetchAll(PDO::FETCH_ASSOC);
echo "<p>Matching against your " . count($local) . " exercises...</p><hr>";

echo "<table border='1' cellpadding='6' style='border-collapse:collapse;font-family:monospace;font-size:13px'>
<tr style='background:#333;color:#fff'>
  <th>Your Exercise</th><th>Matched To</th><th>Confidence</th><th>GIF</th>
</tr>";

$updated = 0;
$skipped = 0;

foreach ($local as $ex) {
    $bestScore = 0;
    $bestMatch = null;

    $allowedTargets   = $muscleGroupMap[$ex['muscle_group']] ?? [];
    $allowedEquipment = $equipmentMap[$ex['equipment']] ?? [];

    foreach ($dataset as $candidate) {
        // HARD FILTER: skip this candidate entirely unless it shares an
        // actual movement word with your exercise. This is what stops
        // "Kettlebell Snatch" from matching "kettlebell plyo push-up" —
        // they share the equipment word but no movement word.
        if (!sharesMovementKeyword($ex['name'], $candidate['name'] ?? '', $MOVEMENT_KEYWORDS)) {
            continue;
        }

        $nameScore = jaccardSimilarity(tokenize($ex['name']), tokenize($candidate['name'] ?? ''));

        $equipmentBonus = in_array(strtolower($candidate['equipment'] ?? ''), $allowedEquipment) ? 25 : 0;
        $muscleBonus    = in_array(strtolower($candidate['target'] ?? ''), $allowedTargets)
                       || in_array(strtolower($candidate['body_part'] ?? ''), $allowedTargets)
                          ? 15 : 0;

        $totalScore = ($nameScore * 0.6) + $equipmentBonus + $muscleBonus;

        if ($totalScore > $bestScore) {
            $bestScore = $totalScore;
            $bestMatch = $candidate;
        }
    }

    $confidence = round($bestScore, 1);
    $rowColor = $confidence >= 60 ? '#d4edda' : ($confidence >= MIN_CONFIDENCE ? '#fff3cd' : '#f8d7da');
    $gifUrl   = $bestMatch ? DATASET_BASE_URL . $bestMatch['gif_url'] : null;

    echo "<tr style='background:$rowColor'>
            <td>{$ex['name']}</td>
            <td>" . ($bestMatch['name'] ?? '—') . "</td>
            <td>{$confidence}%</td>
            <td>" . ($gifUrl ? "<img src='$gifUrl' width='60'>" : '—') . "</td>
          </tr>";

    if ($bestMatch && $confidence >= MIN_CONFIDENCE) {
        $pdo->prepare("
            UPDATE exercises SET gif_url = ?, gif_match_score = ? WHERE id = ?
        ")->execute([$gifUrl, (int)$confidence, $ex['id']]);
        $updated++;
    } else {
        $skipped++;
    }
}

echo "</table><hr>";
echo "<h3>✅ Done — $updated matched, $skipped skipped (below " . MIN_CONFIDENCE . "% threshold)</h3>";
echo "<p><b>Review rows highlighted in red/yellow above.</b> To manually fix a bad match, run:</p>";
echo "<pre>UPDATE exercises SET gif_url = 'CORRECT_URL_HERE' WHERE name = 'Exercise Name';</pre>";
echo "<p style='color:#666'>GIFs are served directly from GitHub's raw CDN — no ongoing dependency on any paid API.</p>";