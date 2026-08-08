<?php
/**
 * gif_review.php
 * ------------------------------------------------------------
 * A simple manual review/override tool. Lists every exercise with
 * its current matched GIF and confidence score. For any row you're
 * not happy with, search the dataset directly and pick the correct
 * GIF with one click — no manual SQL needed.
 *
 * Place at: backend/scripts/gif_review.php
 * Open at:  http://localhost/backend/scripts/gif_review.php
 * ------------------------------------------------------------
 */

require_once __DIR__ . '/../api/config/db.php';

const DATASET_JSON_URL = 'https://raw.githubusercontent.com/hasaneyldrm/exercises-dataset/main/data/exercises.json';
const DATASET_BASE_URL = 'https://raw.githubusercontent.com/hasaneyldrm/exercises-dataset/main/';
const CACHE_FILE = __DIR__ . '/dataset_cache.json';

function loadDataset(): array {
    // Cache locally for a week so repeated searches don't re-download 15MB every time
    if (file_exists(CACHE_FILE) && (time() - filemtime(CACHE_FILE)) < 7 * 86400) {
        return json_decode(file_get_contents(CACHE_FILE), true) ?? [];
    }
    $ch = curl_init(DATASET_JSON_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
    $response = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($response, true) ?? [];
    file_put_contents(CACHE_FILE, json_encode($data));
    return $data;
}

// ── Handle "apply this GIF" submission (from dataset search) ────────────────
if (isset($_POST['exercise_id'], $_POST['gif_path'])) {
    $gifUrl = DATASET_BASE_URL . $_POST['gif_path'];
    $pdo->prepare("UPDATE exercises SET gif_url = ?, gif_match_score = 100 WHERE id = ?")
        ->execute([$gifUrl, (int)$_POST['exercise_id']]);
    header('Location: gif_review.php?fixed=' . (int)$_POST['exercise_id']);
    exit;
}

// ── Handle "save external URL" submission (paste your own link) ─────────────
if (isset($_POST['exercise_id'], $_POST['external_url']) && $_POST['external_url'] !== '') {
    $url = trim($_POST['external_url']);

    if (!preg_match('#^https?://#i', $url)) {
        header('Location: gif_review.php?error=' . urlencode('URL must start with http:// or https://'));
        exit;
    }

    $pdo->prepare("UPDATE exercises SET gif_url = ?, gif_match_score = 100 WHERE id = ?")
        ->execute([$url, (int)$_POST['exercise_id']]);
    header('Location: gif_review.php?fixed=' . (int)$_POST['exercise_id']);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
echo "<!DOCTYPE html><html><head><style>
body { font-family: sans-serif; margin: 20px; }
table { border-collapse: collapse; width: 100%; margin-bottom: 30px; }
td, th { border: 1px solid #ccc; padding: 8px; font-size: 13px; vertical-align: top; }
th { background: #333; color: #fff; }
img { max-width: 70px; }
.low { background: #f8d7da; }
.mid { background: #fff3cd; }
.high { background: #d4edda; }
.search-box { padding: 8px; width: 300px; }
.results { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 10px; }
.result-card { border: 1px solid #ccc; padding: 8px; text-align: center; width: 120px; }
.result-card img { width: 100px; }
.result-card button { margin-top: 6px; width: 100%; cursor: pointer; }
</style></head><body>";

echo "<h2>🔍 GIF Review & Manual Fix Tool</h2>";

if (isset($_GET['fixed'])) {
    echo "<p style='color:green;font-weight:bold'>✅ Updated exercise #{$_GET['fixed']}</p>";
}
if (isset($_GET['error'])) {
    echo "<p style='color:red;font-weight:bold'>❌ " . htmlspecialchars($_GET['error']) . "</p>";
}

// ── Search mode ───────────────────────────────────────────────────────────
if (!empty($_GET['search'])) {
    $query = trim($_GET['search']);
    $forId = (int)($_GET['for_id'] ?? 0);
    $forName = $_GET['for_name'] ?? '';

    echo "<h3>Search results for \"" . htmlspecialchars($query) . "\"</h3>";
    echo "<p><a href='gif_review.php'>&larr; Back to full list</a></p>";

    // Also let them paste a URL directly from this page instead of searching
    echo "<div style='background:#f0f0f0;padding:12px;border-radius:6px;margin-bottom:16px;max-width:500px'>
            <b>Can't find a good match here? Paste a GIF/image URL from anywhere:</b>
            <form method='post' style='display:flex;gap:6px;margin-top:8px;align-items:center'>
                <input type='hidden' name='exercise_id' value='$forId'>
                <input type='url' name='external_url' id='ext_url_search' placeholder='https://...'
                       style='flex:1;padding:6px' required
                       oninput=\"
                           var img = document.getElementById('ext_preview_search');
                           var msg = document.getElementById('ext_msg_search');
                           if (this.value.trim() === '') {
                               img.style.display = 'none';
                               msg.textContent = '';
                               return;
                           }
                           img.style.display = 'inline-block';
                           msg.textContent = 'loading...';
                           msg.style.color = '#888';
                           img.src = this.value;
                       \">
                <img id='ext_preview_search' style='display:none;width:60px;height:60px;object-fit:cover;border:1px solid #999'
                     onload=\"document.getElementById('ext_msg_search').textContent='✅ loads OK'; document.getElementById('ext_msg_search').style.color='green';\"
                     onerror=\"document.getElementById('ext_msg_search').textContent='❌ image failed to load'; document.getElementById('ext_msg_search').style.color='red';\">
                <button type='submit'>Save for $forName</button>
            </form>
            <div id='ext_msg_search' style='font-size:12px;margin-top:4px'></div>
          </div>";

    $dataset = loadDataset();
    $matches = array_filter($dataset, function ($ex) use ($query) {
        return stripos($ex['name'] ?? '', $query) !== false;
    });

    echo "<div class='results'>";
    $count = 0;
    foreach ($matches as $ex) {
        if ($count++ >= 40) break; // cap results shown
        $gifUrl = DATASET_BASE_URL . $ex['gif_url'];
        echo "<div class='result-card'>
                <img src='$gifUrl' loading='lazy'>
                <div>{$ex['name']}</div>
                <form method='post'>
                    <input type='hidden' name='exercise_id' value='$forId'>
                    <input type='hidden' name='gif_path' value='" . htmlspecialchars($ex['gif_url']) . "'>
                    <button type='submit'>Use this for<br>$forName</button>
                </form>
              </div>";
    }
    echo "</div>";
    if ($count === 0) echo "<p>No results found. Try a different search term.</p>";
    exit;
}

// ── Default: list all exercises ──────────────────────────────────────────
$exercises = $pdo->query("
    SELECT id, name, muscle_group, equipment, gif_url, gif_match_score
    FROM exercises ORDER BY gif_match_score ASC
")->fetchAll(PDO::FETCH_ASSOC);

echo "<p>" . count($exercises) . " exercises. Sorted by confidence (lowest first — review these).</p>";
echo "<table><tr><th>Name</th><th>Muscle/Equipment</th><th>Score</th><th>Current GIF</th><th>Fix</th></tr>";

foreach ($exercises as $ex) {
    $score = $ex['gif_match_score'];
    $rowClass = $score === null ? 'low' : ($score >= 60 ? 'high' : ($score >= 35 ? 'mid' : 'low'));
    echo "<tr class='$rowClass'>
            <td>{$ex['name']}</td>
            <td>{$ex['muscle_group']} / {$ex['equipment']}</td>
            <td>" . ($score ?? '—') . "%</td>
            <td>" . ($ex['gif_url'] ? "<img src='{$ex['gif_url']}'>" : 'none') . "</td>
            <td>
                <form method='get' style='display:flex;gap:4px;margin-bottom:6px'>
                    <input type='hidden' name='for_id' value='{$ex['id']}'>
                    <input type='hidden' name='for_name' value='" . htmlspecialchars($ex['name']) . "'>
                    <input class='search-box' style='width:140px' name='search'
                           placeholder='search dataset...'>
                    <button type='submit'>Search</button>
                </form>
                <form method='post' style='display:flex;gap:4px;align-items:center'>
                    <input type='hidden' name='exercise_id' value='{$ex['id']}'>
                    <input type='url' name='external_url' id='ext_url_{$ex['id']}'
                           style='width:140px;font-size:12px'
                           placeholder='or paste GIF URL...'
                           oninput=\"
                               var img = document.getElementById('ext_preview_{$ex['id']}');
                               var msg = document.getElementById('ext_msg_{$ex['id']}');
                               if (this.value.trim() === '') {
                                   img.style.display = 'none';
                                   msg.textContent = '';
                                   return;
                               }
                               img.style.display = 'inline-block';
                               msg.textContent = 'loading...';
                               msg.style.color = '#888';
                               img.src = this.value;
                           \">
                    <img id='ext_preview_{$ex['id']}' style='display:none;width:50px;height:50px;object-fit:cover;border:1px solid #999'
                         onload=\"document.getElementById('ext_msg_{$ex['id']}').textContent='✅ loads OK'; document.getElementById('ext_msg_{$ex['id']}').style.color='green';\"
                         onerror=\"document.getElementById('ext_msg_{$ex['id']}').textContent='❌ image failed to load'; document.getElementById('ext_msg_{$ex['id']}').style.color='red';\">
                    <button type='submit'>Save</button>
                </form>
                <div id='ext_msg_{$ex['id']}' style='font-size:11px;margin-top:2px'></div>
            </td>
          </tr>";
}
echo "</table></body></html>";