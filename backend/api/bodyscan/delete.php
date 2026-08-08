<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
$uid = require_auth();

$data = json_decode(file_get_contents("php://input"), true);
$scanId = isset($data['scan_id']) ? (int)$data['scan_id'] : 0;

if (!$scanId) {
    http_response_code(400);
    echo json_encode(["error" => "Missing scan_id"]);
    exit;
}

// Verify ownership before touching anything
$stmt = $pdo->prepare("
    SELECT photo_front_path, photo_side_path
    FROM body_scans
    WHERE id = ? AND user_id = ?
");
$stmt->execute([$scanId, $uid]);
$scan = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$scan) {
    http_response_code(404);
    echo json_encode(["error" => "Scan not found"]);
    exit;
}

// Remove photo files from disk, if present
$uploadsRoot = __DIR__ . '/../../uploads/body_scans/';
foreach (['photo_front_path', 'photo_side_path'] as $field) {
    if (!empty($scan[$field])) {
        $fullPath = realpath($uploadsRoot . $scan[$field]);
        // Guard against path traversal — only delete files that actually
        // resolve inside the uploads/body_scans directory
        if ($fullPath && strpos($fullPath, realpath($uploadsRoot)) === 0 && file_exists($fullPath)) {
            unlink($fullPath);
        }
    }
}

$pdo->prepare("DELETE FROM body_scans WHERE id = ? AND user_id = ?")
    ->execute([$scanId, $uid]);

echo json_encode(["success" => true]);
