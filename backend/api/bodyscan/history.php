<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/jwt.php';
$uid = require_auth();

// Returns the full scan history, oldest → newest, for trend charts.
// Photo paths are returned as-is (relative); the Flutter side should
// request the actual image bytes from photo.php using these paths.
$stmt = $pdo->prepare("
    SELECT id, scan_date, weight_kg, body_fat_percent,
           neck_cm, waist_cm, hip_cm,
           photo_front_path, photo_side_path
    FROM body_scans
    WHERE user_id = ?
    ORDER BY scan_date ASC
");
$stmt->execute([$uid]);

echo json_encode(["scans" => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
