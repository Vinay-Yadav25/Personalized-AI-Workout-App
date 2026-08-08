<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
require_once __DIR__ . '/../helpers/body_fat_calc.php';
$uid = require_auth();

// multipart/form-data: measurements come in as regular POST fields,
// photos (optional) come in as $_FILES. This mirrors how a Flutter
// MultipartRequest would send it.
$gender   = trim($_POST['gender']    ?? '');
$height   = isset($_POST['height_cm']) ? (float)$_POST['height_cm'] : 0;
$weight   = isset($_POST['weight_kg']) ? (float)$_POST['weight_kg'] : 0;
$neck     = isset($_POST['neck_cm'])   ? (float)$_POST['neck_cm']   : 0;
$waist    = isset($_POST['waist_cm'])  ? (float)$_POST['waist_cm']  : 0;
$hip      = isset($_POST['hip_cm']) && $_POST['hip_cm'] !== '' ? (float)$_POST['hip_cm'] : null;
$scanDate = trim($_POST['scan_date'] ?? date('Y-m-d'));

// ── Validation ──────────────────────────────────────────────────────────────
if (!in_array($gender, ['male', 'female'], true)) {
    http_response_code(400);
    echo json_encode(["error" => "gender must be 'male' or 'female'"]);
    exit;
}
if ($height <= 0 || $weight <= 0 || $neck <= 0 || $waist <= 0) {
    http_response_code(400);
    echo json_encode(["error" => "height_cm, weight_kg, neck_cm, and waist_cm must be positive numbers"]);
    exit;
}
if ($gender === 'female' && (!$hip || $hip <= 0)) {
    http_response_code(400);
    echo json_encode(["error" => "hip_cm is required for gender=female"]);
    exit;
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scanDate)) {
    http_response_code(400);
    echo json_encode(["error" => "scan_date must be in YYYY-MM-DD format"]);
    exit;
}

try {
    $bodyFatPercent = calculateBodyFatPercent($gender, $height, $neck, $waist, $hip);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(["error" => "Could not calculate body fat: " . $e->getMessage()]);
    exit;
}

// ── Photo handling (optional) ────────────────────────────────────────────────
// Stored OUTSIDE the public web root reference — the 'uploads' dir sits
// alongside api/, and is only ever reachable through photo.php, which
// checks JWT + ownership before streaming a file back. Never linked directly.
function storeScanPhoto(?array $file, int $uid): ?string {
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) return null;
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException("Photo upload failed (error code {$file['error']})");
    }

    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = mime_content_type($file['tmp_name']);
    if (!isset($allowed[$mime])) {
        throw new RuntimeException("Unsupported image type: $mime");
    }

    $maxBytes = 8 * 1024 * 1024; // 8 MB
    if ($file['size'] > $maxBytes) {
        throw new RuntimeException("Image too large (max 8MB)");
    }

    $userDir = __DIR__ . '/../../uploads/body_scans/' . $uid;
    if (!is_dir($userDir)) {
        mkdir($userDir, 0755, true);
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destPath = $userDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException("Failed to save uploaded image");
    }

    // Relative path stored in DB; photo.php resolves it against the uploads dir
    return $uid . '/' . $filename;
}

try {
    $photoFrontPath = storeScanPhoto($_FILES['photo_front'] ?? null, $uid);
    $photoSidePath  = storeScanPhoto($_FILES['photo_side']  ?? null, $uid);
} catch (RuntimeException $e) {
    http_response_code(400);
    echo json_encode(["error" => $e->getMessage()]);
    exit;
}

// ── Insert ──────────────────────────────────────────────────────────────────
$stmt = $pdo->prepare("
    INSERT INTO body_scans
        (user_id, scan_date, gender, height_cm, weight_kg, neck_cm, waist_cm, hip_cm,
         body_fat_percent, photo_front_path, photo_side_path)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");
$stmt->execute([
    $uid, $scanDate, $gender, $height, $weight, $neck, $waist, $hip,
    $bodyFatPercent, $photoFrontPath, $photoSidePath
]);

echo json_encode([
    "success"           => true,
    "scan_id"           => $pdo->lastInsertId(),
    "body_fat_percent"  => $bodyFatPercent,
]);
