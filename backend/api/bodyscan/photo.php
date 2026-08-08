<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
$uid = require_auth();

// Usage: GET photo.php?scan_id=123&which=front   (or which=side)
$scanId = isset($_GET['scan_id']) ? (int)$_GET['scan_id'] : 0;
$which  = $_GET['which'] ?? 'front';

if (!$scanId || !in_array($which, ['front', 'side'], true)) {
    http_response_code(400);
    echo json_encode(["error" => "scan_id and which=front|side are required"]);
    exit;
}

$column = $which === 'front' ? 'photo_front_path' : 'photo_side_path';

$stmt = $pdo->prepare("
    SELECT $column AS path FROM body_scans WHERE id = ? AND user_id = ?
");
$stmt->execute([$scanId, $uid]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row || !$row['path']) {
    http_response_code(404);
    echo json_encode(["error" => "Photo not found"]);
    exit;
}

$uploadsRoot = realpath(__DIR__ . '/../../uploads/body_scans/');
$fullPath = realpath($uploadsRoot . '/' . $row['path']);

// Path traversal guard — resolved path must stay inside uploads/body_scans
if (!$fullPath || strpos($fullPath, $uploadsRoot) !== 0 || !file_exists($fullPath)) {
    http_response_code(404);
    echo json_encode(["error" => "Photo file missing"]);
    exit;
}

$mime = mime_content_type($fullPath);
header("Content-Type: $mime");
header("Content-Length: " . filesize($fullPath));
header("Cache-Control: private, max-age=3600");
readfile($fullPath);
exit;
